<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('social-media:publish-due')
    ->everyMinute()
    ->when(fn (): bool => config('services.social_media.driver') === 'meta')
    ->withoutOverlapping(30);

Schedule::command('leave-balances:sync')
    ->monthlyOn(1, '00:10')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('business-trips:lifecycle:sync')
    ->dailyAt('00:05')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('mail-business:sync --folder=inbox --limit=50')
    ->everyFiveMinutes()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('mail-business:compress-attachments')
    ->everyMinute()
    ->when(fn (): bool => (bool) config('mail_inboxes.compress_attachments'))
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping(30)
    ->runInBackground();

Schedule::command('overtimes:complete-monthly-payment-disbursements')
    ->monthlyOn(1, '00:15')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();
