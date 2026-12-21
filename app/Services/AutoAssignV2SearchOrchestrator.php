<?php

namespace App\Services;

use App\Exceptions\AutoAssignV2ConfigurationException;
use App\Models\AppSetting;
use App\Models\Order;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Auto-Assign V2 — Phase 3K: deterministic orchestrator of the single continuous search of an order.
 *
 * Built only on the public primitives of the V2 engine (FROZEN 3G/3H/3I/3J, unchanged):
 * proposeAssignment() (atomic proposal, authoritative exclusions re-read after lock),
 * isProposalExpired() (3I rule) and expireProposal() (3J release). This class only owns the
 * search timing state of the order:
 * - search_started_at: historical start of the search (never reset);
 * - search_window_started_at: start of the current active window (reset by "Continue");
 * - search_last_attempt_at: last proposal attempt (any trigger); its 30 s slot counts as attempted;
 * - search_retry_count: number of attempts; search_radius_current: radius of the last attempt;
 * - search_status: 'searching' | 'paused' (distinct from orders.status).
 *
 * Not called by any runtime trigger (no queue, scheduler, listener, route).
 */
class AutoAssignV2SearchOrchestrator
{
    public const SEARCH_STATUS_SEARCHING = 'searching';

    public const SEARCH_STATUS_PAUSED = 'paused';

    /** Safety bound on tick passes (decision -> expiration -> decision again). */
    private const MAX_PASSES = 3;

    private AutoAssignEngineV2 $engine;

    public function __construct(?AutoAssignEngineV2 $engine = null)
    {
        $this->engine = $engine === null ? new AutoAssignEngineV2() : $engine;
    }

    /**
     * One tick of the search.
     *
     * Decision (own transaction, order row locked):
     * - order 'create' without Driver and no search yet -> start it (started = window = now,
     *   search_status = searching);
     * - paused -> Paused; any other search_status -> NotEligible;
     * - active window over (now >= window start + max_initial_search_duration_minutes) -> pause,
     *   no proposal;
     * - radius from the elapsed time since search_started_at (radiusKmAt), never from the number of
     *   ticks: a late worker does not slow the widening;
     * - attempt due when $immediate (event: Driver available, refusal, expiration, Continue), when
     *   never attempted, or when the current 30 s slot is later than the last attempt's slot. The
     *   attempt is reserved (last attempt, count, radius) and committed BEFORE the proposal, so a
     *   concurrent tick never re-attempts the same slot; otherwise NotDue;
     * - 'courier_assigned' V2 proposal: not expired -> Waiting (never another Driver); expired ->
     *   expireProposal() (3J), then a new decision with $immediate = true (immediate retry, or
     *   pause if the window is over).
     * A single pending proposal is guaranteed by proposeAssignment() itself (order row lock).
     *
     * @throws LogicException when called inside an open transaction or on a non-MySQL connection
     * @throws InvalidArgumentException when the order is not persisted
     * @throws AutoAssignV2ConfigurationException when a V2 setting is missing or invalid
     */
    public function tick(Order $order, bool $immediate = false): AutoAssignV2SearchTickResult
    {
        $orderId = self::persistedId($order);
        $settings = $this->settings();

        return $this->tickById($orderId, $immediate, $settings);
    }

    /**
     * "Continue" on a paused search: same search (search_started_at, exclusions, radius kept), new
     * active window starting now, search_status = searching, then an immediate attempt.
     * Concurrent calls resume once (row lock: the second one sees NotPaused).
     *
     * @throws LogicException when called inside an open transaction or on a non-MySQL connection
     * @throws InvalidArgumentException when the order is not persisted
     * @throws AutoAssignV2ConfigurationException when a V2 setting is missing or invalid
     */
    public function continueSearch(Order $order): AutoAssignV2ContinueResult
    {
        $orderId = self::persistedId($order);
        $settings = $this->settings();

        $result = $this->inTransaction(function () use ($orderId) {
            $locked = Order::whereKey($orderId)->lockForUpdate()->first();
            if ($locked === null || !self::isSearchable($locked) || $locked->search_started_at === null) {
                return AutoAssignV2ContinueResult::NotEligible;
            }

            $searchStatus = $locked->getAttributes()['search_status'];
            if ($searchStatus === self::SEARCH_STATUS_SEARCHING) {
                return AutoAssignV2ContinueResult::NotPaused;
            }
            if ($searchStatus !== self::SEARCH_STATUS_PAUSED) {
                return AutoAssignV2ContinueResult::NotEligible;
            }

            $locked->search_status = self::SEARCH_STATUS_SEARCHING;
            $locked->search_window_started_at = Carbon::now();
            $locked->save();

            return AutoAssignV2ContinueResult::Resumed;
        });

        if ($result === AutoAssignV2ContinueResult::Resumed) {
            $this->tickById($orderId, true, $settings);
        }

        return $result;
    }

    /**
     * Deterministic radius: min(max, initial + step * floor(elapsed / interval)), elapsed since
     * search_started_at (microsecond precision on $now). 2 km, +30 s 3 km ... +150 s 7 km, then 7.
     *
     * @throws AutoAssignV2ConfigurationException
     */
    public function radiusKmAt(CarbonInterface $searchStartedAt, CarbonInterface $now): float
    {
        $settings = $this->settings();

        return self::radiusForSlot(self::slotIndex($searchStartedAt, $now, $settings['interval']), $settings);
    }

    /**
     * Validated search settings (fail closed, no fallback).
     *
     * @return array{initial: float, step: float, max: float, interval: int, window: int}
     * @throws AutoAssignV2ConfigurationException
     */
    public function settings(): array
    {
        $setting = AppSetting::first();

        $initial = self::floatSetting($setting, 'initial_search_radius_km', false);
        $step = self::floatSetting($setting, 'search_radius_step_km', true);
        $max = self::floatSetting($setting, 'max_search_radius_km', false);
        if ($max < $initial) {
            throw new AutoAssignV2ConfigurationException('app_settings.max_search_radius_km must be >= initial_search_radius_km.');
        }

        return [
            'initial' => $initial,
            'step' => $step,
            'max' => $max,
            'interval' => self::intSetting($setting, 'auto_assign_retry_interval_seconds'),
            'window' => self::intSetting($setting, 'max_initial_search_duration_minutes'),
        ];
    }

    private function tickById(int $orderId, bool $immediate, array $settings): AutoAssignV2SearchTickResult
    {
        $result = AutoAssignV2SearchTickResult::NotEligible;

        for ($pass = 1; $pass <= self::MAX_PASSES; $pass++) {
            [$action, $result, $radiusKm] = $this->inTransaction(
                fn () => $this->decide($orderId, $immediate, $settings)
            );

            if ($action === 'expire') {
                $order = Order::find($orderId);
                if ($order !== null && $this->engine->expireProposal($order) === AutoAssignV2ReleaseResult::ReleasedExpired) {
                    $immediate = true; // release event: immediate retry (or pause if the window is over)
                }
                continue;
            }

            if ($action === 'attempt') {
                $order = Order::find($orderId);
                if ($order === null) {
                    return AutoAssignV2SearchTickResult::NotEligible;
                }

                return $this->engine->proposeAssignment($order, $radiusKm) === null
                    ? AutoAssignV2SearchTickResult::NoCandidate
                    : AutoAssignV2SearchTickResult::Proposed;
            }

            return $result;
        }

        return $result;
    }

    /**
     * Decision under the order row lock: [action ('attempt'|'expire'|'none'), result, radiusKm].
     */
    private function decide(int $orderId, bool $immediate, array $settings): array
    {
        $locked = Order::whereKey($orderId)->lockForUpdate()->first();
        if ($locked === null) {
            return ['none', AutoAssignV2SearchTickResult::NotEligible, null];
        }

        $attributes = $locked->getAttributes();
        $now = Carbon::now();

        if ($attributes['status'] === AutoAssignEngineV2::PROPOSAL_STATUS) {
            if ($locked->search_started_at === null || $attributes['search_status'] === null
                || $attributes['assignment_proposed_at'] === null) {
                return ['none', AutoAssignV2SearchTickResult::NotEligible, null]; // not a V2 search / legacy
            }

            return $this->engine->isProposalExpired($locked, $now)
                ? ['expire', AutoAssignV2SearchTickResult::Waiting, null]
                : ['none', AutoAssignV2SearchTickResult::Waiting, null];
        }

        if (!self::isSearchable($locked)) {
            return ['none', AutoAssignV2SearchTickResult::NotEligible, null];
        }

        if ($locked->search_started_at === null) {
            $locked->search_started_at = $now;
            $locked->search_window_started_at = $now;
            $locked->search_status = self::SEARCH_STATUS_SEARCHING;
            $locked->search_retry_count = 0;
            $locked->save();
            $locked->refresh();
            $attributes = $locked->getAttributes();
        }

        if ($attributes['search_status'] === self::SEARCH_STATUS_PAUSED) {
            return ['none', AutoAssignV2SearchTickResult::Paused, null];
        }
        if ($attributes['search_status'] !== self::SEARCH_STATUS_SEARCHING || $locked->search_window_started_at === null) {
            return ['none', AutoAssignV2SearchTickResult::NotEligible, null];
        }

        // Active window over: pause until "Continue". Paused time never consumes a window.
        if ($now->greaterThanOrEqualTo($locked->search_window_started_at->copy()->addMinutes($settings['window']))) {
            $locked->search_status = self::SEARCH_STATUS_PAUSED;
            $locked->save();

            return ['none', AutoAssignV2SearchTickResult::Paused, null];
        }

        $slot = self::slotIndex($locked->search_started_at, $now, $settings['interval']);
        $lastAttemptAt = $locked->search_last_attempt_at;
        $due = $immediate
            || $lastAttemptAt === null
            || $slot > self::slotIndex($locked->search_started_at, $lastAttemptAt, $settings['interval']);

        if (!$due) {
            return ['none', AutoAssignV2SearchTickResult::NotDue, null];
        }

        $radiusKm = self::radiusForSlot($slot, $settings);

        // Reserve the attempt before proposing: a concurrent tick now sees this slot as attempted.
        $locked->search_last_attempt_at = $now;
        $locked->search_retry_count = (int) $locked->search_retry_count + 1;
        $locked->search_radius_current = $radiusKm;
        $locked->save();

        return ['attempt', AutoAssignV2SearchTickResult::NoCandidate, $radiusKm];
    }

    /**
     * Decision transaction: MySQL/MariaDB only, never nested (the engine primitives called after it
     * own their transactions). Only the order row is locked, so no deadlock cycle with 3H/3I/3J.
     */
    private function inTransaction(callable $work)
    {
        $connection = DB::connection();
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new LogicException('The V2 search orchestrator requires MySQL/MariaDB row locks.');
        }
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('The V2 search orchestrator must own its transactions.');
        }

        return $connection->transaction($work);
    }

    private static function persistedId(Order $order): int
    {
        $orderId = $order->getKey();
        if (!$order->exists || $orderId === null) {
            throw new InvalidArgumentException('The order must be persisted.');
        }

        return (int) $orderId;
    }

    /** 'create' order without Driver (soft-deleted orders are excluded by the lock query scope). */
    private static function isSearchable(Order $order): bool
    {
        $attributes = $order->getAttributes();

        return $attributes['status'] === AutoAssignEngineV2::PROPOSABLE_ORDER_STATUS && $attributes['delivery_man_id'] === null;
    }

    /** floor((now - start) / interval), microsecond precision; never negative. */
    private static function slotIndex(CarbonInterface $start, CarbonInterface $now, int $intervalSeconds): int
    {
        $elapsedMicro = self::toMicro($now) - self::toMicro($start);
        if ($elapsedMicro <= 0) {
            return 0;
        }

        return intdiv($elapsedMicro, $intervalSeconds * 1000000);
    }

    private static function toMicro(CarbonInterface $at): int
    {
        return (int) $at->format('U') * 1000000 + (int) $at->format('u');
    }

    private static function radiusForSlot(int $slot, array $settings): float
    {
        return min($settings['max'], $settings['initial'] + $settings['step'] * $slot);
    }

    /**
     * Finite number > 0 (or >= 0 when $zeroAllowed); missing row/column, NULL, text, boolean -> exception.
     */
    private static function floatSetting(?AppSetting $setting, string $column, bool $zeroAllowed): float
    {
        $raw = self::rawSetting($setting, $column);
        if (is_bool($raw) || !is_numeric($raw)) {
            throw new AutoAssignV2ConfigurationException("app_settings.{$column} must be a number.");
        }

        $value = (float) $raw;
        if (!is_finite($value) || $value < 0 || (!$zeroAllowed && $value == 0)) {
            throw new AutoAssignV2ConfigurationException("app_settings.{$column} is out of range.");
        }

        return $value;
    }

    /** Integer >= 1 (same rule as the engine's integer settings). */
    private static function intSetting(?AppSetting $setting, string $column): int
    {
        $raw = self::rawSetting($setting, $column);
        $value = is_bool($raw) ? false : filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($value === false) {
            throw new AutoAssignV2ConfigurationException("app_settings.{$column} must be an integer >= 1.");
        }

        return $value;
    }

    private static function rawSetting(?AppSetting $setting, string $column)
    {
        if ($setting === null) {
            throw new AutoAssignV2ConfigurationException('app_settings row is missing.');
        }

        $attributes = $setting->getAttributes();
        if (!array_key_exists($column, $attributes)) {
            throw new AutoAssignV2ConfigurationException("app_settings.{$column} column is missing.");
        }

        return $attributes[$column];
    }
}
