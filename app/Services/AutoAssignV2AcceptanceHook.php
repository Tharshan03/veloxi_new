<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Auto-Assign V2 — Phase 3M: Driver acceptance of a V2 proposal received through the existing
 * POST /api/order-update/{id} (status=active). The authoritative transition is 3I acceptProposal()
 * (identity, state, configured proposal response window, lock); this hook only maps its result to the HTTP contract and, on
 * success only, keeps the historical side effects of saveOrderHistory('active') (order history +
 * admin/client notifications). No other request field is ever applied. No release/expiration logic
 * here (3I/3J/3K/3L stay authoritative).
 */
class AutoAssignV2AcceptanceHook
{
    private AutoAssignEngineV2 $engine;

    public function __construct(?AutoAssignEngineV2 $engine = null)
    {
        $this->engine = $engine === null ? new AutoAssignEngineV2() : $engine;
    }

    /**
     * @return array{status: int, body: array{message: string, result: string}}
     */
    public function accept(Order $order, User $driver): array
    {
        $result = $this->engine->acceptProposal($order, $driver);

        if ($result === AutoAssignV2AcceptanceResult::Accepted) {
            try {
                saveOrderHistory([
                    'history_type' => 'active',
                    'order_id' => $order->id,
                    'order' => Order::find($order->id),
                ]);
            } catch (Throwable $e) {
                // The acceptance is committed (authoritative); a history/notification failure must not
                // report a false failure to the Driver.
                Log::error('Auto-Assign V2 acceptance history failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }

            return self::response(200, __('message.update_form', ['form' => __('message.order')]), $result);
        }

        if ($result === AutoAssignV2AcceptanceResult::WrongDriver || $result === AutoAssignV2AcceptanceResult::DriverAccountInvalid) {
            return self::response(403, __('message.permission_denied_for_account'), $result);
        }

        // expired, not_pending, not_v2_proposal
        return self::response(409, __('This delivery proposal is no longer available.'), $result);
    }

    private static function response(int $status, string $message, AutoAssignV2AcceptanceResult $result): array
    {
        return ['status' => $status, 'body' => ['message' => $message, 'result' => $result->value]];
    }
}
