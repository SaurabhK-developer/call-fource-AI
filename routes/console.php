<?php

use App\Jobs\SendMonthlyFinanceEmailJob;
use Illuminate\Support\Facades\Schedule;

Schedule::job(new SendMonthlyFinanceEmailJob)->monthlyOn(1, '08:00');

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();
