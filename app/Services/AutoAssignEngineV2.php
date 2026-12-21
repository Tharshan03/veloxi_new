<?php

namespace App\Services;

use App\Exceptions\AutoAssignV2ConfigurationException;
use App\Models\AppSetting;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Auto-Assign V2 engine.
 *
 * Phase 3 — capacity foundation; Phase 3B — availability + capacity gate;
 * Phase 3C — GPS validity + freshness gate; Phase 3G — order-specific eligibility
 * (city, pickup radius, explicit exclusions) + read-only best Driver selection;
 * Phase 3H — atomic proposal (courier_assigned) of the selected Driver;
 * Phase 3I — atomic acceptance of a V2 proposal (courier_assigned -> active);
 * Phase 3J — persistent exclusion + atomic release of a refused / expired proposal.
 * Not called by any production trigger yet:
 * the current engine remains OrderTrait::autoAssignOrder().
 */
class AutoAssignEngineV2
{
    /**
     * Canonical list of order statuses that consume a Driver's Auto-Assign V2 capacity.
     * Explicit positive list: any other status (create, draft, pending, delayed,
     * reschedule, failed, completed, cancelled, unknown values) does not count.
     */
    /**
     * Mean Earth radius used by the Haversine distance (same value as the legacy engine's km unit).
     */
    public const EARTH_RADIUS_KM = 6371.0;

    /**
     * Float tolerance for inclusive distance boundaries (radius, close-driver tolerance): 1 mm.
     * Only absorbs floating-point noise; it never widens a boundary in a product-visible way.
     */
    private const DISTANCE_EPSILON_KM = 1e-6;

    /**
     * Only orders in this status, without Driver, can receive a V2 proposal (same entry state as
     * the legacy engine: order-save / payment-save call autoAssignOrder() on 'create' orders).
     */
    public const PROPOSABLE_ORDER_STATUS = 'create';

    /**
     * The proposal status: counts immediately in CAPACITY_STATUSES.
     */
    public const PROPOSAL_STATUS = 'courier_assigned';

    /**
     * Status of an accepted proposal.
     */
    public const ACCEPTED_STATUS = 'active';

    /**
     * Authoritative V2 exclusions: one row per (order, Driver) for the whole life of the order.
     */
    public const EXCLUSIONS_TABLE = 'order_driver_exclusions';

    public const EXCLUSION_REASON_REFUSED = 'refused';

    public const EXCLUSION_REASON_EXPIRED = 'expired';

    /**
     * TECHNICAL margin (not part of the product timeout): orders.assignment_proposed_at is
     * DATETIME(0) and Laravel truncates microseconds before sending it, so the stored instant S
     * and the real proposal instant T satisfy S <= T < S + 1 s. Expiring only after
     * S + timeout + this margin guarantees the Driver at least `timeout` real seconds
     * (real window between timeout and timeout + 1 s).
     */
    public const PROPOSED_AT_STORAGE_MARGIN_SECONDS = 1;

    /**
     * Total tries of an owned V2 transaction (proposal, acceptance) when MySQL reports a deadlock.
     */
    private const PROPOSAL_TRANSACTION_ATTEMPTS = 3;

    public const CAPACITY_STATUSES = [
        'courier_assigned',
        'active',
        'courier_picked_up',
        'courier_departed',
        'courier_arrived',
    ];

    /**
     * Number of the Driver's non-deleted orders in a capacity-consuming status.
     * Soft-deleted orders are excluded by the Order model's SoftDeletes scope.
     */
    public function activeOrderCount(int $driverId): int
    {
        return Order::where('delivery_man_id', $driverId)
            ->whereIn('status', self::CAPACITY_STATUSES)
            ->count();
    }

    /**
     * Configured capacity limit (app_settings.max_active_orders), the single source of truth.
     *
     * @throws AutoAssignV2ConfigurationException when the setting is missing or invalid
     */
    public function maxActiveOrders(): int
    {
        return self::resolveMaxActiveOrders(AppSetting::first());
    }

    /**
     * Validates the capacity limit from an AppSetting row.
     *
     * @throws AutoAssignV2ConfigurationException
     */
    public static function resolveMaxActiveOrders(?AppSetting $setting): int
    {
        return self::resolveIntegerSetting($setting, 'max_active_orders', 1);
    }

    /**
     * Configured GPS max age in minutes (app_settings.gps_max_age_minutes), the single source of truth.
     *
     * @throws AutoAssignV2ConfigurationException when the setting is missing or invalid
     */
    public function gpsMaxAgeMinutes(): int
    {
        return self::resolveGpsMaxAgeMinutes(AppSetting::first());
    }

    /**
     * Validates the GPS max age from an AppSetting row.
     *
     * @throws AutoAssignV2ConfigurationException
     */
    public static function resolveGpsMaxAgeMinutes(?AppSetting $setting): int
    {
        return self::resolveIntegerSetting($setting, 'gps_max_age_minutes', 1);
    }

    /**
     * Configured close-driver tolerance in metres (app_settings.close_driver_tolerance_meters),
     * the single source of truth for the fairness group.
     *
     * @throws AutoAssignV2ConfigurationException when the setting is missing or invalid
     */
    public function closeDriverToleranceMeters(): int
    {
        return self::resolveCloseDriverToleranceMeters(AppSetting::first());
    }

    /**
     * Validates the close-driver tolerance from an AppSetting row. 0 is valid (nearest only).
     *
     * @throws AutoAssignV2ConfigurationException
     */
    public static function resolveCloseDriverToleranceMeters(?AppSetting $setting): int
    {
        return self::resolveIntegerSetting($setting, 'close_driver_tolerance_meters', 0);
    }

    /**
     * No fallback value: a missing row, a missing column (migration not deployed), NULL,
     * or a value that is not an integer >= $min is a configuration error.
     *
     * @throws AutoAssignV2ConfigurationException
     */
    private static function resolveIntegerSetting(?AppSetting $setting, string $column, int $min): int
    {
        if ($setting === null) {
            throw new AutoAssignV2ConfigurationException('app_settings row is missing.');
        }

        // Raw (uncast) value: the integer cast would turn NULL/garbage into a plausible number.
        $attributes = $setting->getAttributes();

        if (!array_key_exists($column, $attributes)) {
            throw new AutoAssignV2ConfigurationException("app_settings.{$column} column is missing.");
        }

        $raw = $attributes[$column];
        $value = is_bool($raw) ? false : filter_var($raw, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $min],
        ]);

        if ($value === false) {
            throw new AutoAssignV2ConfigurationException("app_settings.{$column} must be an integer >= {$min}.");
        }

        return $value;
    }

    /**
     * Partial candidate gate (Phase 3B): account authorization + voluntary availability + capacity.
     * NOT full assignment eligibility: GPS (Phase 3C) and the order-specific rules
     * (eligibleCandidates(): city, pickup radius, exclusions) are checked elsewhere.
     *
     * users.status = account authorization (admin); users.is_available = the Driver's own
     * voluntary availability toggle. Both are required, independently.
     *
     * Capacity is checked last, so a configuration error surfaces only for Drivers who pass
     * every other check.
     *
     * @throws AutoAssignV2ConfigurationException when max_active_orders is missing or invalid
     */
    public function passesAvailabilityAndCapacityGate(?User $driver): bool
    {
        if ($driver === null || !$driver->exists || $driver->trashed()) {
            return false;
        }

        if ($driver->user_type !== 'delivery_man' || $driver->status !== 1) {
            return false;
        }

        if ($driver->email_verified_at === null
            || $driver->otp_verify_at === null
            || $driver->document_verified_at === null) {
            return false;
        }

        if ($driver->is_available !== true) {
            return false;
        }

        return $this->hasCapacity($driver->id);
    }

    /**
     * Partial candidate gate (Phase 3C): Phase 3B gate + usable and fresh GPS.
     * Still NOT full assignment eligibility: the order-specific rules (city, pickup radius,
     * exclusions) are applied by eligibleCandidates(), selection by selectCandidate().
     *
     * Only decides whether the Driver may receive a NEW proposal; it never affects orders
     * the Driver already holds.
     *
     * @throws AutoAssignV2ConfigurationException when max_active_orders or gps_max_age_minutes
     *         is missing or invalid (only for Drivers reaching the corresponding check)
     */
    public function passesAvailabilityCapacityAndGpsGate(?User $driver): bool
    {
        return $this->passesAvailabilityAndCapacityGate($driver)
            && $this->hasFreshUsableLocation($driver);
    }

    /**
     * Whether the Driver can receive one more order: active_count < max_active_orders.
     *
     * @throws AutoAssignV2ConfigurationException when the setting is missing or invalid
     *         (fail closed: no Driver is considered to have capacity)
     */
    public function hasCapacity(int $driverId): bool
    {
        $max = $this->maxActiveOrders();

        return $this->activeOrderCount($driverId) < $max;
    }

    /**
     * Whether the Driver has usable coordinates, updated recently enough for a NEW proposal.
     *
     * - latitude in [-90, 90], longitude in [-180, 180], numeric (0 is valid);
     * - last_location_update_at present and 0 <= age <= gps_max_age_minutes (boundary inclusive);
     * - a timestamp in the future fails: it is written by the server (UpdateUserStatus,
     *   date() in app timezone), so a future value means corrupted data or a clock issue.
     *
     * @throws AutoAssignV2ConfigurationException when gps_max_age_minutes is missing or invalid
     */
    public function hasFreshUsableLocation(User $driver): bool
    {
        $maxAgeMinutes = $this->gpsMaxAgeMinutes();

        // Raw values: a column that was not loaded counts as missing.
        $attributes = $driver->getAttributes();
        $latitude = array_key_exists('latitude', $attributes) ? $attributes['latitude'] : null;
        $longitude = array_key_exists('longitude', $attributes) ? $attributes['longitude'] : null;

        if (!self::isValidCoordinate($latitude, 90) || !self::isValidCoordinate($longitude, 180)) {
            return false;
        }

        $updatedAt = self::locationTimestamp($driver);
        if ($updatedAt === null) {
            return false;
        }

        $now = Carbon::now();

        if ($updatedAt->greaterThan($now)) {
            return false;
        }

        return $updatedAt->greaterThanOrEqualTo($now->copy()->subMinutes($maxAgeMinutes));
    }

    /**
     * Phase 3G — best Driver for THIS order within THIS search radius. READ-ONLY: chooses only;
     * writes nothing (no assignment, status, proposal, last_assigned_at, search state, job or push).
     *
     * Product order (frozen): eligibility (eligibleCandidates) -> minimal active load ->
     * proximity (d0 = nearest of that load group) -> fairness group (distance <= d0 + tolerance)
     * -> oldest last_assigned_at, NULL (never assigned by V2) first -> nearest -> smallest id.
     * Fairness never lets a Driver beyond d0 + tolerance overtake, nor overrides the load rule.
     *
     * @param  array  $excludedDriverIds  explicit exclusions for this search (normalized; garbage ignored)
     *
     * @throws AutoAssignV2ConfigurationException when a V2 setting is missing or invalid (fail closed)
     * @throws InvalidArgumentException when $radiusKm is not a finite number > 0
     */
    public function selectCandidate(Order $order, float $radiusKm, array $excludedDriverIds = []): ?User
    {
        // Config first: an invalid tolerance always fails, even when no Driver is around.
        $toleranceKm = $this->closeDriverToleranceMeters() / 1000;

        $candidates = $this->eligibleCandidates($order, $radiusKm, $excludedDriverIds);
        if ($candidates === []) {
            return null;
        }

        // 1. Minimal active load (load beats proximity).
        $minLoad = min(array_column($candidates, 'active_count'));
        $candidates = array_values(array_filter(
            $candidates,
            fn (array $candidate) => $candidate['active_count'] === $minLoad
        ));

        // 2. Proximity: d0 = nearest Driver of the minimal-load group.
        $d0 = min(array_column($candidates, 'distance_km'));

        // 3. Close group (inclusive boundary).
        $group = array_values(array_filter(
            $candidates,
            fn (array $candidate) => $candidate['distance_km'] <= $d0 + $toleranceKm + self::DISTANCE_EPSILON_KM
        ));

        // 4. Fairness: NULL first, then oldest last_assigned_at; then nearest; then smallest id.
        usort($group, function (array $a, array $b): int {
            return [$a['assigned_rank'], $a['assigned_at'], $a['distance_km'], $a['driver']->id]
                <=> [$b['assigned_rank'], $b['assigned_at'], $b['distance_km'], $b['driver']->id];
        });

        return $group[0]['driver'];
    }

    /**
     * Phase 3G — Drivers eligible for THIS order within THIS radius, ordered by user id. READ-ONLY.
     *
     * A Driver is a candidate when ALL hold:
     * - same city as the order (orders.city_id = users.city_id; order without city -> none);
     * - not in the explicit exclusion list (legacy orders.cancelled_delivery_man_ids is NOT read);
     * - the order pickup has valid coordinates (otherwise -> none);
     * - distance Driver <-> pickup <= $radiusKm (Haversine, km, boundary inclusive);
     * - passesAvailabilityCapacityAndGpsGate() (Phases 3B/3C, reused as is).
     * No Order <-> Driver vehicle matching: the client never chooses a vehicle.
     *
     * @return array<int, array{driver: User, distance_km: float, active_count: int,
     *                          assigned_rank: int, assigned_at: int}>
     *
     * @throws AutoAssignV2ConfigurationException when a V2 setting is missing or invalid
     * @throws InvalidArgumentException when $radiusKm is not a finite number > 0
     */
    public function eligibleCandidates(Order $order, float $radiusKm, array $excludedDriverIds = []): array
    {
        if (!is_finite($radiusKm) || $radiusKm <= 0) {
            throw new InvalidArgumentException('Search radius must be a finite number of km > 0.');
        }

        $pickup = self::pickupCoordinates($order);
        $orderAttributes = $order->getAttributes();
        $rawCityId = array_key_exists('city_id', $orderAttributes) ? $orderAttributes['city_id'] : null;
        $cityId = is_bool($rawCityId) ? false : filter_var($rawCityId, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($pickup === null || $cityId === false) {
            return [];
        }

        // SQL narrows to the order's city Drivers; the 3B/3C gate below stays authoritative.
        $drivers = User::where('city_id', $cityId)
            ->where('user_type', 'delivery_man')
            ->whereNotIn('id', self::normalizeExcludedDriverIds($excludedDriverIds))
            ->orderBy('id')
            ->get();

        $inRadius = [];
        foreach ($drivers as $driver) {
            $attributes = $driver->getAttributes();
            $latitude = array_key_exists('latitude', $attributes) ? $attributes['latitude'] : null;
            $longitude = array_key_exists('longitude', $attributes) ? $attributes['longitude'] : null;

            // Invalid coordinates would be rejected by the GPS gate anyway; skip the distance.
            if (!self::isValidCoordinate($latitude, 90) || !self::isValidCoordinate($longitude, 180)) {
                continue;
            }

            $distanceKm = self::distanceKm($pickup[0], $pickup[1], (float) $latitude, (float) $longitude);
            if ($distanceKm > $radiusKm + self::DISTANCE_EPSILON_KM) {
                continue;
            }

            if (!$this->passesAvailabilityCapacityAndGpsGate($driver)) {
                continue;
            }

            $inRadius[] = ['driver' => $driver, 'distance_km' => $distanceKm];
        }

        $counts = $this->activeOrderCounts(array_map(fn (array $c) => $c['driver']->id, $inRadius));

        $candidates = [];
        foreach ($inRadius as $candidate) {
            $assignedAt = self::lastAssignedTimestamp($candidate['driver']);
            $candidates[] = $candidate + [
                'active_count' => $counts[$candidate['driver']->id],
                // NULL = never assigned by V2 -> highest fairness priority.
                'assigned_rank' => $assignedAt === null ? 0 : 1,
                'assigned_at' => $assignedAt === null ? 0 : $assignedAt,
            ];
        }

        return $candidates;
    }

    /**
     * Phase 3H — atomically turns the Phase 3G best candidate into a proposal:
     * order.delivery_man_id, order.status = courier_assigned, order.assignment_proposed_at = now,
     * driver.last_assigned_at = now (same instant), all committed together or not at all.
     *
     * Transaction (READ COMMITTED, owned by this method):
     * - reload + lock the order row (FOR UPDATE) — the $order argument is never trusted nor mutated;
     * - order must still be proposable (status 'create', no Driver, not soft-deleted),
     *   otherwise null without any write (idempotent);
     * - effective exclusions = authoritative order_driver_exclusions rows (read after the order
     *   lock) UNION the caller's $excludedDriverIds (post-3J correction);
     * - selectCandidate() (Phase 3G, unchanged) on the locked order;
     * - lock the chosen Driver row (FOR UPDATE);
     * - after the lock, re-run the full 3G eligibility (eligibleCandidates(): city, radius,
     *   exclusions, 3B/3C gates with a capacity recount) and require the Driver to still be in it;
     * - if not, exclude that Driver for this call only and select again (next candidate);
     * - otherwise write the proposal explicitly (no mass assignment) and commit.
     *
     * Why READ COMMITTED: orders.delivery_man_id has no index, so a locking capacity count would
     * lock the whole orders table. Instead, the Driver row lock serializes concurrent proposals for
     * the same Driver, and READ COMMITTED makes the recount after that lock see every proposal
     * committed meanwhile (REPEATABLE READ would reuse a stale snapshot).
     *
     * No side effect: no order history, notification, push, job, search_* or exclusion persistence.
     * Not called by any runtime trigger.
     *
     * @throws LogicException when called inside an open transaction or on a non-MySQL connection
     * @throws InvalidArgumentException when the order is not persisted or $radiusKm is invalid
     * @throws AutoAssignV2ConfigurationException when a V2 setting is missing or invalid (fail closed)
     */
    public function proposeAssignment(Order $order, float $radiusKm, array $excludedDriverIds = []): ?User
    {
        if (!is_finite($radiusKm) || $radiusKm <= 0) {
            throw new InvalidArgumentException('Search radius must be a finite number of km > 0.');
        }

        $orderId = $order->getKey();
        if (!$order->exists || $orderId === null) {
            throw new InvalidArgumentException('The order must be persisted.');
        }

        $excluded = self::normalizeExcludedDriverIds($excludedDriverIds);

        return $this->runOwnedTransaction(
            'proposeAssignment',
            fn () => $this->proposeInTransaction((int) $orderId, $radiusKm, $excluded)
        );
    }

    /**
     * Phase 3I — the proposed Driver accepts a V2 proposal: courier_assigned -> active, atomically.
     *
     * Transaction (same owned READ COMMITTED transaction + deadlock replay as proposeAssignment()):
     * - reload + lock the order row (FOR UPDATE); the $order argument is never trusted nor mutated;
     * - still courier_assigned with a Driver, else NotPending;
     * - delivery_man_id must be $driver, else WrongDriver (the Driver is never re-chosen);
     * - the Driver account, reloaded, must still be an active Driver (not deleted, delivery_man,
     *   status 1), else DriverAccountInvalid;
     * - assignment_proposed_at must be present (V2 proposal), else NotV2Proposal: no fallback on
     *   created_at/updated_at, a legacy proposal is never converted;
     * - not expired (isProposalExpired(), clock read AFTER the lock), else Expired;
     * - status = active, saved. delivery_man_id, assignment_proposed_at and last_assigned_at kept.
     *
     * Deliberately NOT re-checked: is_available, GPS, radius, proximity, fairness, capacity. They
     * gate NEW proposals only; the capacity slot is already held by courier_assigned (both statuses
     * are in CAPACITY_STATUSES, so the load does not change).
     *
     * An expired proposal is only reported: no release, exclusion, retry or new proposal here.
     * No history, notification or push. Not called by any runtime trigger.
     *
     * @throws LogicException when called inside an open transaction or on a non-MySQL connection
     * @throws InvalidArgumentException when the order or the Driver is not persisted
     * @throws AutoAssignV2ConfigurationException when assignment_response_timeout_seconds is invalid
     */
    public function acceptProposal(Order $order, User $driver): AutoAssignV2AcceptanceResult
    {
        $orderId = $order->getKey();
        if (!$order->exists || $orderId === null) {
            throw new InvalidArgumentException('The order must be persisted.');
        }

        $driverId = $driver->getKey();
        if (!$driver->exists || $driverId === null) {
            throw new InvalidArgumentException('The Driver must be persisted.');
        }

        // Config first: an invalid timeout always fails closed.
        $timeoutSeconds = $this->assignmentResponseTimeoutSeconds();

        return $this->runOwnedTransaction(
            'acceptProposal',
            fn () => $this->acceptInTransaction((int) $orderId, (int) $driverId, $timeoutSeconds)
        );
    }

    /**
     * Whether a V2 proposal is expired at $now, with S = stored assignment_proposed_at:
     * valid while $now <= S + timeout + PROPOSED_AT_STORAGE_MARGIN_SECONDS (boundary included,
     * microsecond precision), expired strictly after. Single rule shared with acceptProposal()
     * and the future timeout.
     *
     * @throws InvalidArgumentException when the order has no readable assignment_proposed_at
     * @throws AutoAssignV2ConfigurationException when assignment_response_timeout_seconds is invalid
     */
    public function isProposalExpired(Order $order, CarbonInterface $now): bool
    {
        $proposedAt = self::proposedAt($order);
        if ($proposedAt === null) {
            throw new InvalidArgumentException('Not a V2 proposal: assignment_proposed_at is missing.');
        }

        return self::isExpiredAt($proposedAt, $this->assignmentResponseTimeoutSeconds(), $now);
    }

    /**
     * Configured proposal response window (app_settings.assignment_response_timeout_seconds).
     *
     * @throws AutoAssignV2ConfigurationException when the setting is missing or invalid
     */
    public function assignmentResponseTimeoutSeconds(): int
    {
        return self::resolveAssignmentResponseTimeoutSeconds(AppSetting::first());
    }

    /**
     * Validates the proposal response window from an AppSetting row (integer >= 1).
     *
     * @throws AutoAssignV2ConfigurationException
     */
    public static function resolveAssignmentResponseTimeoutSeconds(?AppSetting $setting): int
    {
        return self::resolveIntegerSetting($setting, 'assignment_response_timeout_seconds', 1);
    }

    /**
     * Body of acceptProposal(), inside the transaction.
     */
    private function acceptInTransaction(int $orderId, int $driverId, int $timeoutSeconds): AutoAssignV2AcceptanceResult
    {
        $lockedOrder = Order::whereKey($orderId)->lockForUpdate()->first();
        if ($lockedOrder === null) {
            return AutoAssignV2AcceptanceResult::NotPending;
        }

        $attributes = $lockedOrder->getAttributes();
        $status = array_key_exists('status', $attributes) ? $attributes['status'] : null;
        $assignedId = array_key_exists('delivery_man_id', $attributes) ? $attributes['delivery_man_id'] : null;

        if ($status !== self::PROPOSAL_STATUS || $assignedId === null) {
            return AutoAssignV2AcceptanceResult::NotPending;
        }

        if ((int) $assignedId !== $driverId) {
            return AutoAssignV2AcceptanceResult::WrongDriver;
        }

        $driver = User::whereKey($driverId)->first();
        if ($driver === null || $driver->user_type !== 'delivery_man' || $driver->status !== 1) {
            return AutoAssignV2AcceptanceResult::DriverAccountInvalid;
        }

        $proposedAt = self::proposedAt($lockedOrder);
        if ($proposedAt === null) {
            return AutoAssignV2AcceptanceResult::NotV2Proposal;
        }

        // Clock read after the lock: a concurrent holder may have delayed us past the deadline.
        if (self::isExpiredAt($proposedAt, $timeoutSeconds, Carbon::now())) {
            return AutoAssignV2AcceptanceResult::Expired;
        }

        $lockedOrder->status = self::ACCEPTED_STATUS;
        $lockedOrder->save();

        return AutoAssignV2AcceptanceResult::Accepted;
    }

    /**
     * Phase 3J — the proposed Driver refuses a V2 proposal. One transaction (owned, READ COMMITTED,
     * deadlock replay): lock order -> still courier_assigned with a Driver (else NotPending) ->
     * Driver = delivery_man_id (else WrongDriver) -> assignment_proposed_at present (else
     * NotV2Proposal) -> exclusion + release. The reason is decided under lock with the 3I rule:
     * already expired -> 'expired' (ReleasedExpired), otherwise 'refused' (ReleasedRefused).
     *
     * Release = exclusion row + status 'create' + delivery_man_id NULL + assignment_proposed_at
     * NULL. Never touches is_available, GPS, last_assigned_at, other orders, legacy
     * cancelled_delivery_man_ids. No new proposal, history, notification or push.
     *
     * @throws LogicException when called inside an open transaction or on a non-MySQL connection
     * @throws InvalidArgumentException when the order or the Driver is not persisted
     * @throws AutoAssignV2ConfigurationException when assignment_response_timeout_seconds is invalid
     */
    public function refuseProposal(Order $order, User $driver): AutoAssignV2ReleaseResult
    {
        $orderId = $order->getKey();
        if (!$order->exists || $orderId === null) {
            throw new InvalidArgumentException('The order must be persisted.');
        }

        $driverId = $driver->getKey();
        if (!$driver->exists || $driverId === null) {
            throw new InvalidArgumentException('The Driver must be persisted.');
        }

        $timeoutSeconds = $this->assignmentResponseTimeoutSeconds();

        return $this->runOwnedTransaction(
            'refuseProposal',
            fn () => $this->releaseInTransaction((int) $orderId, (int) $driverId, $timeoutSeconds)
        );
    }

    /**
     * Phase 3J — releases a V2 proposal only if it is really expired (3I rule, clock after lock):
     * exclusion reason 'expired' + release, in one transaction. Not expired -> NotExpired, nothing
     * written. Engine operation only: nothing schedules it yet.
     *
     * @throws LogicException when called inside an open transaction or on a non-MySQL connection
     * @throws InvalidArgumentException when the order is not persisted
     * @throws AutoAssignV2ConfigurationException when assignment_response_timeout_seconds is invalid
     */
    public function expireProposal(Order $order): AutoAssignV2ReleaseResult
    {
        $orderId = $order->getKey();
        if (!$order->exists || $orderId === null) {
            throw new InvalidArgumentException('The order must be persisted.');
        }

        $timeoutSeconds = $this->assignmentResponseTimeoutSeconds();

        return $this->runOwnedTransaction(
            'expireProposal',
            fn () => $this->releaseInTransaction((int) $orderId, null, $timeoutSeconds)
        );
    }

    /**
     * Phase 3J — READ-ONLY: Driver ids excluded for this order (authoritative V2 source), sorted,
     * in the format expected by selectCandidate() / proposeAssignment() $excludedDriverIds.
     *
     * Re-read by proposeAssignment() AFTER locking the order (post-3J correction), so a list read
     * by a caller before the lock can never re-propose an excluded Driver.
     *
     * @return int[]
     */
    public function excludedDriverIds(Order $order): array
    {
        $orderId = $order->getKey();
        if ($orderId === null) {
            return [];
        }

        return DB::table(self::EXCLUSIONS_TABLE)
            ->where('order_id', $orderId)
            ->orderBy('delivery_man_id')
            ->pluck('delivery_man_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Shared release body. $refusingDriverId NULL = timeout (no identity, must be expired);
     * otherwise refusal by that Driver (reason decided by the expiry state under lock).
     */
    private function releaseInTransaction(int $orderId, ?int $refusingDriverId, int $timeoutSeconds): AutoAssignV2ReleaseResult
    {
        $lockedOrder = Order::whereKey($orderId)->lockForUpdate()->first();
        if ($lockedOrder === null) {
            return AutoAssignV2ReleaseResult::NotPending;
        }

        $attributes = $lockedOrder->getAttributes();
        $status = array_key_exists('status', $attributes) ? $attributes['status'] : null;
        $assignedId = array_key_exists('delivery_man_id', $attributes) ? $attributes['delivery_man_id'] : null;

        if ($status !== self::PROPOSAL_STATUS || $assignedId === null) {
            return AutoAssignV2ReleaseResult::NotPending;
        }

        if ($refusingDriverId !== null && (int) $assignedId !== $refusingDriverId) {
            return AutoAssignV2ReleaseResult::WrongDriver;
        }

        $proposedAt = self::proposedAt($lockedOrder);
        if ($proposedAt === null) {
            return AutoAssignV2ReleaseResult::NotV2Proposal;
        }

        // Clock read after the lock; same rule as acceptance (3I), no other time logic.
        $expired = self::isExpiredAt($proposedAt, $timeoutSeconds, Carbon::now());

        if ($refusingDriverId === null && !$expired) {
            return AutoAssignV2ReleaseResult::NotExpired;
        }

        $reason = $expired ? self::EXCLUSION_REASON_EXPIRED : self::EXCLUSION_REASON_REFUSED;
        $now = Carbon::now();

        // 1. Exclusion (UNIQUE(order_id, delivery_man_id) enforced by the DB). Releases of one order
        //    are serialized by the order lock; an already existing pair keeps its first reason.
        try {
            DB::table(self::EXCLUSIONS_TABLE)->insert([
                'order_id' => $orderId,
                'delivery_man_id' => (int) $assignedId,
                'reason' => $reason,
                'assignment_proposed_at' => $proposedAt->format('Y-m-d H:i:s'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException $e) {
            if (!self::isDuplicateKey($e)) {
                throw $e;
            }
        }

        // 2. Release (same transaction): no longer proposed, no longer in the Driver's capacity.
        $lockedOrder->delivery_man_id = null;
        $lockedOrder->status = self::PROPOSABLE_ORDER_STATUS;
        $lockedOrder->assignment_proposed_at = null;
        $lockedOrder->save();

        return $expired ? AutoAssignV2ReleaseResult::ReleasedExpired : AutoAssignV2ReleaseResult::ReleasedRefused;
    }

    private static function isDuplicateKey(QueryException $e): bool
    {
        $info = $e->errorInfo;

        return is_array($info) && isset($info[1]) && (int) $info[1] === 1062;
    }

    /**
     * Strict rule on the stored instant S: expired only when $now > S + timeout + storage margin.
     * The product timeout stays assignment_response_timeout_seconds; the extra second only
     * compensates the DATETIME(0) truncation (see PROPOSED_AT_STORAGE_MARGIN_SECONDS).
     */
    private static function isExpiredAt(CarbonInterface $proposedAt, int $timeoutSeconds, CarbonInterface $now): bool
    {
        $deadline = $proposedAt->copy()->addSeconds($timeoutSeconds + self::PROPOSED_AT_STORAGE_MARGIN_SECONDS);

        return $now->greaterThan($deadline);
    }

    /**
     * orders.assignment_proposed_at as Carbon; NULL when absent or unreadable (never a fallback).
     */
    private static function proposedAt(Order $order): ?CarbonInterface
    {
        $attributes = $order->getAttributes();
        if (!array_key_exists('assignment_proposed_at', $attributes) || $attributes['assignment_proposed_at'] === null) {
            return null;
        }

        try {
            $value = $order->assignment_proposed_at;
        } catch (Throwable $e) {
            return null;
        }

        return $value instanceof CarbonInterface ? $value : null;
    }

    /**
     * Runs $work in a transaction owned by $method: MySQL/MariaDB only, never nested, isolation
     * READ COMMITTED (set before each BEGIN), whole transaction replayed on deadlock (1213/40001)
     * up to PROPOSAL_TRANSACTION_ATTEMPTS tries in total; other errors are not replayed.
     *
     * @throws LogicException
     */
    private function runOwnedTransaction(string $method, callable $work)
    {
        $connection = DB::connection();
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new LogicException("{$method}() requires MySQL/MariaDB row locks.");
        }
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException("{$method}() must own its transaction (isolation + atomicity).");
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                // Applies to the next transaction only; re-issued on every retry.
                $connection->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');

                return $connection->transaction($work);
            } catch (QueryException $e) {
                if (!self::isDeadlock($e) || $attempt >= self::PROPOSAL_TRANSACTION_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Body of proposeAssignment(), inside the transaction.
     */
    private function proposeInTransaction(int $orderId, float $radiusKm, array $excluded): ?User
    {
        $lockedOrder = Order::whereKey($orderId)->lockForUpdate()->first();

        if (!self::isProposable($lockedOrder)) {
            return null;
        }

        // Post-3J correction: authoritative V2 exclusions (order_driver_exclusions) re-read AFTER the
        // order lock (READ COMMITTED: sees every refusal/expiration committed before the lock). The
        // caller's list may be stale: it can only ADD exclusions, never remove a DB one.
        $excluded = self::normalizeExcludedDriverIds(array_merge($this->excludedDriverIds($lockedOrder), $excluded));

        while (true) {
            $candidate = $this->selectCandidate($lockedOrder, $radiusKm, $excluded);
            if ($candidate === null) {
                return null;
            }

            $driver = User::whereKey($candidate->id)->lockForUpdate()->first();

            if ($driver !== null && $this->isStillEligible($lockedOrder, $radiusKm, $excluded, $driver->id)) {
                $now = Carbon::now();

                $lockedOrder->delivery_man_id = $driver->id;
                $lockedOrder->status = self::PROPOSAL_STATUS;
                $lockedOrder->assignment_proposed_at = $now;
                $lockedOrder->save();

                $driver->last_assigned_at = $now;
                $driver->save();

                return $driver;
            }

            // Changed between selection and lock: exclude for this call only, try the next one.
            $excluded[] = $candidate->id;
        }
    }

    /**
     * Whether the locked order can still receive a proposal.
     */
    private static function isProposable(?Order $order): bool
    {
        if ($order === null) {
            return false; // missing or soft-deleted
        }

        $attributes = $order->getAttributes();

        return array_key_exists('status', $attributes)
            && $attributes['status'] === self::PROPOSABLE_ORDER_STATUS
            && array_key_exists('delivery_man_id', $attributes)
            && $attributes['delivery_man_id'] === null;
    }

    /**
     * Post-lock re-validation: the Driver must still be a Phase 3G candidate for this order, with
     * the data visible after its row lock (account, availability, GPS, city, radius, exclusions,
     * capacity recount). Reuses eligibleCandidates() instead of duplicating any rule.
     */
    private function isStillEligible(Order $order, float $radiusKm, array $excluded, int $driverId): bool
    {
        foreach ($this->eligibleCandidates($order, $radiusKm, $excluded) as $candidate) {
            if ($candidate['driver']->id === $driverId) {
                return true;
            }
        }

        return false;
    }

    private static function isDeadlock(QueryException $e): bool
    {
        $info = $e->errorInfo;

        return (is_array($info) && isset($info[1]) && (int) $info[1] === 1213)
            || (string) $e->getCode() === '40001';
    }

    /**
     * Active order count per Driver in ONE query, with exactly the same CAPACITY_STATUSES
     * (and SoftDeletes scope) as activeOrderCount(). Every requested id is present (0 if none).
     *
     * @param  int[]  $driverIds
     * @return array<int, int>
     */
    public function activeOrderCounts(array $driverIds): array
    {
        if ($driverIds === []) {
            return [];
        }

        $counts = array_fill_keys($driverIds, 0);

        $rows = Order::whereIn('delivery_man_id', $driverIds)
            ->whereIn('status', self::CAPACITY_STATUSES)
            ->groupBy('delivery_man_id')
            ->selectRaw('delivery_man_id, COUNT(*) AS active_count')
            ->get();

        foreach ($rows as $row) {
            $counts[(int) $row->delivery_man_id] = (int) $row->active_count;
        }

        return $counts;
    }

    /**
     * Normalizes an exclusion list: strictly positive integers (ints or integer strings, trimmed),
     * de-duplicated, first-occurrence order. Anything else (bool, null, float-like, text, arrays)
     * cannot identify a Driver and is dropped.
     *
     * @return int[]
     */
    public static function normalizeExcludedDriverIds(array $ids): array
    {
        $normalized = [];

        foreach ($ids as $id) {
            if (!is_int($id) && !is_string($id)) {
                continue;
            }

            $value = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($value !== false && !in_array($value, $normalized, true)) {
                $normalized[] = $value;
            }
        }

        return $normalized;
    }

    /**
     * Great-circle distance in km (Haversine). Deterministic, symmetric.
     */
    public static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_KM * asin(min(1.0, sqrt($a)));
    }

    /**
     * Pickup [latitude, longitude] from orders.pickup_point (JSON text decoded by the Order
     * accessor; the app stores coordinates as strings). NULL when absent or invalid.
     *
     * @return array{0: float, 1: float}|null
     */
    private static function pickupCoordinates(Order $order): ?array
    {
        try {
            $pickup = $order->pickup_point;
        } catch (Throwable $e) {
            return null;
        }

        if (!is_array($pickup)
            || !array_key_exists('latitude', $pickup)
            || !array_key_exists('longitude', $pickup)
            || !self::isValidCoordinate($pickup['latitude'], 90)
            || !self::isValidCoordinate($pickup['longitude'], 180)) {
            return null;
        }

        return [(float) $pickup['latitude'], (float) $pickup['longitude']];
    }

    /**
     * Unix timestamp of users.last_assigned_at; NULL when never assigned by V2. An unreadable
     * value ranks as the most recent possible (lowest fairness priority), never as "never".
     */
    private static function lastAssignedTimestamp(User $driver): ?int
    {
        $attributes = $driver->getAttributes();
        if (!array_key_exists('last_assigned_at', $attributes) || $attributes['last_assigned_at'] === null) {
            return null;
        }

        try {
            $value = $driver->last_assigned_at;
        } catch (Throwable $e) {
            return PHP_INT_MAX;
        }

        return $value instanceof CarbonInterface ? $value->getTimestamp() : PHP_INT_MAX;
    }

    /**
     * users.latitude/longitude are nullable strings written unvalidated from the app.
     */
    private static function isValidCoordinate($raw, int $limit): bool
    {
        if (is_bool($raw) || !is_numeric($raw)) {
            return false;
        }

        $value = (float) $raw;

        return is_finite($value) && $value >= -$limit && $value <= $limit;
    }

    private static function locationTimestamp(User $driver): ?CarbonInterface
    {
        try {
            $value = $driver->last_location_update_at;
        } catch (Throwable $e) {
            return null;
        }

        return $value instanceof CarbonInterface ? $value : null;
    }
}
