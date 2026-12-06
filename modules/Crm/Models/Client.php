<?php

namespace Modules\Crm\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\Company;

/** A client of the company: the sheet's Client Master, filled from won leads or entered directly. */
#[Fillable([
    'owner_id', 'name', 'is_vic', 'contact_name', 'email', 'phone', 'trade_licence_no', 'trade_licence_expires_on',
    'passport_expires_on', 'emirates_id_expires_on', 'services', 'engagement_started_on', 'access_method',
    'risk_tier', 'client_group', 'notes',
])]
class Client extends Model
{
    use HasUlids, SoftDeletes;

    /** Document expiry columns, checked together for renewal reminders. */
    public const EXPIRY_FIELDS = ['trade_licence_expires_on', 'passport_expires_on', 'emirates_id_expires_on'];

    protected function casts(): array
    {
        return [
            'is_vic' => 'boolean',
            'services' => 'array',
            'trade_licence_expires_on' => 'date',
            'passport_expires_on' => 'date',
            'emirates_id_expires_on' => 'date',
            'engagement_started_on' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Client $client) {
            $client->number ??= (int) DB::table('clients')->where('company_id', $client->company_id)->max('number') + 1;
        });
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return BelongsTo<Lead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function reference(): string
    {
        return $this->legacy_ref ?? 'CUS-'.strtoupper($this->company->slug).'-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }

    /** Clients with a licence, passport or Emirates ID expiring on or before the date (expired ones included). */
    public function scopeExpiringBy(Builder $query, Carbon $date): void
    {
        $query->where(function (Builder $q) use ($date) {
            foreach (self::EXPIRY_FIELDS as $field) {
                $q->orWhereDate($field, '<=', $date);
            }
        });
    }

    /** The earliest document expiry, which drives the reminder. */
    public function nextExpiry(): ?array
    {
        $dates = collect(self::EXPIRY_FIELDS)
            ->mapWithKeys(fn ($field) => [str_replace('_expires_on', '', $field) => $this->{$field}])
            ->filter();
        if ($dates->isEmpty()) {
            return null;
        }
        $document = $dates->sort()->keys()->first();

        return [
            'document' => $document,
            'date' => $dates[$document]->toDateString(),
            'days_left' => (int) today()->diffInDays($dates[$document], false),
        ];
    }
}
