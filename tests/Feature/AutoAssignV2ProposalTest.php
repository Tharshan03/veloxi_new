<?php

namespace Tests\Feature;

use App\Exceptions\AutoAssignV2ConfigurationException;
use App\Models\Order;
use App\Models\User;
use App\Services\AutoAssignEngineV2;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Auto-Assign V2 — Phase 3H: atomic proposal (courier_assigned).
 *
 * Runs ONLY against the local test database (veloxi_local_test).
 *
 * NOT wrapped in DatabaseTransactions: proposeAssignment() must own its transaction, and the
 * concurrency tests need data committed and visible to a second, real MySQL connection (a child
 * PHP process with its own PDO connection). Every fixture lives in a dedicated city and is
 * deleted in tearDown(); app_settings values are restored.
 *
 * Geometry: pickup at (48.9, 2.4); Drivers due north on the same meridian at N km.
 */
class AutoAssignV2ProposalTest extends TestCase
{
    private const CITY = 990101;

    private const PICKUP_LAT = 48.9;

    private const PICKUP_LNG = 2.4;

    /** Time the competing connection keeps its row lock. */
    private const HOLD_MS = 1500;

    /** Test-only MySQL trigger used to make a proposal write fail for real (dropped in tearDown). */
    private const FAIL_TRIGGER = 'v2t_proposal_users_fail';

    private AutoAssignEngineV2 $engine;

    private array $driverIds = [];

    private array $orderIds = [];

    private ?array $settingsBackup = null;

    public function createApplication()
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';
        $app->loadEnvironmentFrom('.env.localtest');
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $database = DB::connection()->getDatabaseName();
        if ($database !== 'veloxi_local_test') {
            $this->fail("Refusing to run against database '{$database}': only veloxi_local_test is allowed.");
        }

        // Real clock: the competing process writes with the DB/PHP clock too.
        $this->engine = new AutoAssignEngineV2();
        $this->settingsBackup = (array) DB::table('app_settings')
            ->select('id', 'max_active_orders', 'gps_max_age_minutes', 'close_driver_tolerance_meters')
            ->first();
        DB::table('app_settings')->update([
            'max_active_orders' => 5,
            'gps_max_age_minutes' => 5,
            'close_driver_tolerance_meters' => 500,
        ]);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        DB::unprepared('DROP TRIGGER IF EXISTS ' . self::FAIL_TRIGGER);

        DB::table('orders')->where('city_id', self::CITY)->delete();
        if ($this->driverIds !== []) {
            DB::table('orders')->whereIn('delivery_man_id', $this->driverIds)->delete();
            DB::table('users')->whereIn('id', $this->driverIds)->delete();
        }
        if ($this->orderIds !== []) {
            DB::table('orders')->whereIn('id', $this->orderIds)->delete();
        }
        if ($this->settingsBackup !== null) {
            $id = $this->settingsBackup['id'];
            unset($this->settingsBackup['id']);
            DB::table('app_settings')->where('id', $id)->update($this->settingsBackup);
        }

        Carbon::setTestNow();

        parent::tearDown();
    }

    // Fixtures (committed)

    private static function latNorth(float $km): string
    {
        return sprintf('%.12F', self::PICKUP_LAT + rad2deg($km / AutoAssignEngineV2::EARTH_RADIUS_KM));
    }

    private function createDriver(float $km, array $overrides = []): User
    {
        $suffix = uniqid('propv2_', true);
        $now = Carbon::now();

        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Proposal V2 test driver',
            'email' => $suffix . '@example.test',
            'username' => $suffix,
            'password' => 'not-a-real-hash',
            'user_type' => 'delivery_man',
            'status' => 1,
            'city_id' => self::CITY,
            'email_verified_at' => $now,
            'otp_verify_at' => $now,
            'document_verified_at' => $now,
            'is_available' => 1,
            'latitude' => self::latNorth($km),
            'longitude' => sprintf('%.12F', self::PICKUP_LNG),
            'last_location_update_at' => $now,
            'last_assigned_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
        $this->driverIds[] = $id;

        return User::withTrashed()->findOrFail($id);
    }

    private function createOrder(array $overrides = []): Order
    {
        $now = Carbon::now();

        $id = DB::table('orders')->insertGetId(array_merge([
            'status' => 'create',
            'city_id' => self::CITY,
            'pickup_point' => json_encode([
                'address' => 'Test pickup',
                'latitude' => sprintf('%.12F', self::PICKUP_LAT),
                'longitude' => sprintf('%.12F', self::PICKUP_LNG),
            ]),
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
        $this->orderIds[] = $id;

        return Order::withTrashed()->findOrFail($id);
    }

    private function giveOrders(int $driverId, int $count, string $status = 'active'): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->orderIds[] = DB::table('orders')->insertGetId([
                'delivery_man_id' => $driverId,
                'status' => $status,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        }
    }

    private function orderRow(int $id): object
    {
        return DB::table('orders')->where('id', $id)->first();
    }

    private function userRow(int $id): object
    {
        return DB::table('users')->where('id', $id)->first();
    }

    private function fixtureSnapshot(): array
    {
        return [
            DB::table('orders')->where('city_id', self::CITY)->orWhereIn('id', $this->orderIds)->orderBy('id')->get()->toArray(),
            DB::table('users')->whereIn('id', $this->driverIds)->orderBy('id')->get()->toArray(),
        ];
    }

    private function assertNotProposed(Order $order): void
    {
        $row = $this->orderRow($order->id);
        $this->assertNull($row->assignment_proposed_at);
    }

    // Competing real connection (child PHP process, own PDO connection)

    /**
     * Starts a child process that opens its own MySQL connection, BEGINs, runs $statements (the
     * first one is expected to take a row lock), prints LOCKED, holds the lock HOLD_MS, then COMMITs.
     * Returns once the child holds the lock.
     *
     * @return array{0: resource, 1: array}
     */
    private function startCompetitor(array $statements, array $after = [], int $delayMs = 0): array
    {
        $config = config('database.connections.' . DB::getDefaultConnection());

        $code = <<<'PHP'
$pdo = new PDO(getenv('V2T_DSN'), getenv('V2T_USER'), getenv('V2T_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->beginTransaction();
foreach (json_decode(getenv('V2T_SQL'), true) as $sql) {
    $statement = $pdo->query($sql);
    $statement->fetchAll();
}
fwrite(STDOUT, "LOCKED\n");
fflush(STDOUT);
usleep((int) getenv('V2T_DELAY_MS') * 1000);
foreach (json_decode(getenv('V2T_SQL_AFTER'), true) as $sql) {
    $statement = $pdo->query($sql);
    $statement->fetchAll();
}
usleep((int) getenv('V2T_HOLD_MS') * 1000);
$pdo->commit();
fwrite(STDOUT, "COMMITTED\n");
PHP;

        $env = array_merge(getenv(), [
            'V2T_DSN' => sprintf('mysql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
            'V2T_USER' => (string) $config['username'],
            'V2T_PASS' => (string) $config['password'],
            'V2T_SQL' => json_encode($statements),
            'V2T_SQL_AFTER' => json_encode($after),
            'V2T_DELAY_MS' => (string) $delayMs,
            'V2T_HOLD_MS' => (string) self::HOLD_MS,
        ]);

        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $this->assertIsResource($process);

        $line = fgets($pipes[1]);
        if (trim((string) $line) !== 'LOCKED') {
            $this->fail('Competitor did not acquire its lock: ' . $line . stream_get_contents($pipes[2]));
        }

        return [$process, $pipes];
    }

    private function finishCompetitor(array $competitor): void
    {
        [$process, $pipes] = $competitor;
        $rest = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $exit = proc_close($process);

        $this->assertSame(0, $exit, 'Competitor failed: ' . $errors);
        $this->assertStringContainsString('COMMITTED', $rest);
    }

    /**
     * Runs proposeAssignment() while the competitor holds its lock; asserts it really waited.
     */
    private function proposeAgainst(array $statements, Order $order, float $radiusKm = 7.0): ?User
    {
        $competitor = $this->startCompetitor($statements);

        $started = microtime(true);
        $result = $this->engine->proposeAssignment($order, $radiusKm);
        $waitedMs = (microtime(true) - $started) * 1000;

        $this->finishCompetitor($competitor);
        $this->assertGreaterThan(self::HOLD_MS * 0.6, $waitedMs, 'proposeAssignment() did not wait for the row lock.');

        return $result;
    }

    // 1. Valid proposal

    public function test_valid_proposal_writes_order_and_driver(): void
    {
        $driver = $this->createDriver(1.0);
        $order = $this->createOrder();
        $before = Carbon::now()->subSecond();

        $result = $this->engine->proposeAssignment($order, 7.0);

        $this->assertSame($driver->id, $result->id);
        $row = $this->orderRow($order->id);
        $this->assertSame($driver->id, (int) $row->delivery_man_id);
        $this->assertSame('courier_assigned', $row->status);
        $this->assertNotNull($row->assignment_proposed_at);
        $this->assertTrue(Carbon::parse($row->assignment_proposed_at)->greaterThanOrEqualTo($before));

        $userRow = $this->userRow($driver->id);
        $this->assertSame($row->assignment_proposed_at, $userRow->last_assigned_at, 'Same instant for both writes.');
        $this->assertSame($row->assignment_proposed_at, $result->last_assigned_at->format('Y-m-d H:i:s'));
    }

    public function test_proposal_touches_only_expected_columns(): void
    {
        $driver = $this->createDriver(1.0);
        $order = $this->createOrder();
        $orderBefore = (array) $this->orderRow($order->id);
        $userBefore = (array) $this->userRow($driver->id);

        $this->engine->proposeAssignment($order, 7.0);

        $orderAfter = (array) $this->orderRow($order->id);
        $userAfter = (array) $this->userRow($driver->id);
        $changedOrder = array_keys(array_diff_assoc(array_map('strval', $orderAfter), array_map('strval', $orderBefore)));
        $changedUser = array_keys(array_diff_assoc(array_map('strval', $userAfter), array_map('strval', $userBefore)));
        sort($changedOrder);
        sort($changedUser);

        $allowedOrder = ['assignment_proposed_at', 'delivery_man_id', 'status', 'updated_at'];
        $this->assertSame([], array_diff($changedOrder, $allowedOrder), 'Unexpected order columns changed.');
        $this->assertContains('delivery_man_id', $changedOrder);
        $this->assertSame([], array_diff($changedUser, ['last_assigned_at', 'updated_at']), 'Unexpected user columns changed.');

        // search_*, legacy auto_assign / assign_datetime / cancelled ids untouched.
        foreach (['search_status', 'search_started_at', 'search_radius_current', 'search_retry_count',
            'auto_assign', 'assign_datetime', 'cancelled_delivery_man_ids'] as $column) {
            $this->assertSame($orderBefore[$column], $orderAfter[$column], $column);
        }
    }

    public function test_caller_order_instance_is_not_mutated(): void
    {
        $this->createDriver(1.0);
        $order = $this->createOrder();

        $this->engine->proposeAssignment($order, 7.0);

        $this->assertSame('create', $order->status);
        $this->assertNull($order->delivery_man_id);
    }

    public function test_proposal_follows_3g_selection(): void
    {
        $this->createDriver(1.0, ['last_assigned_at' => Carbon::now()->subMinute()]);
        $older = $this->createDriver(1.4, ['last_assigned_at' => Carbon::now()->subDay()]);
        $this->createDriver(1.7, ['last_assigned_at' => null]);
        $order = $this->createOrder();

        $this->assertSame($older->id, $this->engine->selectCandidate($order, 7.0)->id);
        $this->assertSame($older->id, $this->engine->proposeAssignment($order, 7.0)->id);
    }

    public function test_explicit_exclusions_are_respected(): void
    {
        $nearest = $this->createDriver(0.5);
        $other = $this->createDriver(2.0);
        $order = $this->createOrder();

        $this->assertSame($other->id, $this->engine->proposeAssignment($order, 7.0, [(string) $nearest->id])->id);
        $this->assertNull($this->userRow($nearest->id)->last_assigned_at);
    }

    public function test_fairness_rotates_after_proposal(): void
    {
        $a = $this->createDriver(1.0);
        $b = $this->createDriver(1.2);

        $first = $this->engine->proposeAssignment($this->createOrder(), 7.0);
        $this->assertSame($a->id, $first->id);

        // A now has 1 active order (load rule) and a recent last_assigned_at: B is next.
        $this->assertSame($b->id, $this->engine->proposeAssignment($this->createOrder(), 7.0)->id);
    }

    // 2. No candidate

    public function test_no_candidate_writes_nothing(): void
    {
        $this->createDriver(1.0, ['is_available' => 0]);
        $this->createDriver(9.0);
        $order = $this->createOrder();
        $before = $this->fixtureSnapshot();

        $this->assertNull($this->engine->proposeAssignment($order, 7.0));
        $this->assertEquals($before, $this->fixtureSnapshot());
    }

    public function test_invalid_pickup_writes_nothing(): void
    {
        $this->createDriver(1.0);
        $order = $this->createOrder(['pickup_point' => json_encode(['latitude' => null, 'longitude' => null])]);
        $before = $this->fixtureSnapshot();

        $this->assertNull($this->engine->proposeAssignment($order, 7.0));
        $this->assertEquals($before, $this->fixtureSnapshot());
    }

    // 3-4. Order state / idempotence

    public static function non_proposable_statuses(): array
    {
        return array_map(fn ($s) => [$s], array_combine(
            $list = ['draft', 'pending', 'courier_assigned', 'active', 'courier_picked_up', 'courier_departed',
                'courier_arrived', 'completed', 'cancelled', 'delayed', 'reschedule', 'failed'],
            $list
        ));
    }

    /** @dataProvider non_proposable_statuses */
    public function test_non_proposable_status_is_left_intact(string $status): void
    {
        $this->createDriver(1.0);
        $order = $this->createOrder(['status' => $status]);
        $before = $this->fixtureSnapshot();

        $this->assertNull($this->engine->proposeAssignment($order, 7.0));
        $this->assertEquals($before, $this->fixtureSnapshot());
    }

    public function test_create_order_with_driver_already_set_is_left_intact(): void
    {
        $existing = $this->createDriver(3.0);
        $this->createDriver(1.0);
        $order = $this->createOrder(['delivery_man_id' => $existing->id]);
        $before = $this->fixtureSnapshot();

        $this->assertNull($this->engine->proposeAssignment($order, 7.0));
        $this->assertEquals($before, $this->fixtureSnapshot());
    }

    public function test_second_call_is_idempotent(): void
    {
        $a = $this->createDriver(1.0);
        $this->createDriver(1.2);
        $order = $this->createOrder();

        $this->assertSame($a->id, $this->engine->proposeAssignment($order, 7.0)->id);
        $before = $this->fixtureSnapshot();

        // Same stale instance (still 'create' in memory): the locked reload decides.
        $this->assertNull($this->engine->proposeAssignment($order, 7.0));
        $this->assertEquals($before, $this->fixtureSnapshot());
    }

    public function test_soft_deleted_order_is_left_intact(): void
    {
        $this->createDriver(1.0);
        $order = $this->createOrder(['deleted_at' => Carbon::now()]);
        $before = $this->fixtureSnapshot();

        $this->assertNull($this->engine->proposeAssignment($order, 7.0));
        $this->assertEquals($before, $this->fixtureSnapshot());
    }

    // 5. Capacity

    public function test_driver_at_4_of_max_receives_and_reaches_max(): void
    {
        $driver = $this->createDriver(1.0);
        $this->giveOrders($driver->id, 4);

        $this->assertSame($driver->id, $this->engine->proposeAssignment($this->createOrder(), 7.0)->id);
        $this->assertSame(5, $this->engine->activeOrderCount($driver->id));
        $this->assertFalse($this->engine->hasCapacity($driver->id));

        $next = $this->createOrder();
        $this->assertNull($this->engine->proposeAssignment($next, 7.0));
        $this->assertNotProposed($next);
        $this->assertSame(5, $this->engine->activeOrderCount($driver->id));
    }

    public function test_driver_at_max_never_receives(): void
    {
        $full = $this->createDriver(0.5);
        $this->giveOrders($full->id, 5, 'courier_assigned');
        $other = $this->createDriver(3.0);
        $fullBefore = $this->userRow($full->id);

        $this->assertSame($other->id, $this->engine->proposeAssignment($this->createOrder(), 7.0)->id);
        $this->assertEquals($fullBefore, $this->userRow($full->id));
    }

    // 6. Re-validation after selection (real second connection)

    public static function post_selection_changes(): array
    {
        return [
            'availability turned off' => ["UPDATE users SET is_available = 0 WHERE id = %d"],
            'account deactivated' => ["UPDATE users SET status = 0 WHERE id = %d"],
            'documents unverified' => ["UPDATE users SET document_verified_at = NULL WHERE id = %d"],
            'gps became stale' => ["UPDATE users SET last_location_update_at = '2020-01-01 00:00:00' WHERE id = %d"],
            'gps cleared' => ["UPDATE users SET latitude = NULL WHERE id = %d"],
            'moved out of radius' => ["UPDATE users SET latitude = '49.9' WHERE id = %d"],
            'moved to another city' => ["UPDATE users SET city_id = 990199 WHERE id = %d"],
        ];
    }

    /** @dataProvider post_selection_changes */
    public function test_driver_changed_after_selection_is_skipped_for_next(string $sql): void
    {
        $best = $this->createDriver(0.5);
        $next = $this->createDriver(3.0);
        $order = $this->createOrder();
        $this->assertSame($best->id, $this->engine->selectCandidate($order, 7.0)->id);

        $result = $this->proposeAgainst([
            sprintf('SELECT id FROM users WHERE id = %d FOR UPDATE', $best->id),
            sprintf($sql, $best->id),
        ], $order);

        $this->assertSame($next->id, $result->id);
        $this->assertSame($next->id, (int) $this->orderRow($order->id)->delivery_man_id);
        $this->assertNull($this->userRow($best->id)->last_assigned_at);
    }

    public function test_driver_changed_after_selection_and_no_other_candidate(): void
    {
        $only = $this->createDriver(0.5);
        $order = $this->createOrder();

        $result = $this->proposeAgainst([
            sprintf('SELECT id FROM users WHERE id = %d FOR UPDATE', $only->id),
            sprintf('UPDATE users SET is_available = 0 WHERE id = %d', $only->id),
        ], $order);

        $this->assertNull($result);
        $this->assertNotProposed($order);
        $this->assertSame('create', $this->orderRow($order->id)->status);
        $this->assertNull($this->userRow($only->id)->last_assigned_at);
    }

    // 8. Concurrency (real second connection)

    public function test_concurrent_same_order_gets_a_single_proposal(): void
    {
        $competitorDriver = $this->createDriver(2.0);
        $this->createDriver(0.5);
        $order = $this->createOrder();

        // The competitor locks the order and proposes it to its own Driver.
        $result = $this->proposeAgainst([
            sprintf('SELECT id FROM orders WHERE id = %d FOR UPDATE', $order->id),
            sprintf("UPDATE orders SET delivery_man_id = %d, status = 'courier_assigned', assignment_proposed_at = NOW() WHERE id = %d",
                $competitorDriver->id, $order->id),
        ], $order);

        $this->assertNull($result, 'The order was already proposed by the competing transaction.');
        $row = $this->orderRow($order->id);
        $this->assertSame($competitorDriver->id, (int) $row->delivery_man_id);
        $this->assertSame('courier_assigned', $row->status);
        foreach ($this->driverIds as $id) {
            $this->assertNull($this->userRow($id)->last_assigned_at, 'No last_assigned_at written by the loser.');
        }
    }

    public function test_concurrent_capacity_race_never_exceeds_max(): void
    {
        $driver = $this->createDriver(0.5);
        $this->giveOrders($driver->id, 4);
        // Same load (4) so that proximity makes $driver the 3G choice before the race.
        $fallback = $this->createDriver(4.0);
        $this->giveOrders($fallback->id, 4);
        $order = $this->createOrder();
        $this->assertSame($driver->id, $this->engine->selectCandidate($order, 7.0)->id);

        // The competitor holds the Driver row (as a concurrent V2 proposal would) and commits a 5th.
        $result = $this->proposeAgainst([
            sprintf('SELECT id FROM users WHERE id = %d FOR UPDATE', $driver->id),
            sprintf("INSERT INTO orders (delivery_man_id, status, city_id, created_at, updated_at) VALUES (%d, 'courier_assigned', %d, NOW(), NOW())",
                $driver->id, self::CITY),
        ], $order);

        $this->assertSame(5, $this->engine->activeOrderCount($driver->id), 'Never 6.');
        $this->assertSame($fallback->id, $result->id);
        $this->assertNull($this->userRow($driver->id)->last_assigned_at);
    }

    public function test_concurrent_capacity_race_without_fallback_returns_null(): void
    {
        $driver = $this->createDriver(0.5);
        $this->giveOrders($driver->id, 4);
        $order = $this->createOrder();

        $result = $this->proposeAgainst([
            sprintf('SELECT id FROM users WHERE id = %d FOR UPDATE', $driver->id),
            sprintf("INSERT INTO orders (delivery_man_id, status, city_id, created_at, updated_at) VALUES (%d, 'courier_assigned', %d, NOW(), NOW())",
                $driver->id, self::CITY),
        ], $order);

        $this->assertNull($result);
        $this->assertSame(5, $this->engine->activeOrderCount($driver->id));
        $this->assertNotProposed($order);
    }

    public function test_capacity_freed_concurrently_is_seen_after_lock(): void
    {
        $driver = $this->createDriver(0.5);
        $this->giveOrders($driver->id, 4);
        $order = $this->createOrder();

        // While the competitor holds the Driver row it completes one order (4 -> 3): still proposable.
        $activeId = DB::table('orders')->where('delivery_man_id', $driver->id)->value('id');
        $result = $this->proposeAgainst([
            sprintf('SELECT id FROM users WHERE id = %d FOR UPDATE', $driver->id),
            sprintf("UPDATE orders SET status = 'completed' WHERE id = %d", $activeId),
        ], $order);

        $this->assertSame($driver->id, $result->id);
        $this->assertSame(4, $this->engine->activeOrderCount($driver->id));
    }

    // 7. Rollback

    /**
     * Installs a real MySQL trigger: any UPDATE of $driverId's users row raises $signal.
     * With $onceVariable, it fails only while that session variable is NULL (user variables
     * are not transactional, so the retry after rollback passes).
     */
    private function installUsersFailTrigger(int $driverId, string $signal, ?string $onceVariable = null): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS ' . self::FAIL_TRIGGER);

        $body = $onceVariable === null
            ? "IF NEW.id = {$driverId} THEN {$signal}; END IF;"
            : "IF NEW.id = {$driverId} AND @{$onceVariable} IS NULL THEN SET @{$onceVariable} = 1; {$signal}; END IF;";

        DB::unprepared('CREATE TRIGGER ' . self::FAIL_TRIGGER . " BEFORE UPDATE ON users FOR EACH ROW BEGIN {$body} END");
    }

    /**
     * Number of proposal transactions started (one SET TRANSACTION per attempt) in $callback.
     */
    private function countAttempts(callable $callback, &$result = null, ?\Throwable &$error = null): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $result = $callback();
        } catch (\Throwable $e) {
            $error = $e;
        } finally {
            $log = DB::getQueryLog();
            DB::disableQueryLog();
        }

        return count(array_filter($log, fn ($q) => str_starts_with($q['query'], 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED')));
    }

    public function test_real_db_error_on_second_write_rolls_back_everything(): void
    {
        $driver = $this->createDriver(1.0);
        $order = $this->createOrder();
        $before = $this->fixtureSnapshot();

        // The order row is written first; the Driver UPDATE (2nd write) fails inside the transaction.
        $this->installUsersFailTrigger($driver->id, "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'v2 test forced failure'");

        $attempts = $this->countAttempts(fn () => $this->engine->proposeAssignment($order, 7.0), $result, $error);

        $this->assertInstanceOf(QueryException::class, $error);
        $this->assertStringContainsString('v2 test forced failure', $error->getMessage());
        $this->assertSame(1, $attempts, 'A non-deadlock error is not retried.');
        $this->assertSame(0, DB::transactionLevel());
        $this->assertEquals($before, $this->fixtureSnapshot(), 'No half proposal: order write rolled back.');
        $this->assertNotProposed($order);
        $this->assertNull($this->orderRow($order->id)->delivery_man_id);
        $this->assertSame('create', $this->orderRow($order->id)->status);
        $this->assertNull($this->userRow($driver->id)->last_assigned_at);
    }

    public function test_deadlock_error_is_retried_from_scratch(): void
    {
        $driver = $this->createDriver(1.0);
        $order = $this->createOrder();
        DB::statement('SET @v2t_failed_once = NULL');

        $this->installUsersFailTrigger(
            $driver->id,
            "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Deadlock found when trying to get lock'",
            'v2t_failed_once'
        );

        $attempts = $this->countAttempts(fn () => $this->engine->proposeAssignment($order, 7.0), $result, $error);

        $this->assertNull($error);
        $this->assertSame(2, $attempts, 'First attempt rolled back by the deadlock, second one committed.');
        $this->assertSame($driver->id, $result->id);
        $this->assertSame($driver->id, (int) $this->orderRow($order->id)->delivery_man_id);
        $this->assertSame('courier_assigned', $this->orderRow($order->id)->status);
        $this->assertSame($this->orderRow($order->id)->assignment_proposed_at, $this->userRow($driver->id)->last_assigned_at);
    }

    public function test_persistent_deadlock_gives_up_after_three_attempts_without_writes(): void
    {
        $driver = $this->createDriver(1.0);
        $order = $this->createOrder();
        $before = $this->fixtureSnapshot();

        $this->installUsersFailTrigger(
            $driver->id,
            "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Deadlock found when trying to get lock'"
        );

        $attempts = $this->countAttempts(fn () => $this->engine->proposeAssignment($order, 7.0), $result, $error);

        $this->assertInstanceOf(QueryException::class, $error);
        $this->assertSame(3, $attempts);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertEquals($before, $this->fixtureSnapshot());
        $this->assertNull($this->userRow($driver->id)->last_assigned_at);
    }

    public function test_real_deadlock_victim_is_retried_and_succeeds(): void
    {
        $best = $this->createDriver(0.5);
        $order = $this->createOrder();
        // Rows the competitor modifies so that InnoDB picks the (lighter) proposal as deadlock victim.
        $ballast = [];
        for ($i = 0; $i < 20; $i++) {
            $ballast[] = $this->createDriver(1.0, ['city_id' => 990199])->id;
        }

        // Competitor: lock $best, modify ballast, wait until the proposal holds the order lock and
        // waits on $best, then request the order lock -> real deadlock (order <-> Driver).
        $competitor = $this->startCompetitor(
            [
                sprintf('SELECT id FROM users WHERE id = %d FOR UPDATE', $best->id),
                sprintf("UPDATE users SET name = 'ballast' WHERE id IN (%s)", implode(',', $ballast)),
            ],
            [sprintf('SELECT id FROM orders WHERE id = %d FOR UPDATE', $order->id)],
            700
        );

        $attempts = $this->countAttempts(fn () => $this->engine->proposeAssignment($order, 7.0), $result, $error);
        $this->finishCompetitor($competitor);

        $this->assertNull($error);
        $this->assertSame(2, $attempts, 'The proposal must have been the deadlock victim, then retried.');
        $this->assertSame($best->id, $result->id);
        $this->assertSame($best->id, (int) $this->orderRow($order->id)->delivery_man_id);
        $this->assertNotNull($this->userRow($best->id)->last_assigned_at);
    }

    // Guards

    public function test_refuses_to_run_inside_an_open_transaction(): void
    {
        $this->createDriver(1.0);
        $order = $this->createOrder();

        DB::beginTransaction();
        try {
            $this->engine->proposeAssignment($order, 7.0);
            $this->fail('Expected LogicException.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('own its transaction', $e->getMessage());
        } finally {
            DB::rollBack();
        }

        $this->assertNotProposed($order);
    }

    public static function invalid_radii(): array
    {
        return ['zero' => [0.0], 'negative' => [-1.0], 'NAN' => [NAN], 'INF' => [INF]];
    }

    /** @dataProvider invalid_radii */
    public function test_invalid_radius_throws(float $radius): void
    {
        $this->createDriver(1.0);
        $order = $this->createOrder();

        try {
            $this->engine->proposeAssignment($order, $radius);
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotProposed($order);
        }
    }

    public function test_unsaved_order_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->engine->proposeAssignment(new Order(), 7.0);
    }

    public function test_invalid_config_fails_closed_without_writes(): void
    {
        $this->createDriver(1.0);
        $order = $this->createOrder();
        DB::table('app_settings')->update(['max_active_orders' => 0]);
        $before = $this->fixtureSnapshot();

        try {
            $this->engine->proposeAssignment($order, 7.0);
            $this->fail('Expected AutoAssignV2ConfigurationException.');
        } catch (AutoAssignV2ConfigurationException $e) {
            $this->assertSame(0, DB::transactionLevel());
        }
        $this->assertEquals($before, $this->fixtureSnapshot());
    }

    public function test_no_side_effects_in_service_source(): void
    {
        $source = file_get_contents(app_path('Services/AutoAssignEngineV2.php'));

        foreach (['saveOrderHistory', 'notify(', 'Notification', 'OneSignal', 'dispatch(', 'Job', 'fill(', 'search_status', 'search_started_at', 'search_retry_count', 'search_radius_current'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source, $forbidden);
        }
    }

    public function test_no_order_history_or_notification_rows_created(): void
    {
        $this->createDriver(1.0);
        $order = $this->createOrder();
        $histories = DB::table('order_histories')->count();
        $notifications = DB::table('notifications')->count();

        $this->engine->proposeAssignment($order, 7.0);

        $this->assertSame($histories, DB::table('order_histories')->count());
        $this->assertSame($notifications, DB::table('notifications')->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    // 10. Runtime callers

    public function test_proposal_has_no_runtime_caller(): void
    {
        $service = realpath(app_path('Services/AutoAssignEngineV2.php'));
        // V2 engine family (Phase 3K orchestrator: itself without runtime caller, see its own test).
        $orchestrator = realpath(app_path('Services/AutoAssignV2SearchOrchestrator.php'));
        $runtime = realpath(app_path('Services/AutoAssignV2Runtime.php')); // Phase 3L runtime (entry points pinned by its own test)
        $acceptanceHook = realpath(app_path('Services/AutoAssignV2AcceptanceHook.php')); // Phase 3M acceptance hook
        $driverProposal = realpath(app_path('Services/AutoAssignV2DriverProposal.php')); // Phase 3N-D read-only Driver proposal view
        $callers = [];

        foreach ([app_path(), base_path('routes'), resource_path()] as $root) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php' || in_array($file->getRealPath(), [$service, $orchestrator, $runtime, $acceptanceHook, $driverProposal], true)) {
                    continue;
                }
                if (preg_match('/AutoAssignEngineV2|proposeAssignment|selectCandidate|eligibleCandidates/', file_get_contents($file->getPathname()))) {
                    $callers[] = $file->getPathname();
                }
            }
        }

        $this->assertSame([], $callers);
    }
}
