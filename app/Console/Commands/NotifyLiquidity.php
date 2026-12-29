<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\LiquidityService;
use Illuminate\Console\Command;
use Throwable;

class NotifyLiquidity extends Command
{
    protected $signature = 'liquidity:notify';

    protected $description = 'Notify users whose accounts are at their alert threshold or face a shortfall in the next days';

    /**
     * Execute the console command. A user whose alerts fail is reported and does not stop the others.
     */
    public function handle(LiquidityService $service): int
    {
        $sent = 0;

        User::query()->each(function (User $user) use ($service, &$sent) {
            try {
                $sent += $service->notifyUser($user);
            } catch (Throwable $e) {
                report($e);
            }
        });

        $this->info("Sent {$sent} liquidity alert(s).");

        return self::SUCCESS;
    }
}
