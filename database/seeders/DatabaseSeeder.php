<?php

namespace Database\Seeders;

use App\Models\Agent;
use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\LedgerTransaction;
use App\Models\Organization;
use App\Models\Package;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        Model::unguarded(function () {
            $this->seedUsers();
            $this->seedOrganizationsAndAgents();
            $this->seedPackages();
            $this->seedLedger();
            $this->seedCampaigns();
        });
    }

    private function seedUsers(): void
    {
        foreach ([
            ['Call Force Admin', 'admin@callforce.test', 'super_admin'],
            ['Finance Demo', 'finance@callforce.test', 'finance'],
            ['Support Demo', 'support@callforce.test', 'support'],
        ] as [$name, $email, $role]) {
            User::updateOrCreate(['email' => $email], [
                'name' => $name,
                'role' => $role,
                'password' => Hash::make('password'),
            ]);
        }
    }

    private function seedOrganizationsAndAgents(): void
    {
        $names = [
            'Northstar Dental', 'Copper Finch Travel', 'Juniper Home Care', 'Brightline Solar',
            'Fieldnote Learning', 'Meridian Fitness', 'Kindred Legal', 'Daybreak Logistics',
            'Bluebird Insurance', 'Mosaic Property Group',
        ];
        for ($index = 1; $index <= 50; $index++) {
            $organization = Organization::create([
                'name' => $names[($index - 1) % count($names)].' '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                'email' => 'ops'.$index.'@example.test',
                'industry' => ['Healthcare', 'Travel', 'Property', 'Education', 'Retail'][($index - 1) % 5],
                'status' => $index <= 46 ? 'active' : 'inactive',
                'sms_enabled' => $index % 2 === 0,
                'call_transfer_enabled' => $index % 3 !== 0,
                'caller_memory_enabled' => $index % 4 === 0,
                'wallet_balance' => random_int(250, 12500),
            ]);
            for ($agent = 1; $agent <= 4; $agent++) {
                Agent::create([
                    'organization_id' => $organization->id,
                    'name' => ['Avery', 'Jordan', 'Riley', 'Morgan'][($agent - 1) % 4].' '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                    'phone_number' => '+1415555'.str_pad((string) (($index * 4 + $agent) % 10000), 4, '0', STR_PAD_LEFT),
                    'voice' => ['Nova', 'Aria', 'Atlas', 'Sage'][($index + $agent) % 4],
                    'languages' => ['English', 'Hindi'],
                    'direction' => $agent % 3 === 0 ? 'inbound' : 'outbound',
                    'call_type' => $agent % 2 === 0 ? 'sip' : 'web',
                    'status' => $agent === 4 && $index % 6 === 0 ? 'inactive' : 'active',
                    'transfer_enabled' => $agent % 2 === 0,
                    'transfer_number' => $agent % 2 === 0 ? '+14155550100' : null,
                ]);
            }
        }
    }

    private function seedPackages(): void
    {
        foreach ([
            ['Launch', 29, 500],
            ['Growth', 99, 2200],
            ['Scale', 249, 6500],
        ] as [$name, $price, $credits]) {
            Package::updateOrCreate(['name' => $name], ['price' => $price, 'credits' => $credits, 'active' => true]);
        }
    }

    private function seedLedger(): void
    {
        $organizationIds = Organization::pluck('id')->all();
        $agentsByOrganization = Agent::get(['id', 'organization_id'])->groupBy('organization_id');
        $now = now();

        for ($batch = 0; $batch < 20; $batch++) {
            $rows = [];
            for ($record = 0; $record < 1000; $record++) {
                $cost = random_int(2, 95) / 100;
                $revenue = random_int(3, 125) / 100;
                $created = $now->copy()->subDays(random_int(0, 180))->subMinutes(random_int(0, 1439));
                $rows[] = [
                    'organization_id' => $organizationId = $organizationIds[array_rand($organizationIds)],
                    'agent_id' => $agentsByOrganization[$organizationId]->random()->id,
                    'type' => 'call',
                    'cost' => $cost,
                    'revenue' => $revenue,
                    'profit' => round($revenue - $cost, 4),
                    'duration_seconds' => random_int(20, 600),
                    'reference' => 'seed-'.$batch.'-'.$record,
                    'created_at' => $created,
                    'updated_at' => $created,
                ];
            }
            DB::table('ledger_transactions')->insert($rows);
        }
    }

    private function seedCampaigns(): void
    {
        $agents = Agent::where('status', 'active')->limit(3)->get();
        foreach ($agents as $index => $agent) {
            $campaign = Campaign::create([
                'organization_id' => $agent->organization_id,
                'agent_id' => $agent->id,
                'name' => ['Autumn follow-up', 'New member welcome', 'Service check-in'][$index],
                'outbound_number' => '+14155550199',
                'status' => ['completed', 'paused', 'running'][$index],
                'concurrency_limit' => 3,
            ]);
            foreach (range(1, 8) as $contact) {
                CampaignContact::create([
                    'campaign_id' => $campaign->id,
                    'phone_number' => '+141555'.str_pad((string) ($index * 100 + $contact), 4, '0', STR_PAD_LEFT),
                    'name' => 'Demo contact '.$contact,
                    'context' => 'Fake sample follow-up record',
                    'custom_data' => ['segment' => 'sample'],
                    'status' => $index === 0 ? ['ended', 'declined', 'unanswered', 'failed'][$contact % 4] : 'pending',
                    'attempts' => $index === 0 ? 1 : 0,
                    'duration_seconds' => $index === 0 && $contact % 4 === 0 ? 62 : 0,
                ]);
            }
        }
    }
}
