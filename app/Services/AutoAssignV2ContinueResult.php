<?php

namespace App\Services;

/**
 * Outcome of "Continue" on a paused Auto-Assign V2 search (Phase 3K).
 */
enum AutoAssignV2ContinueResult: string
{
    /** Search resumed: new active window, immediate attempt performed. */
    case Resumed = 'resumed';

    /** The search is not paused (already resumed, still searching): nothing changed. */
    case NotPaused = 'not_paused';

    /** No V2 search to resume (order not 'create', no search, accepted, cancelled...). */
    case NotEligible = 'not_eligible';
}
