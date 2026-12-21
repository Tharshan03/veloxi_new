<?php

namespace App\Services;

/**
 * Outcome of releasing a V2 proposal (Auto-Assign V2, Phase 3J: refusal / expiration).
 *
 * ReleasedRefused and ReleasedExpired are the only cases that write: one exclusion row
 * (order_driver_exclusions) + order back to 'create' without Driver, in one transaction.
 */
enum AutoAssignV2ReleaseResult: string
{
    /** Driver refused in time: exclusion reason 'refused', order released. */
    case ReleasedRefused = 'released_refused';

    /** Proposal expired when evaluated under lock (refusal too late, or timeout): reason 'expired', order released. */
    case ReleasedExpired = 'released_expired';

    /** Order missing/soft-deleted, not courier_assigned, or without Driver (accepted, already released...). */
    case NotPending = 'not_pending';

    /** courier_assigned without assignment_proposed_at: legacy proposal, never handled by V2. */
    case NotV2Proposal = 'not_v2_proposal';

    /** Refusal by a Driver who is not the proposed one. */
    case WrongDriver = 'wrong_driver';

    /** Timeout requested before the proposal is expired: nothing released. */
    case NotExpired = 'not_expired';
}
