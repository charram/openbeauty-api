<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

\Illuminate\Support\Facades\Schedule::command('payments:reconcile --limit=50')
 ->everyMinute()->withoutOverlapping(10)->when(fn()=>\App\Support\GatewayPayments::enabled());

\Illuminate\Support\Facades\Schedule::command('clinic:deliver-push')
    ->everyMinute()->withoutOverlapping(10)
    ->when(fn () => config('clinic_push.enabled') === true);
