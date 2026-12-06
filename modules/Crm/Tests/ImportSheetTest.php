<?php

namespace Modules\Crm\Tests;

use App\Models\User;
use Modules\Crm\Models\Client;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\LeadActivity;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class ImportSheetTest extends TestCase
{
    private function sheet(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sheet').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $tab = function (string $name, array $header, array $rows, bool $first = false) use ($writer) {
            if (! $first) {
                $writer->addNewSheetAndMakeItCurrent();
            }
            $writer->getCurrentSheet()->setName($name);
            $writer->addRow(Row::fromValues([$name]));
            $writer->addRow(Row::fromValues(['note']));
            $writer->addRow(Row::fromValues([]));
            $writer->addRow(Row::fromValues($header));
            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues($row));
            }
        };
        $tab('Lead Pipeline',
            ['Lead ID', 'Date Added', 'BD Owner', 'Lead Source', 'Company Name', 'Contact Person', '', 'Mobile Number 1', 'VAT', 'Lead Stage', 'Lost/Paused Reason'],
            [
                ['LED-26-0001', '08/10/2026', 'Toqa', 'Motaz Leads', '(Unnamed - phone-only lead)', '', 'Arabic', 971505705852.0, 'Yes', 'Ghosted', 'No Response'],
                ['LED-26-0002', '9\\11\\2026', 'Diana', 'Website', 'Emirates Trading', 'Omar', '', '', '', 'Contacted', ''],
            ], true);
        $tab('Activity Log',
            ['Activity ID', 'Date', 'BD Owner', 'Lead ID', 'Activity Type', 'Outcome', 'Next Step', 'Next Follow-up Date'],
            [['TOQ-26-0001', '11/10/2026', 'Toqa', 'LED-26-0001', 'Whatsapp msg', 'No Response', 'Wait', 'no reply yet']]);
        $tab('Client Master',
            ['Client ID', 'Company Name', 'VIC', 'Trade Licence No.', 'Trade Licence Expiry', 'Services Active', 'Client Group'],
            [['CUS-26-0001', 'Abo Faisal Ports', 'Yes', 959507.0, '08/06/2027', 'VAT, Corporate Tax', 'Alabadla Group']]);
        $writer->close();

        return $path;
    }

    public function test_it_imports_the_sheet_and_updates_on_a_second_run(): void
    {
        $toqa = User::factory()->create(['email' => 'toqa@example.com']);
        $file = $this->sheet();

        $this->artisan('unipal:import-sheet', ['file' => $file, '--owner' => ['Toqa=toqa@example.com']])
            ->expectsOutputToContain('No user for BD "Diana"')
            ->assertSuccessful();
        $this->artisan('unipal:import-sheet', ['file' => $file, '--owner' => ['Toqa=toqa@example.com']])->assertSuccessful();

        $this->assertSame(2, Lead::count());
        $ghosted = Lead::where('legacy_ref', 'LED-26-0001')->sole();
        $this->assertSame('ghosted', $ghosted->stage->value);
        $this->assertSame('marketing_agency', $ghosted->source->value);
        $this->assertSame('Motaz Leads', $ghosted->source_detail);
        $this->assertNull($ghosted->organization_name);
        $this->assertSame('+971505705852', $ghosted->phone);
        $this->assertSame('ar', $ghosted->preferred_language);
        $this->assertSame(['vat'], $ghosted->services);
        $this->assertSame($toqa->id, $ghosted->owner_id);
        $this->assertSame('2026-10-08', $ghosted->created_at->toDateString());
        $this->assertSame('2026-10-11', $ghosted->last_contact_at->toDateString());
        $this->assertSame('LED-26-0001', $ghosted->reference());

        $diana = Lead::where('legacy_ref', 'LED-26-0002')->sole();
        $this->assertNull($diana->owner_id);
        $this->assertStringContainsString('BD (sheet): Diana', $diana->notes);
        $this->assertSame('2026-11-09', $diana->created_at->toDateString());

        $activity = LeadActivity::sole();
        $this->assertSame('whatsapp', $activity->type->value);
        $this->assertSame('no_response', $activity->outcome->value);
        $this->assertStringContainsString('Follow-up: no reply yet', $activity->notes);

        $client = Client::sole();
        $this->assertSame('959507', $client->trade_licence_no);
        $this->assertSame(['vat', 'corporate_tax'], $client->services);
        $this->assertTrue($client->is_vic);
    }

    public function test_dry_run_saves_nothing(): void
    {
        $this->artisan('unipal:import-sheet', ['file' => $this->sheet(), '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, Lead::count());
    }
}
