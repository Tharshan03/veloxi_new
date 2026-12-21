<?php

namespace App\Services;

/**
 * Outcome of a V2 proposal acceptance (Auto-Assign V2, Phase 3I).
 *
 * Only Accepted changes data; every other case leaves the order untouched.
 */
enum AutoAssignV2AcceptanceResult: string
{
    /** courier_assigned -> active committed. */
    case Accepted = 'accepted';

    /** Order missing/soft-deleted, not courier_assigned, or without Driver (already accepted, released...). */
    case NotPending = 'not_pending';

    /** courier_assigned without assignment_proposed_at: legacy proposal, never accepted by V2. */
    case NotV2Proposal = 'not_v2_proposal';

    /** The order is proposed to another Driver. */
    case WrongDriver = 'wrong_driver';

    /** The proposed Driver's account is no longer an active Driver account. */
    case DriverAccountInvalid = 'driver_account_invalid';

    /** elapsed > assignment_response_timeout_seconds. */
    case Expired = 'expired';
}
