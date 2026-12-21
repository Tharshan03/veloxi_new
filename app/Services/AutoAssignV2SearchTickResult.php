<?php

namespace App\Services;

/**
 * Outcome of one Auto-Assign V2 search tick (Phase 3K orchestrator).
 */
enum AutoAssignV2SearchTickResult: string
{
    /** A proposal (courier_assigned) was created for a Driver. */
    case Proposed = 'proposed';

    /** An attempt was made (slot or event) but no eligible Driver was found. */
    case NoCandidate = 'no_candidate';

    /** Periodic tick inside an already attempted 30 s slot: nothing done. */
    case NotDue = 'not_due';

    /** A V2 proposal is pending (not expired): wait, never propose to another Driver. */
    case Waiting = 'waiting';

    /** The active 15 min window is over (or was already): search paused until "Continue". */
    case Paused = 'paused';

    /** Not a V2 search candidate (accepted, cancelled, legacy proposal, other status...). */
    case NotEligible = 'not_eligible';
}
