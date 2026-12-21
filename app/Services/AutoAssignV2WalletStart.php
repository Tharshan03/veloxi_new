<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Auto-Assign V2 — Phase 3N-A: start of the V2 search for WALLET orders only, behind the feature flag.
 *
 * Authoritative signal: the order's payments row with payment_type 'wallet' and payment_status 'paid'
 * — 'paid' is set by the server in payment-save after its own balance check, and the wallet is debited
 * by the server in the same transaction. Online (client-declared 'paid') and PayTR (unsigned callback)
 * never start V2 here.
 *
 * Flag OFF: every method is inert (legacy runtime untouched).
 */
class AutoAssignV2WalletStart
{
    /**
     * order-save, flag ON: an API 'create' order without payment type (the current client app sends an
     * empty payment_type only for wallet) waiting for its wallet payment — the legacy engine must not
     * assign it before payment. Returns, admin, bidding and every other flow are not held.
     */
    public function holdsWalletOrderAtOrderSave(Request $request, Order $order): bool
    {
        if (!AutoAssignV2Feature::enabled() || !$request->is('api/*') || (int) $request->input('cancelorderreturn') === 1) {
            return false;
        }

        // getAttribute(): a freshly created model only holds the filled attributes (missing -> null).
        return $order->getAttribute('status') === 'create'
            && empty($order->getAttribute('payment_type'))
            && (int) $order->getAttribute('bid_type') !== 1
            && $order->getAttribute('parent_order_id') === null;
    }

    /**
     * payment-save, flag ON: confirmed wallet payment of a V2-eligible order (not a return, not bidding).
     */
    public function handlesWalletPayment(Order $order): bool
    {
        if (!AutoAssignV2Feature::enabled()) {
            return false;
        }

        if ((int) $order->getAttribute('bid_type') === 1 || $order->getAttribute('parent_order_id') !== null) {
            return false;
        }

        return Payment::where('order_id', $order->id)
            ->where('payment_type', 'wallet')
            ->where('payment_status', 'paid')
            ->exists();
    }

    /**
     * Confirmed wallet payment → V2 search (3K tick; proposal effects through the effects orchestrator).
     * Idempotent: once the search has started, a repeated confirmation neither resets the order status
     * nor restarts the search. Returns null when nothing was started.
     */
    public function startAfterWalletPayment(Order $order): ?AutoAssignV2SearchTickResult
    {
        $firstConfirmation = DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if ($locked === null) {
                return null;
            }

            $attributes = $locked->getAttributes();
            if ($attributes['search_started_at'] !== null) {
                return false; // already started: never reset
            }
            if (!in_array($attributes['status'], ['create', 'pending'], true) || $attributes['delivery_man_id'] !== null) {
                return null; // not ready for search
            }

            if ($attributes['status'] !== 'create') {
                $locked->status = 'create';
                $locked->save();
            }

            return true;
        });

        if ($firstConfirmation === null) {
            return null;
        }

        if ($firstConfirmation === true) {
            // Legacy parity of payment-save ('create' history + notifications), first confirmation only.
            saveOrderHistory(['history_type' => 'create', 'order_id' => $order->id, 'order' => Order::find($order->id)]);
        }

        return app(AutoAssignV2EffectsOrchestrator::class)->tick(Order::findOrFail($order->id));
    }
}
