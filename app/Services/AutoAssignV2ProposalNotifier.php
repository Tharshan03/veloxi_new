<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\CommonNotification;
use App\Notifications\OrderNotification;

/**
 * Auto-Assign V2 — Phase 3N-A: delivery channel of the V2 proposal effects (DB notification +
 * OneSignal push through the existing notification classes; OneSignal only when the user has a
 * player_id). No e-mail, no SMS. Replaceable in tests (container binding).
 */
class AutoAssignV2ProposalNotifier
{
    public function send(User $recipient, array $data): void
    {
        $recipient->notify(new OrderNotification($data));
        $recipient->notify(new CommonNotification($data['type'], $data));
    }
}
