<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\LedgerTransaction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RunCampaignJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $campaignId)
    {
    }

    public function handle(): void
    {
        $campaign = Campaign::find($this->campaignId);
        if (! $campaign || in_array($campaign->status, ['paused', 'stopped', 'completed'], true)) {
            return;
        }

        $lock = Cache::lock('campaign-organization-'.$campaign->organization_id, 30);
        if (! $lock->get()) {
            $this->release(2);
            return;
        }

        try {
            $campaign = Campaign::find($this->campaignId);
            if (! $campaign || in_array($campaign->status, ['paused', 'stopped', 'completed'], true)) {
                return;
            }
            $campaign->update(['status' => 'running']);
            $contact = $campaign->contacts()->where('status', 'pending')->orderBy('id')->first();

            if (! $contact) {
                $campaign->update(['status' => 'completed']);
                return;
            }

            $outcomes = ['ended', 'declined', 'failed', 'unanswered'];
            $outcome = $outcomes[array_rand($outcomes)];
            $duration = $outcome === 'ended' ? random_int(15, 240) : 0;
            $processed = DB::transaction(function () use ($campaign, $contact, $outcome, $duration) {
                $currentCampaign = Campaign::whereKey($campaign->id)->lockForUpdate()->first();
                if (! $currentCampaign || in_array($currentCampaign->status, ['paused', 'stopped', 'completed'], true)) {
                    return false;
                }
                CampaignContact::whereKey($contact->id)->update([
                    'status' => 'dialing',
                    'attempts' => DB::raw('attempts + 1'),
                    'updated_at' => now(),
                ]);
                CampaignContact::whereKey($contact->id)->update([
                    'status' => $outcome,
                    'duration_seconds' => $duration,
                    'updated_at' => now(),
                ]);

                if ($outcome === 'ended') {
                    $cost = round($duration / 60 * 0.045, 4);
                    $revenue = round($duration / 60 * 0.11, 4);
                    LedgerTransaction::create([
                        'organization_id' => $campaign->organization_id,
                        'agent_id' => $campaign->agent_id,
                        'type' => 'call',
                        'cost' => $cost,
                        'revenue' => $revenue,
                        'profit' => round($revenue - $cost, 4),
                        'duration_seconds' => $duration,
                        'reference' => 'campaign-'.$campaign->id.'-contact-'.$contact->id,
                    ]);
                }
                return true;
            });

            if (! $processed) {
                return;
            }
            if ($campaign->contacts()->where('status', 'pending')->exists()) {
                if (config('queue.default') !== 'sync') {
                    self::dispatch($campaign->id)->delay(now()->addSeconds(1));
                }
            } else {
                $campaign->update(['status' => 'completed']);
            }
        } finally {
            $lock->release();
        }
    }
}
