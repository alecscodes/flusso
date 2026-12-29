<?php

use App\Services\Ai\ChatGptConnection;
use App\Services\Receipts\ReceiptFileStore;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Laravel\Passport\Client;

Schedule::command('ip:unban --expired')->daily();

Schedule::command('payments:sync')->dailyAt('00:10')->withoutOverlapping();

Schedule::command('accounts:verify-balances')->daily()
    ->onFailure(fn () => Log::error('Account balances differ from the ledger; run accounts:verify-balances.'));

Schedule::command('liquidity:notify')->dailyAt('07:00')->withoutOverlapping();

// A ChatGPT session ends after 30 days without use.
Schedule::call(fn () => app(ChatGptConnection::class)->keepAlive())->name('keep chatgpt session')->daily();

Schedule::command('model:prune')->daily();

Schedule::command('passport:purge')->daily();

Schedule::command('auth:clear-resets')->daily();

Schedule::call(fn () => app(ReceiptFileStore::class)->pruneStale())->name('prune unconfirmed receipts')->daily();

// Dynamic client registration is open, so clients that never got a token are dropped after a day.
Schedule::call(fn () => Client::whereDoesntHave('tokens')->where('created_at', '<', now()->subDay())->delete())
    ->name('prune unused oauth clients')->daily();

Schedule::command('queue:work --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping(5);
