<?php

namespace App\Console\Commands;

use App\Services\AutoAssignV2Runtime;
use Illuminate\Console\Command;

/**
 * Auto-Assign V2 — Phase 3L: finite runner of the V2 search (meant to be started every minute by
 * an external cron; no cron/scheduler is defined here). Pass 1 immediately, pass 2 at +interval,
 * then exit. A cache lock prevents concurrent runners.
 */
class AutoAssignV2RunCommand extends Command
{
    protected $signature = 'veloxi:auto-assign-v2-run
                            {--passes=2 : Number of scan passes}
                            {--interval=30 : Seconds between the start of two passes}';

    protected $description = 'Auto-Assign V2: wake the active searches (finite, no queue).';

    public function handle(AutoAssignV2Runtime $runtime): int
    {
        $passes = max(1, (int) $this->option('passes'));
        $interval = max(0.0, (float) $this->option('interval'));

        $stats = $runtime->run($passes, $interval);
        if ($stats === null) {
            $this->line('skipped: another Auto-Assign V2 runner is active');

            return self::SUCCESS;
        }

        foreach ($stats as $index => $pass) {
            $this->line(sprintf('pass %d: %s', $index + 1, json_encode($pass)));
        }

        return self::SUCCESS;
    }
}
