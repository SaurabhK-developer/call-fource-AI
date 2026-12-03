<?php

namespace App\Jobs;

use App\Models\LedgerTransaction;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

class SendMonthlyFinanceEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        $month = now()->startOfMonth();
        $summary = LedgerTransaction::where('created_at', '>=', $month)
            ->selectRaw('COUNT(*) as calls, SUM(revenue) as revenue, SUM(cost) as cost, SUM(profit) as profit')
            ->first();

        foreach (User::whereIn('role', ['super_admin', 'finance'])->get() as $user) {
            Mail::raw(
                "Monthly Call Force finance summary\n\n".
                "Calls: {$summary->calls}\n".
                "Revenue: ".number_format((float) $summary->revenue, 2)."\n".
                "Cost: ".number_format((float) $summary->cost, 2)."\n".
                "Profit: ".number_format((float) $summary->profit, 2),
                fn ($message) => $message->to($user->email)->subject('Call Force AI · Monthly finance summary')
            );
        }
    }
}
