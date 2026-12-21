<?php

namespace App\Services;

use Illuminate\Contracts\Foundation\Application;

/**
 * Auto-Assign V2 — Phase 3N-A: container bindings. Flag ON: the runtime (runner, refusal hook,
 * Driver ON hook) uses the effects orchestrator, so every proposal it creates gets its effects.
 * Flag OFF: the plain FROZEN runtime (no effect), exactly as before.
 */
class AutoAssignV2Bindings
{
    public static function register(Application $app): void
    {
        $app->bind(AutoAssignV2Runtime::class, function ($app) {
            return AutoAssignV2Feature::enabled()
                ? new AutoAssignV2Runtime(null, $app->make(AutoAssignV2EffectsOrchestrator::class))
                : new AutoAssignV2Runtime();
        });
    }
}
