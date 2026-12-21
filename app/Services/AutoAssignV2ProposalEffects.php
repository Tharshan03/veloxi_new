<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderHistory;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Auto-Assign V2 — Phase 3N-A: side effects of a NEW V2 proposal, exactly once per proposal.
 * Does NOT use saveOrderHistory() (it requires an authenticated user and sends e-mail/SMS).
 *
 * Proposal identity: (order_id, assignment_proposed_at, delivery_man_id), stored as
 * history_data.v2_proposal_key of the 'courier_assigned' OrderHistory row (the ledger).
 * Claim: one transaction locks the order row, re-reads the proposal, checks the ledger with a locking
 * read, writes the history row + assign_datetime, commits. Only the claimer then notifies (Driver:
 * order id, type, delivery_man_commission — never total_amount nor cash; client: Driver assigned).
 * A notification failure is logged and never undoes the authoritative proposal (expiration handles it).
 */
class AutoAssignV2ProposalEffects
{
    public const HISTORY_TYPE = 'courier_assigned';

    /**
     * @return bool true when this call claimed (and emitted) the effects of the current proposal
     */
    public function emitForCurrentProposal(int $orderId): bool
    {
        $claim = DB::transaction(function () use ($orderId) {
            $order = Order::whereKey($orderId)->lockForUpdate()->first();
            if ($order === null) {
                return null;
            }

            $attributes = $order->getAttributes();
            if ($attributes['status'] !== self::HISTORY_TYPE || $attributes['delivery_man_id'] === null
                || $attributes['assignment_proposed_at'] === null || $attributes['search_started_at'] === null) {
                return null; // not a pending V2 proposal
            }

            $key = self::proposalKey($order);
            $alreadyEmitted = DB::table('order_histories')
                ->where('order_id', $order->id)
                ->where('history_type', self::HISTORY_TYPE)
                ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(history_data, '$.v2_proposal_key')) = ?", [$key])
                ->lockForUpdate()
                ->exists();
            if ($alreadyEmitted) {
                return null;
            }

            $driver = User::find((int) $attributes['delivery_man_id']);
            $now = Carbon::now();

            OrderHistory::create([
                'order_id' => $order->id,
                'datetime' => $now->format('Y-m-d H:i:s'),
                'history_type' => self::HISTORY_TYPE,
                'history_message' => __('message.courier_assigned_history.client', ['id' => $order->id, 'delivery_person' => optional($driver)->name]),
                'history_data' => json_encode([
                    'v2_proposal_key' => $key,
                    'delivery_man_id' => (int) $attributes['delivery_man_id'],
                    'delivery_man_name' => optional($driver)->name,
                    'assignment_proposed_at' => $attributes['assignment_proposed_at'],
                    'auto_assign_v2' => true,
                ]),
            ]);

            $order->assign_datetime = $now;
            $order->save();

            return [
                'order_id' => $order->id,
                'driver' => $driver,
                'client' => $attributes['client_id'] === null ? null : User::find((int) $attributes['client_id']),
                'commission' => optional($order->payment)->delivery_man_commission,
            ];
        });

        if ($claim === null) {
            return false;
        }

        $this->notify($claim['driver'], self::driverPayload($claim['order_id'], $claim['commission']), 'driver', $claim['order_id']);
        $this->notify($claim['client'], self::clientPayload($claim['order_id'], optional($claim['driver'])->name), 'client', $claim['order_id']);

        return true;
    }

    public static function proposalKey(Order $order): string
    {
        $attributes = $order->getAttributes();

        return sprintf('%d|%s|%d', $order->id, $attributes['assignment_proposed_at'], (int) $attributes['delivery_man_id']);
    }

    /** Driver payload: order id, type, gain only (no client price, no cash amount). */
    public static function driverPayload(int $orderId, $commission): array
    {
        $message = __('message.courier_assigned_history.delivery_man', ['id' => $orderId]);
        $payload = [
            'id' => $orderId,
            'type' => self::HISTORY_TYPE,
            'subject' => __('message.order_notification_title', ['id' => $orderId]),
            'message' => $message,
        ];
        if ($commission !== null) {
            $payload['message'] = $message . "\n\nVotre gain : " . getPriceFormat($commission);
            $payload['delivery_man_commission'] = $commission;
        }

        return $payload;
    }

    public static function clientPayload(int $orderId, ?string $driverName): array
    {
        return [
            'id' => $orderId,
            'type' => self::HISTORY_TYPE,
            'subject' => __('message.order_notification_title', ['id' => $orderId]),
            'message' => __('message.courier_assigned_history.client', ['id' => $orderId, 'delivery_person' => $driverName]),
        ];
    }

    private function notify(?User $recipient, array $payload, string $role, int $orderId): void
    {
        if ($recipient === null) {
            return;
        }

        try {
            app(AutoAssignV2ProposalNotifier::class)->send($recipient, $payload);
        } catch (Throwable $e) {
            Log::error('Auto-Assign V2 proposal notification failed', [
                'order_id' => $orderId, 'recipient' => $role, 'user_id' => $recipient->id, 'error' => $e->getMessage(),
            ]);
        }
    }
}
