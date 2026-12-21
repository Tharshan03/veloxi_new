<?php

namespace App\Services;

/**
 * Auto-Assign V2 — Phase 3N-A: runtime feature flag (config auto_assign_v2.enabled, env
 * AUTO_ASSIGN_V2_ENABLED, default false). Only strict boolean true enables V2.
 */
class AutoAssignV2Feature
{
    public static function enabled(): bool
    {
        return config('auto_assign_v2.enabled') === true;
    }
}
