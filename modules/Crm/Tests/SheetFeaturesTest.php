<?php

namespace Modules\Crm\Tests;

use Modules\Crm\Models\Client;
use Modules\Crm\Models\Lead;
use Modules\Identity\Enums\CompanyRole;
use Tests\TestCase;

class SheetFeaturesTest extends TestCase
{
    public function test_a_lead_keeps_the_sheet_fields_and_reports_data_quality(): void
    {
        $user = $this->actingAsMember('tax', CompanyRole::Manager);
        $this->postJson('/v1/companies/tax/leads', [
            'contact_name' => 'Bashar',
            'source' => 'marketing_agency',
            'source_detail' => 'Motaz Leads',
            'is_vic' => true,
            'preferred_language' => 'ar',
            'client_group' => 'Alabadla Group',
        ])->assertCreated()
            ->assertJsonPath('data.source_detail', 'Motaz Leads')
            ->assertJsonPath('data.is_vic', true)
            ->assertJsonPath('data.owner.id', $user->id)
            // No company name, next action or follow-up yet.
            ->assertJsonPath('data.data_quality', 'incomplete')
            ->assertJsonPath('data.ageing_status', 'active');
    }

    public function test_a_bd_lists_their_own_due_follow_ups_soonest_first(): void
    {
        $user = $this->actingAsMember('tax', CompanyRole::Member);
        Lead::factory()->create(['owner_id' => $user->id, 'next_follow_up_on' => today()->subDay(), 'contact_name' => 'Late']);
        Lead::factory()->create(['owner_id' => $user->id, 'next_follow_up_on' => today()->subDays(5), 'contact_name' => 'Later']);
        Lead::factory()->create(['owner_id' => $user->id, 'next_follow_up_on' => today()->subDay(), 'stage' => 'lost', 'lost_reason' => 'price']);
        Lead::factory()->create(['next_follow_up_on' => today()->subDay()]);

        $this->getJson('/v1/companies/tax/leads?owner_id=me&follow_up_due=1&sort=follow_up')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.contact_name', 'Later');
    }

    public function test_ghosted_and_excluded_leads_are_not_open(): void
    {
        $this->actingAsMember('tax', CompanyRole::Manager);
        Lead::factory()->create(['stage' => 'ghosted', 'proposal_value' => 1000]);
        Lead::factory()->create(['stage' => 'excluded']);
        Lead::factory()->create(['stage' => 'contacted', 'proposal_value' => 1000]);

        $this->getJson('/v1/companies/tax/pipeline')
            ->assertOk()
            ->assertJsonPath('total_leads', 3)
            ->assertJsonPath('open_leads', 1)
            ->assertJsonPath('weighted_forecast', 200);
    }

    public function test_logging_whatsapp_and_meetings_moves_the_lead_and_shows_in_the_log(): void
    {
        $user = $this->actingAsMember('tax', CompanyRole::Manager);
        $lead = Lead::factory()->create(['owner_id' => $user->id]);

        $this->postJson("/v1/companies/tax/leads/{$lead->id}/activities", [
            'type' => 'whatsapp',
            'outcome' => 'no_response',
            'next_step' => 'Call on Sunday',
            'next_follow_up_on' => today()->addDays(2)->toDateString(),
        ])->assertCreated();
        $this->postJson("/v1/companies/tax/leads/{$lead->id}/activities", ['type' => 'meeting', 'outcome' => 'positive'])
            ->assertCreated();

        $lead->refresh();
        $this->assertSame('Call on Sunday', $lead->next_action);
        $this->assertSame(1, $lead->meetings_count);
        $this->assertNotNull($lead->meeting_held_on);
        $this->assertNotNull($lead->last_contact_at);

        $this->getJson('/v1/companies/tax/activities?type=whatsapp')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.lead.id', $lead->id);

        $this->getJson('/v1/companies/tax/pipeline')
            ->assertJsonPath('by_owner.0.user.id', $user->id)
            ->assertJsonPath('by_owner.0.activities_last_7_days', 2);
    }

    public function test_converting_a_lead_wins_it_and_opens_one_client(): void
    {
        $this->actingAsMember('tax', CompanyRole::Manager);
        $lead = Lead::factory()->create(['organization_name' => 'Abo Faisal Ports', 'services' => ['vat']]);

        $id = $this->postJson("/v1/companies/tax/leads/{$lead->id}/convert")
            ->assertCreated()
            ->assertJsonPath('data.name', 'Abo Faisal Ports')
            ->assertJsonPath('data.reference', 'CUS-TAX-0001')
            ->json('data.id');
        $this->postJson("/v1/companies/tax/leads/{$lead->id}/convert")->assertJsonPath('data.id', $id);

        $this->assertSame('won', $lead->refresh()->stage->value);
        $this->assertSame(1, Client::count());
    }

    public function test_clients_can_be_filtered_by_documents_about_to_expire(): void
    {
        $this->actingAsMember('tax', CompanyRole::Manager);
        $this->postJson('/v1/companies/tax/clients', ['name' => 'Soon', 'emirates_id_expires_on' => today()->addDays(10)->toDateString()])
            ->assertCreated()
            ->assertJsonPath('data.next_expiry.document', 'emirates_id')
            ->assertJsonPath('data.next_expiry.days_left', 10);
        $this->postJson('/v1/companies/tax/clients', ['name' => 'Later', 'trade_licence_expires_on' => today()->addYear()->toDateString()])
            ->assertCreated();

        $this->getJson('/v1/companies/tax/clients?expiring_within_days=30')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Soon');
    }

    public function test_only_admins_add_members_and_members_are_listed(): void
    {
        $this->actingAsMember('tax', CompanyRole::Manager);
        $this->postJson('/v1/companies/tax/members', ['name' => 'Toqa', 'email' => 'toqa@example.com', 'role' => 'member', 'password' => 'a-long-password'])
            ->assertForbidden();

        $this->actingAsMember('tax', CompanyRole::Admin);
        $this->postJson('/v1/companies/tax/members', ['name' => 'Toqa', 'email' => 'toqa@example.com', 'role' => 'member', 'password' => 'a-long-password'])
            ->assertCreated();
        $this->postJson('/v1/companies/tax/members', ['name' => 'Boss', 'email' => 'boss@example.com', 'role' => 'owner', 'password' => 'a-long-password'])
            ->assertForbidden();

        $this->getJson('/v1/companies/tax/members')->assertOk()->assertJsonFragment(['email' => 'toqa@example.com', 'role' => 'member']);
    }
}
