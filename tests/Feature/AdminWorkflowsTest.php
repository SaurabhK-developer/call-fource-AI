<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\GatewaySetting;
use App\Models\LedgerTransaction;
use App\Models\Organization;
use App\Models\Package;
use App\Models\Purchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminWorkflowsTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_and_support_roles_are_restricted_by_api_permissions(): void
    {
        $finance = User::create(['name' => 'Finance', 'email' => 'finance@test.dev', 'password' => 'password', 'role' => 'finance']);
        $this->actingAs($finance)->getJson('/api/dashboard')->assertOk();
        $this->actingAs($finance)->postJson('/api/organizations', ['name' => 'Not allowed'])->assertForbidden();

        $support = User::create(['name' => 'Support', 'email' => 'support@test.dev', 'password' => 'password', 'role' => 'support']);
        $this->actingAs($support)->getJson('/api/finance')->assertForbidden();
    }

    public function test_signed_stripe_webhook_credits_a_purchase_once(): void
    {
        $organization = Organization::create(['name' => 'Northstar Dental']);
        $package = Package::create(['name' => 'Starter', 'price' => 25, 'credits' => 300, 'active' => true]);
        $purchase = Purchase::create([
            'organization_id' => $organization->id,
            'package_id' => $package->id,
            'checkout_session_id' => 'cs_test_123',
            'status' => 'pending',
            'amount' => 25,
            'credits' => 300,
        ]);
        GatewaySetting::create(['gateway' => 'stripe', 'webhook_secret' => 'whsec_demo_test']);
        $event = [
            'id' => 'evt_demo_123',
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => $purchase->checkout_session_id,
                'payment_status' => 'paid',
                'amount_total' => 2500,
                'currency' => 'usd',
                'payment_intent' => 'pi_demo_1',
                'metadata' => ['organization_id' => (string) $organization->id, 'package_id' => (string) $package->id],
            ]],
        ];
        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_demo_test');
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ];

        $this->call('POST', '/stripe/webhook', [], [], [], $headers, $payload)->assertOk();
        $this->call('POST', '/stripe/webhook', [], [], [], $headers, $payload)->assertOk();

        $this->assertSame('300.00', $organization->fresh()->wallet_balance);
        $this->assertSame('paid', $purchase->fresh()->status);
        $this->assertDatabaseCount('stripe_events', 1);
    }

    public function test_finance_totals_match_filtered_ledger_rows(): void
    {
        $organization = Organization::create(['name' => 'Copper Finch']);
        LedgerTransaction::create(['organization_id' => $organization->id, 'type' => 'call', 'cost' => 2.50, 'revenue' => 7.00, 'profit' => 4.50]);
        LedgerTransaction::create(['organization_id' => $organization->id, 'type' => 'call', 'cost' => 3.00, 'revenue' => 1.00, 'profit' => -2.00]);

        $finance = User::create(['name' => 'Finance', 'email' => 'finance@test.dev', 'password' => 'password', 'role' => 'finance']);
        $this->actingAs($finance)->getJson('/api/finance?result=loss')
            ->assertOk()
            ->assertJsonPath('totals.calls', 1)
            ->assertJsonPath('totals.cost', '3.0000')
            ->assertJsonPath('totals.revenue', '1.0000')
            ->assertJsonPath('totals.profit', '-2.0000');
    }

    public function test_campaign_can_be_paused_and_stopped_with_remaining_contacts_cancelled(): void
    {
        $organization = Organization::create(['name' => 'Juniper Home Care']);
        $agent = $organization->agents()->create(['name' => 'Avery', 'voice' => 'Nova', 'languages' => ['English'], 'direction' => 'outbound', 'call_type' => 'web', 'status' => 'active']);
        $campaign = Campaign::create([
            'organization_id' => $organization->id,
            'agent_id' => $agent->id,
            'name' => 'Welcome list',
            'outbound_number' => '+14155550199',
            'status' => 'running',
            'concurrency_limit' => 2,
        ]);
        $first = $campaign->contacts()->create(['phone_number' => '+14155550101', 'status' => 'pending']);
        $second = $campaign->contacts()->create(['phone_number' => '+14155550102', 'status' => 'pending']);
        $support = User::create(['name' => 'Support', 'email' => 'support@test.dev', 'password' => 'password', 'role' => 'support']);

        $this->actingAs($support)->postJson("/api/campaigns/{$campaign->id}/pause")
            ->assertOk()->assertJsonPath('status', 'paused');
        $this->postJson("/api/campaigns/{$campaign->id}/stop")
            ->assertOk()->assertJsonPath('status', 'stopped');

        $this->assertSame('cancelled', $first->fresh()->status);
        $this->assertSame('cancelled', $second->fresh()->status);
        $this->assertSame('stopped', $campaign->fresh()->status);
    }
}
