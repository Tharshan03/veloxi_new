<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use LogicException;

/**
 * Auto-Assign V2 — Phase 3N-D: READ-ONLY view of a V2 proposal for the authenticated Driver (future
 * "Nouvelle livraison" screen). Never writes, never locks: one committed read of the order row is the
 * snapshot (state, proposed Driver and proposal instant come from the same row), so a response can
 * never mix two proposals.
 *
 * Authority stays 3I: the state is AutoAssignEngineV2::isProposalExpired() at a single "now"; the
 * published expires_at (stored assignment_proposed_at + configured timeout + DATETIME(0) storage
 * margin) is checked against that same rule on every call (valid AT expires_at, expired 1 µs after);
 * any mismatch fails closed (nothing published).
 *
 * Any state other than PENDING carries no order data at all.
 */
class AutoAssignV2DriverProposal
{
    public const STATE_PENDING = 'PENDING';

    public const STATE_EXPIRED = 'EXPIRED';

    public const STATE_NOT_PENDING = 'NOT_PENDING';

    public const STATE_WRONG_DRIVER = 'WRONG_DRIVER';

    public const STATE_NOT_V2 = 'NOT_V2';

    private AutoAssignEngineV2 $engine;

    public function __construct(?AutoAssignEngineV2 $engine = null)
    {
        $this->engine = $engine === null ? new AutoAssignEngineV2() : $engine;
    }

    /**
     * @return array<string, mixed> ['state' => ...] or the PENDING payload
     */
    public function forDriver(int $orderId, User $driver): array
    {
        $order = Order::find($orderId);
        if ($order === null) {
            return ['state' => self::STATE_NOT_PENDING];
        }

        if (!AutoAssignV2Runtime::isV2Order($order)) {
            return ['state' => self::STATE_NOT_V2];
        }

        $attributes = $order->getAttributes();
        if ($attributes['status'] !== AutoAssignEngineV2::PROPOSAL_STATUS
            || $attributes['delivery_man_id'] === null
            || $attributes['assignment_proposed_at'] === null) {
            return ['state' => self::STATE_NOT_PENDING];
        }

        if ((int) $attributes['delivery_man_id'] !== (int) $driver->getKey()) {
            return ['state' => self::STATE_WRONG_DRIVER];
        }

        $now = Carbon::now();
        try {
            $expired = $this->engine->isProposalExpired($order, $now);
        } catch (InvalidArgumentException $e) {
            return ['state' => self::STATE_NOT_PENDING]; // unreadable proposal instant: not a usable proposal
        }
        if ($expired) {
            return ['state' => self::STATE_EXPIRED];
        }

        $timeoutSeconds = $this->engine->assignmentResponseTimeoutSeconds();
        $expiresAt = $order->assignment_proposed_at->copy()
            ->addSeconds($timeoutSeconds + AutoAssignEngineV2::PROPOSED_AT_STORAGE_MARGIN_SECONDS);

        // Published deadline must be exactly the 3I boundary (else: never publish a wrong countdown).
        if ($this->engine->isProposalExpired($order, $expiresAt->copy())
            || !$this->engine->isProposalExpired($order, $expiresAt->copy()->addMicrosecond())) {
            throw new LogicException('Auto-Assign V2 proposal deadline does not match the acceptance rule.');
        }

        $commission = optional($order->payment)->delivery_man_commission;

        return [
            'state' => self::STATE_PENDING,
            'order_id' => (int) $order->getKey(),
            'delivery_man_commission' => $commission === null ? null : (float) $commission,
            'pickup_distance_km' => $this->pickupDistanceKm($order, $driver),
            'expires_at' => self::iso($expiresAt),
            'server_now' => self::iso($now),
            'remaining_ms' => max(0, (int) floor($now->diffInMilliseconds($expiresAt, false))),
            'timeout_seconds' => $timeoutSeconds,
        ];
    }

    /**
     * Last known Driver position -> pickup point (same Haversine as the 3G selection). NULL when the
     * Driver location is missing/invalid/stale (3G GPS gate) or the pickup point is unusable; never
     * affects the proposal state.
     */
    private function pickupDistanceKm(Order $order, User $driver): ?float
    {
        $driver = User::find($driver->getKey());
        if ($driver === null || !$this->engine->hasFreshUsableLocation($driver)) {
            return null;
        }

        $pickup = $order->pickup_point;
        if (!is_array($pickup) || !self::isCoordinate($pickup['latitude'] ?? null, 90) || !self::isCoordinate($pickup['longitude'] ?? null, 180)) {
            return null;
        }

        $attributes = $driver->getAttributes();

        return round(AutoAssignEngineV2::distanceKm(
            (float) $attributes['latitude'],
            (float) $attributes['longitude'],
            (float) $pickup['latitude'],
            (float) $pickup['longitude']
        ), 2);
    }

    private static function isCoordinate($raw, int $limit): bool
    {
        if (is_bool($raw) || !is_numeric($raw)) {
            return false;
        }
        $value = (float) $raw;

        return is_finite($value) && $value >= -$limit && $value <= $limit;
    }

    private static function iso(Carbon $at): string
    {
        return $at->copy()->utc()->format('Y-m-d\TH:i:s.v\Z');
    }
}
