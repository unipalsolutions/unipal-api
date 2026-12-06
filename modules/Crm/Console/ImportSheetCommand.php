<?php

namespace Modules\Crm\Console;

use App\Models\User;
use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Crm\Enums\ActivityOutcome;
use Modules\Crm\Enums\ActivityType;
use Modules\Crm\Enums\LeadSource;
use Modules\Crm\Enums\LeadStage;
use Modules\Crm\Enums\LostReason;
use Modules\Crm\Models\Client;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\LeadActivity;
use Modules\Identity\Models\Company;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

/**
 * Imports the BD pipeline sheet (Lead Pipeline, Activity Log and Client Master tabs) into one company.
 *
 * Rows are matched on the sheet's own IDs (LED-.., TOQ-.., CUS-..), so running it again updates
 * instead of duplicating: the team can keep the sheet open during the switch and re-import.
 * Computed columns (probability, weighted value, ageing, data quality) are not read; the API works them out.
 */
class ImportSheetCommand extends Command
{
    protected $signature = 'unipal:import-sheet
        {file : Path to the .xlsx file}
        {--company=tax : Company slug the leads belong to}
        {--owner=* : BD name(s) to user email, e.g. --owner="Sanad,سند=sanad@unipal.group"}
        {--dry-run : Read and validate everything, then roll back}';

    protected $description = 'Import the BD pipeline sheet (leads, activity log, client master)';

    private const SERVICE_COLUMNS = [
        'VAT' => 'vat', 'CT' => 'corporate_tax', 'E-Invoicing' => 'e_invoicing',
        'Accounting' => 'accounting', 'Internal Audit' => 'internal_audit',
    ];

    private const SERVICE_NAMES = [
        'vat' => 'vat', 'corporate tax' => 'corporate_tax', 'ct' => 'corporate_tax', 'e-invoicing' => 'e_invoicing',
        'accounting' => 'accounting', 'internal audit' => 'internal_audit',
    ];

    /** @var array<string, string|null> normalised BD name => user id */
    private array $owners = [];

    /** @var array<string, int> */
    private array $unmatchedOwners = [];

    public function handle(): int
    {
        $company = Company::where('slug', $this->option('company'))->first();
        if (! $company) {
            $this->error('Unknown company.');

            return self::FAILURE;
        }
        if (! is_readable($path = $this->argument('file'))) {
            $this->error("Cannot read {$path}.");

            return self::FAILURE;
        }
        if (! $this->resolveOwners()) {
            return self::FAILURE;
        }

        $sheets = $this->readSheets($path, ['Lead Pipeline', 'Activity Log', 'Client Master']);
        if (! isset($sheets['Lead Pipeline'])) {
            $this->error('The file has no "Lead Pipeline" tab.');

            return self::FAILURE;
        }

        DB::beginTransaction();
        try {
            $leads = $this->importLeads($company, $sheets['Lead Pipeline']);
            $activities = $this->importActivities($company, $sheets['Activity Log'] ?? []);
            $clients = $this->importClients($company, $sheets['Client Master'] ?? []);
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->table(['', 'Created', 'Updated', 'Skipped'], [
            ['Leads', ...$leads], ['Activities', ...$activities], ['Clients', ...$clients],
        ]);
        foreach ($this->unmatchedOwners as $name => $count) {
            $this->warn("No user for BD \"{$name}\" ({$count} rows): left unassigned, name kept in notes. Pass --owner=\"{$name}=email\".");
        }

        if ($this->option('dry-run')) {
            DB::rollBack();
            $this->info('Dry run: nothing was saved.');
        } else {
            DB::commit();
            $this->info("Imported into {$company->name}.");
        }

        return self::SUCCESS;
    }

    private function resolveOwners(): bool
    {
        foreach ($this->option('owner') as $mapping) {
            [$names, $email] = array_pad(explode('=', $mapping, 2), 2, null);
            $user = $email ? User::where('email', strtolower(trim($email)))->first() : null;
            if (! $user) {
                $this->error("No user with email \"{$email}\". Create them first: php artisan unipal:user {$email} --company=... --role=member");

                return false;
            }
            foreach (explode(',', $names) as $name) {
                $this->owners[$this->key($name)] = $user->id;
            }
        }

        return true;
    }

    /**
     * Reads each named tab into rows keyed by the header row (row 4 in this sheet). Blank header cells
     * get their column letter's position, so the unlabelled language column survives as "col_7".
     *
     * @param  list<string>  $names
     * @return array<string, list<array<string, mixed>>>
     */
    private function readSheets(string $path, array $names): array
    {
        $reader = new Reader;
        $reader->open($path);
        $result = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            if (! in_array($sheet->getName(), $names, true)) {
                continue;
            }
            $header = null;
            $rows = [];
            foreach ($sheet->getRowIterator() as $i => $row) {
                $values = $row->toArray();
                if ($header === null) {
                    // The header is the first row whose first cell is an ID column title.
                    if (is_string($values[0] ?? null) && preg_match('/^(Lead|Activity|Client) ID$/', trim($values[0]))) {
                        $header = array_map(fn ($v, $n) => is_string($v) && trim($v) !== '' ? trim($v) : 'col_'.($n + 1), $values, array_keys($values));
                    }

                    continue;
                }
                if (blank($values[0] ?? null)) {
                    continue;
                }
                $rows[] = array_combine($header, array_pad(array_slice($values, 0, count($header)), count($header), null));
            }
            $result[$sheet->getName()] = $rows;
        }
        $reader->close();

        return $result;
    }

    /** @return array{int, int, int} */
    private function importLeads(Company $company, array $rows): array
    {
        $counts = [0, 0, 0];
        $next = (int) Lead::withTrashed()->where('company_id', $company->id)->max('number');

        foreach ($rows as $row) {
            $ref = $this->text($row['Lead ID']);
            $stage = $this->enum(LeadStage::class, $row['Lead Stage'] ?? null) ?? LeadStage::New;
            [$source, $sourceDetail] = $this->source($row['Lead Source'] ?? null);
            [$lostReason, $lostNote] = $this->lostReason($row['Lost/Paused Reason'] ?? null);
            $organization = $this->text($row['Company Name'] ?? null);
            if ($organization && str_starts_with($organization, '(Unnamed')) {
                $organization = null;
            }
            $phone = $this->phone($row['Mobile Number 1'] ?? null);
            $added = $this->date($row['Date Added'] ?? null) ?? now();

            $lead = Lead::withTrashed()->where('company_id', $company->id)->where('legacy_ref', $ref)->first()
                ?? (new Lead)->forceFill(['company_id' => $company->id, 'legacy_ref' => $ref]);
            $created = ! $lead->exists;
            $lead->fill([
                'owner_id' => $this->owner($row['BD Owner'] ?? null),
                'source' => $source,
                'source_detail' => $sourceDetail,
                'stage' => $stage,
                'organization_name' => $organization,
                'is_vic' => $this->yes($row['VIC'] ?? null),
                'contact_name' => $this->text($row['Contact Person'] ?? null) ?? $organization ?? $phone ?? $ref,
                'preferred_language' => $this->language($row['col_7'] ?? null),
                'phone' => $phone,
                'phone_alt' => $this->phone($row['Mobile Number 2'] ?? null),
                'email' => filter_var($this->text($row['Email'] ?? null), FILTER_VALIDATE_EMAIL) ?: null,
                'industry' => $this->text($row['Industry'] ?? null),
                'services' => $this->servicesFromColumns($row),
                'client_type' => $this->clientType($row['Client Type'] ?? null),
                'client_group' => $this->text($row['Client Group'] ?? null),
                'referral_partner' => $this->text($row['Referral Partner'] ?? null),
                'meetings_count' => (int) ($this->number($row['No. of Meetings'] ?? null) ?? 0),
                'minutes_published' => $this->yes($row['Minutes Published (Y/N)'] ?? null),
                'meeting_held_on' => $this->date($row['Meeting Held Date'] ?? null),
                'proposal_sent_on' => $this->date($row['Proposal Sent Date'] ?? null),
                'proposal_value' => $this->number($row['Proposal Value (AED)'] ?? null),
                'probability' => $stage->defaultProbability(),
                'expected_close_on' => $this->date($row['Expected Close Date'] ?? null),
                'last_contact_at' => $this->date($row['Last Contact Date'] ?? null),
                'next_action' => Str::limit((string) $this->text($row['Next Action'] ?? null), 250, '') ?: null,
                'next_follow_up_on' => $this->date($row['Next Follow-up Date'] ?? null),
                'lost_reason' => $lostReason,
                'notes' => $this->joinNotes(
                    $this->text($row['Notes'] ?? null),
                    $lostNote,
                    $this->ownerNote($row['BD Owner'] ?? null),
                ),
            ]);
            $lead->stage_changed_at = $this->date($row['Stage Entry Date'] ?? null) ?? $lead->stage_changed_at ?? $added;
            $lead->won_at = $stage === LeadStage::Won ? ($this->date($row['Won Date'] ?? null) ?? $lead->won_at ?? $added) : null;
            if ($created) {
                $lead->created_at = $added;
                $lead->number = preg_match('/(\d+)$/', $ref, $m) && ! Lead::withTrashed()->where('company_id', $company->id)->where('number', (int) $m[1])->exists()
                    ? (int) $m[1]
                    : ++$next;
                $next = max($next, $lead->number);
            }
            // Quietly: the model's hooks would stamp today's date on stage changes the sheet already dates.
            $lead->saveQuietly();
            $counts[$created ? 0 : 1]++;
        }

        return $counts;
    }

    /** @return array{int, int, int} */
    private function importActivities(Company $company, array $rows): array
    {
        $counts = [0, 0, 0];
        $leads = Lead::where('company_id', $company->id)->whereNotNull('legacy_ref')->pluck('id', 'legacy_ref');

        foreach ($rows as $row) {
            $leadId = $leads[$this->text($row['Lead ID'] ?? null)] ?? null;
            if (! $leadId) {
                $counts[2]++;

                continue;
            }
            $ref = $this->text($row['Activity ID']);
            $outcomeText = $this->text($row['Outcome'] ?? null);
            $outcome = $this->enum(ActivityOutcome::class, $outcomeText);
            $followUpText = $this->text($row['Next Follow-up Date'] ?? null);
            $followUp = $this->date($row['Next Follow-up Date'] ?? null);

            $activity = LeadActivity::where('lead_id', $leadId)->where('legacy_ref', $ref)->first()
                ?? (new LeadActivity)->forceFill(['lead_id' => $leadId, 'legacy_ref' => $ref]);
            $created = ! $activity->exists;
            $activity->fill([
                'type' => $this->activityType($row['Activity Type'] ?? null),
                'outcome' => $outcome,
                'next_step' => Str::limit((string) $this->text($row['Next Step'] ?? null), 250, '') ?: null,
                'next_follow_up_on' => $followUp,
                'duration_minutes' => $this->number($row['Duration (min)'] ?? null),
                'occurred_at' => $this->date($row['Date'] ?? null) ?? $activity->occurred_at ?? now(),
                'notes' => $this->joinNotes(
                    $this->text($row['Notes'] ?? null),
                    ! $outcome && $outcomeText ? "Outcome: {$outcomeText}" : null,
                    ! $followUp && $followUpText ? "Follow-up: {$followUpText}" : null,
                    $this->ownerNote($row['BD Owner'] ?? null),
                ),
            ]);
            $activity->user_id = $this->owner($row['BD Owner'] ?? null);
            $activity->save();
            $counts[$created ? 0 : 1]++;
        }

        // The sheet's "Last Contact Date" was often left empty; the activity log knows better.
        $latest = LeadActivity::whereIn('lead_id', $leads->values())->where('type', '!=', ActivityType::Note->value)
            ->groupBy('lead_id')->selectRaw('lead_id, max(occurred_at) as last')->pluck('last', 'lead_id');
        Lead::whereIn('id', $latest->keys())->get()->each(function (Lead $lead) use ($latest) {
            $last = Carbon::parse($latest[$lead->id]);
            if (! $lead->last_contact_at || $lead->last_contact_at->lt($last)) {
                $lead->last_contact_at = $last;
                $lead->saveQuietly();
            }
        });

        return $counts;
    }

    /** @return array{int, int, int} */
    private function importClients(Company $company, array $rows): array
    {
        $counts = [0, 0, 0];
        foreach ($rows as $row) {
            $name = $this->text($row['Company Name'] ?? null);
            if (! $name) {
                $counts[2]++;

                continue;
            }
            $ref = $this->text($row['Client ID']);
            $client = Client::withTrashed()->where('company_id', $company->id)->where('legacy_ref', $ref)->first()
                ?? (new Client)->forceFill(['company_id' => $company->id, 'legacy_ref' => $ref]);
            $created = ! $client->exists;
            $licence = $this->number($row['Trade Licence No.'] ?? null);
            $client->fill([
                'name' => $name,
                'is_vic' => $this->yes($row['VIC'] ?? null),
                'trade_licence_no' => $licence !== null ? (string) (int) $licence : $this->text($row['Trade Licence No.'] ?? null),
                'trade_licence_expires_on' => $this->date($row['Trade Licence Expiry'] ?? null),
                'passport_expires_on' => $this->date($row['Passport Expiry'] ?? null),
                'emirates_id_expires_on' => $this->date($row['Emirates ID Expiry'] ?? null),
                'services' => $this->servicesFromText($row['Services Active'] ?? null),
                'engagement_started_on' => $this->date($row['Engagement Start Date'] ?? null),
                'access_method' => $this->text($row['Portal/Account Access Method'] ?? null),
                'risk_tier' => in_array($tier = strtolower((string) $this->text($row['Risk Tier'] ?? null)), ['low', 'medium', 'high'], true) ? $tier : null,
                'client_group' => $this->text($row['Client Group'] ?? null),
                'notes' => $this->text($row['Notes'] ?? null),
            ]);
            $client->save();
            $counts[$created ? 0 : 1]++;
        }

        return $counts;
    }

    private function key(?string $value): string
    {
        return Str::of((string) $value)->lower()->squish()->toString();
    }

    private function owner(mixed $name): ?string
    {
        $name = $this->text($name);
        if (! $name) {
            return null;
        }
        if (array_key_exists($this->key($name), $this->owners)) {
            return $this->owners[$this->key($name)];
        }
        $this->unmatchedOwners[$name] = ($this->unmatchedOwners[$name] ?? 0) + 1;

        return null;
    }

    private function ownerNote(mixed $name): ?string
    {
        $name = $this->text($name);

        return $name && ! array_key_exists($this->key($name), $this->owners) ? "BD (sheet): {$name}" : null;
    }

    private function text(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $value = str_replace([',', ' '], '', (string) $value);

        return is_numeric($value) ? (float) $value : null;
    }

    private function yes(mixed $value): bool
    {
        return in_array($this->key($this->text($value)), ['yes', 'y', 'true', '1', 'نعم'], true);
    }

    /** Excel dates, or text written as day/month/year with /, \, - or . between. */
    private function date(mixed $value): ?Carbon
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->startOfDay();
        }
        if (is_string($value) && preg_match('#^\s*(\d{1,2})[/\\\\.-](\d{1,2})[/\\\\.-](\d{2,4})\s*$#', $value, $m)) {
            $year = strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3];

            return checkdate((int) $m[2], (int) $m[1], $year) ? Carbon::create($year, (int) $m[2], (int) $m[1]) : null;
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', trim($value))) {
            return Carbon::parse(trim($value))->startOfDay();
        }

        return null;
    }

    /** UAE numbers come out of Excel as floats (971505705852.0); keep them as +971... text. */
    private function phone(mixed $value): ?string
    {
        if (is_float($value) || is_int($value)) {
            $value = number_format($value, 0, '', '');
        }
        $value = $this->text($value);
        if (! $value) {
            return null;
        }
        $digits = preg_replace('/[^\d+]/', '', $value);

        return Str::limit(preg_match('/^971\d{8,9}$/', $digits) ? '+'.$digits : $value, 30, '');
    }

    /**
     * @template T of \BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T|null
     */
    private function enum(string $enum, mixed $label)
    {
        $label = $this->text($label);

        return $label ? $enum::tryFrom(Str::of($label)->lower()->replace(['-', ' '], '_')->toString()) : null;
    }

    /** @return array{LeadSource, ?string} */
    private function source(mixed $label): array
    {
        $label = $this->text($label);
        if (! $label) {
            return [LeadSource::Other, null];
        }
        if ($source = $this->enum(LeadSource::class, $label)) {
            return [$source, null];
        }
        if (preg_match('/\b(fb|facebook|instagram|tiktok|campaign|ads?)\b/i', $label)) {
            return [LeadSource::SocialAds, $label];
        }

        return [LeadSource::MarketingAgency, $label];
    }

    /** @return array{?LostReason, ?string} */
    private function lostReason(mixed $label): array
    {
        $label = $this->text($label);
        if (! $label) {
            return [null, null];
        }
        $key = $this->key($label);

        return match (true) {
            (bool) ($reason = $this->enum(LostReason::class, $label)) => [$reason, null],
            str_starts_with($key, 'not recorded') => [LostReason::NotRecorded, null],
            str_starts_with($key, 'cancel') => [LostReason::Cancelled, $label],
            default => [LostReason::Other, "Reason: {$label}"],
        };
    }

    private function activityType(mixed $label): ActivityType
    {
        $key = $this->key($this->text($label));

        return match (true) {
            str_contains($key, 'whatsapp') => ActivityType::WhatsApp,
            str_contains($key, 'call') => ActivityType::Call,
            str_contains($key, 'mail') => ActivityType::Email,
            str_contains($key, 'meeting') => ActivityType::Meeting,
            str_contains($key, 'proposal') => ActivityType::Proposal,
            str_contains($key, 'follow') => ActivityType::FollowUp,
            default => ActivityType::Note,
        };
    }

    private function language(mixed $label): ?string
    {
        return match ($this->key($this->text($label))) {
            'arabic', 'ar', 'عربي' => 'ar',
            'english', 'en', 'إنجليزي', 'انجليزي' => 'en',
            '' => null,
            default => 'other',
        };
    }

    private function clientType(mixed $label): ?string
    {
        return match ($this->key($this->text($label))) {
            'new' => 'new',
            'existing' => 'existing',
            'cross-sell', 'cross sell' => 'cross_sell',
            default => null,
        };
    }

    private function servicesFromColumns(array $row): ?array
    {
        $services = array_values(array_filter(self::SERVICE_COLUMNS, fn ($service, $column) => $this->yes($row[$column] ?? null), ARRAY_FILTER_USE_BOTH));

        return $services ?: null;
    }

    private function servicesFromText(mixed $text): ?array
    {
        $services = collect(preg_split('/[,;\/]+/', (string) $this->text($text)))
            ->map(fn ($name) => self::SERVICE_NAMES[$this->key($name)] ?? null)
            ->filter()->unique()->values()->all();

        return $services ?: null;
    }

    private function joinNotes(?string ...$parts): ?string
    {
        $text = implode("\n", array_filter($parts));

        return $text === '' ? null : $text;
    }
}
