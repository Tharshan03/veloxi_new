<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Auto-Assign V2 — Phase 3L: local runtime ("wake-up") of the V2 search. NO business rule here:
 * the 3K orchestrator decides everything (radius, slot, 15 min window, expiration, proposal) and
 * the 3H/3I/3J primitives stay authoritative. The DB is the only state (nothing kept in memory).
 *
 * - run(): finite runner (pass 1 now, wait until start + interval, pass 2, exit), guarded by a cache
 *   lock with expiry (no concurrent runners; a crashed runner frees it after LOCK_SECONDS);
 * - scanOnce(): every active V2 search -> tick();
 * - onDriverRefusal(): 3J refusal, then immediate retry (tick(order, true)) when the order was released;
 * - onDriverBecameAvailable(): wake the 'searching' V2 searches of the Driver's city (tick(order, true)).
 * No queue, no job, no push.
 */
class AutoAssignV2Runtime
{
    public const LOCK_NAME = 'veloxi:auto-assign-v2-runner';

    /** Lock expiry: longer than one normal run (2 passes, 30 s apart), short after a crash. */
    public const LOCK_SECONDS = 90;

    private const CHUNK = 100;

    private AutoAssignEngineV2 $engine;

    private AutoAssignV2SearchOrchestrator $orchestrator;

    /** @var callable(float): void */
    private $sleeper;

    public function __construct(
        ?AutoAssignEngineV2 $engine = null,
        ?AutoAssignV2SearchOrchestrator $orchestrator = null,
        ?callable $sleeper = null
    ) {
        $this->engine = $engine === null ? new AutoAssignEngineV2() : $engine;
        $this->orchestrator = $orchestrator === null ? new AutoAssignV2SearchOrchestrator($this->engine) : $orchestrator;
        $this->sleeper = $sleeper === null
            ? function (float $seconds): void {
                if ($seconds > 0) {
                    usleep((int) round($seconds * 1000000));
                }
            }
            : $sleeper;
    }

    /**
     * Finite runner: $passes scans, the k-th one at (start + k * interval). Returns null when another
     * runner holds the lock (nothing done), otherwise the per-pass statistics.
     *
     * @return array<int, array<string, int>>|null
     */
    public function run(int $passes = 2, float $intervalSeconds = 30.0): ?array
    {
        $lock = Cache::lock(self::LOCK_NAME, self::LOCK_SECONDS);
        if (!$lock->get()) {
            return null;
        }

        try {
            $startedAt = Carbon::now();
            $stats = [];

            for ($pass = 0; $pass < $passes; $pass++) {
                if ($pass > 0) {
                    $target = $startedAt->copy()->addMicroseconds((int) round($pass * $intervalSeconds * 1000000));
                    $waitMicro = self::micro($target) - self::micro(Carbon::now());
                    ($this->sleeper)(max(0, $waitMicro) / 1000000);
                }
                $stats[] = $this->scanOnce();
            }

            return $stats;
        } finally {
            $lock->release();
        }
    }

    /**
     * One pass over the active V2 searches (chunked by id). Each order is decided by 3K.
     *
     * @return array<string, int> counts per AutoAssignV2SearchTickResult value (+ 'scanned', 'errors')
     */
    public function scanOnce(): array
    {
        $stats = ['scanned' => 0, 'errors' => 0];

        self::activeSearches()->select('id')->chunkById(self::CHUNK, function ($rows) use (&$stats) {
            foreach ($rows as $row) {
                $this->tickOne((int) $row->id, false, $stats);
            }
        });

        return $stats;
    }

    /**
     * Driver refusal of a V2 proposal (3J), then immediate retry when the order was released, so the
     * next Driver is searched now instead of at the next 30 s slot.
     */
    public function onDriverRefusal(Order $order, User $driver): AutoAssignV2ReleaseResult
    {
        $result = $this->engine->refuseProposal($order, $driver);

        if ($result === AutoAssignV2ReleaseResult::ReleasedRefused || $result === AutoAssignV2ReleaseResult::ReleasedExpired) {
            $this->orchestrator->tick($order, true);
        }

        return $result;
    }

    /** The refusing user is not the proposed Driver (nothing was released). */
    public static function isWrongDriverRefusal(AutoAssignV2ReleaseResult $result): bool
    {
        return $result === AutoAssignV2ReleaseResult::WrongDriver;
    }

    /**
     * Driver went OFF -> ON: wake the 'searching' V2 searches of the same city (immediate attempt).
     * Whether this Driver is eligible (GPS, capacity, radius...) is decided by 3G/3H, not here.
     *
     * @return int number of searches woken
     */
    public function onDriverBecameAvailable(User $driver): int
    {
        $cityId = $driver->getAttributes()['city_id'];
        if ($cityId === null) {
            return 0;
        }

        $stats = ['scanned' => 0, 'errors' => 0];

        Order::query()
            ->whereNotNull('search_started_at')
            ->where('search_status', AutoAssignV2SearchOrchestrator::SEARCH_STATUS_SEARCHING)
            ->where('status', AutoAssignEngineV2::PROPOSABLE_ORDER_STATUS)
            ->where('city_id', $cityId)
            ->select('id')
            ->chunkById(self::CHUNK, function ($rows) use (&$stats) {
                foreach ($rows as $row) {
                    $this->tickOne((int) $row->id, true, $stats);
                }
            });

        return $stats['scanned'];
    }

    /**
     * Whether an order belongs to the V2 flow (search started by 3K or V2 proposal written by 3H).
     * Legacy orders have both NULL.
     */
    public static function isV2Order(Order $order): bool
    {
        $attributes = $order->getAttributes();

        return (array_key_exists('search_started_at', $attributes) && $attributes['search_started_at'] !== null)
            || (array_key_exists('assignment_proposed_at', $attributes) && $attributes['assignment_proposed_at'] !== null);
    }

    /**
     * Active V2 searches: 'create' + searching (proposal attempts), or 'courier_assigned' + searching
     * or paused (a pending proposal must still reach its expiration). Paused 'create' searches, other
     * statuses and legacy orders (search_started_at NULL) are never scanned.
     */
    public static function activeSearches(): Builder
    {
        return Order::query()
            ->whereNotNull('search_started_at')
            ->where(function (Builder $query) {
                $query->where(function (Builder $create) {
                    $create->where('status', AutoAssignEngineV2::PROPOSABLE_ORDER_STATUS)
                        ->where('search_status', AutoAssignV2SearchOrchestrator::SEARCH_STATUS_SEARCHING);
                })->orWhere(function (Builder $proposed) {
                    $proposed->where('status', AutoAssignEngineV2::PROPOSAL_STATUS)
                        ->whereIn('search_status', [
                            AutoAssignV2SearchOrchestrator::SEARCH_STATUS_SEARCHING,
                            AutoAssignV2SearchOrchestrator::SEARCH_STATUS_PAUSED,
                        ]);
                });
            });
    }

    /**
     * One tick; a transient SQL error on one order is logged and does not stop the pass (the next pass
     * retries it). Configuration errors propagate (fail closed).
     */
    private function tickOne(int $orderId, bool $immediate, array &$stats): void
    {
        $order = Order::find($orderId);
        if ($order === null) {
            return;
        }

        $stats['scanned']++;
        try {
            $result = $this->orchestrator->tick($order, $immediate)->value;
            $stats[$result] = ($stats[$result] ?? 0) + 1;
        } catch (QueryException $e) {
            $stats['errors']++;
            Log::warning('Auto-Assign V2 tick failed', ['order_id' => $orderId, 'error' => $e->getMessage()]);
        }
    }

    private static function micro(Carbon $at): int
    {
        return (int) $at->format('U') * 1000000 + (int) $at->format('u');
    }
}
