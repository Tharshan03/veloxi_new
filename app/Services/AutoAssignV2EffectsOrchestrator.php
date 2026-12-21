<?php

namespace App\Services;

use App\Models\Order;

/**
 * Auto-Assign V2 — Phase 3N-A: decorator of the FROZEN 3K orchestrator (no rule changed). After each
 * public entry point (tick, continueSearch), emits the side effects of the order's current proposal
 * if this call created one (exactly once per proposal, see AutoAssignV2ProposalEffects).
 */
class AutoAssignV2EffectsOrchestrator extends AutoAssignV2SearchOrchestrator
{
    private AutoAssignV2ProposalEffects $effects;

    public function __construct(?AutoAssignV2ProposalEffects $effects = null)
    {
        parent::__construct();
        $this->effects = $effects === null ? new AutoAssignV2ProposalEffects() : $effects;
    }

    public function tick(Order $order, bool $immediate = false): AutoAssignV2SearchTickResult
    {
        $result = parent::tick($order, $immediate);

        if ($result === AutoAssignV2SearchTickResult::Proposed) {
            $this->effects->emitForCurrentProposal((int) $order->getKey());
        }

        return $result;
    }

    public function continueSearch(Order $order): AutoAssignV2ContinueResult
    {
        $result = parent::continueSearch($order);

        if ($result === AutoAssignV2ContinueResult::Resumed) {
            // The immediate attempt is internal to 3K: emit for the current proposal, if any (idempotent).
            $this->effects->emitForCurrentProposal((int) $order->getKey());
        }

        return $result;
    }
}
