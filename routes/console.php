<?php

use App\Services\Import\JsonImportSource;
use App\Services\SalesChat\SalesChatPresence;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('payments:check')->everyFiveMinutes();

Schedule::command('alta:stock')
    ->twiceDaily(9, 21)
    ->timezone('Asia/Tbilisi')
    ->withoutOverlapping(10)
    ->runInBackground();

Schedule::command('queue:work --queue=import:alta --stop-when-empty --max-time=50 --timeout=300 --tries=3')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground();

/* Facebook catalog picks up price and stock changes within the hour; the
   file is written to .tmp and renamed, so a fetch mid-run gets the old one. */
Schedule::command('feed:generate --facebook')
    ->hourly()
    ->withoutOverlapping(55)
    ->runInBackground();

Schedule::command('feed:generate --google')
    ->dailyAt('05:30')
    ->withoutOverlapping()
    ->runInBackground();

Schedule::call(fn () => app(JsonImportSource::class)->purgeExpired(100))
    ->name('json-imports:cleanup')
    ->hourly()
    ->withoutOverlapping(10);

Schedule::command('social:run')->everyMinute()->withoutOverlapping(10)->appendOutputTo(storage_path('logs/social-publishing.log'));

Artisan::command('sales-chat:prune-presence', function (): void {
    if (Schema::hasTable('sales_chat_visitors')) {
        app(SalesChatPresence::class)->prune();
    }
});

Schedule::command('sales-chat:prune-presence')->everyFiveMinutes();

Schedule::command('orders:retry-unopened-followups')->everyMinute()->withoutOverlapping(5);

// Independent sales-chat lead reminders; never mutates orders or payments.
Schedule::command('chat-leads:requeue-due')->everyMinute()->withoutOverlapping(5);
