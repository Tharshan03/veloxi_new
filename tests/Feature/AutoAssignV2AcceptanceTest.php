<?php

namespace Tests\Feature;

use App\Exceptions\AutoAssignV2ConfigurationException;
use App\Models\AppSetting;
use App\Models\Order;
use App\Models\User;
use App\Services\AutoAssignEngineV2;
use App\Services\AutoAssignV2AcceptanceResult as Result;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Auto-Assign V2 — Phase 3I: atomic acceptance of a V2 proposal (courier_assigned -> active).
 *
 * Runs ONLY against the local test database (veloxi_local_test).
 *
 * NOT wrapped in DatabaseTransactions: acceptProposal() must own its transaction, and the
 * concurrency tests need data committed and visible to a second, real MySQL connection (child PHP
 * process with its own PDO connection). Fixtures live in a dedicated city and are deleted in
 * tearDown(); app_settings values are restored.
 */
class AutoAssignV2AcceptanceTest extends TestCase
{
    private const CITY = 990201;

    private const PICKUP_LAT = 48.9;

    private const PICKUP_LNG = 2.4;

    private const T0 = '2026-10-01 12:00:00';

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

        $this->engine = new AutoAssignEngineV2();
        $this->settingsBackup = (array) DB::table('app_settings')
            ->select('id', 'max_active_orders', 'gps_max_age_minutes', 'close_driver_tolerance_meters', 'assignment_response_timeout_seconds')
            ->first();
        DB::table('app_settings')->update([
            'max_active_orders' => 5,
            'gps_max_age_minutes' => 5,
            'close_driver_tolerance_meters' => 500,
            'assignment_response_timeout_seconds' => 60,
        ]);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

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

    private function freezeAt(string $time, int $microseconds = 0): void
    {
        Carbon::setTestNow(Carbon::parse($time)->addMicroseconds($microseconds));
    }

    private function createDriver(array $overrides = []): User
    {
        $suffix = uniqid('accv2_', true);
        $now = Carbon::now();

        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Acceptance V2 test driver',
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
            'latitude' => sprintf('%.12F', self::PICKUP_LAT + 0.005),
            'longitude' => sprintf('%.12F', self::PICKUP_LNG),
            'last_location_update_at' => $now,
            'last_assigned_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
        $this->driverIds[] = $id;

        return User::withTrashed()->findOrFail($id);
    }

    /**
     * A V2 proposal as written by Phase 3H (courier_assigned + Driver + assignment_proposed_at).
     */
    private function createProposal(User $driver, $proposedAt = self::T0, array $overrides = []): Order
    {
        $id = DB::table('orders')->insertGetId(array_merge([
            'status' => 'courier_assigned',
            'city_id' => self::CITY,
            'delivery_man_id' => $driver->id,
            'assignment_proposed_at' => $proposedAt,
            'pickup_point' => json_encode([
                'latitude' => sprintf('%.12F', self::PICKUP_LAT),
                'longitude' => sprintf('%.12F', self::PICKUP_LNG),
            ]),
            'created_at' => $proposedAt,
            'updated_at' => $proposedAt,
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

    private function snapshot(): array
    {
        return [
            DB::table('orders')->where('city_id', self::CITY)->orWhereIn('id', $this->orderIds)->orderBy('id')->get()->toArray(),
            DB::table('users')->whereIn('id', $this->driverIds)->orderBy('id')->get()->toArray(),
        ];
    }

    private function assertRejectedWithoutWrite(Result $expected, Order $order, User $driver): void
    {
        $before = $this->snapshot();

        $this->assertSame($expected, $this->engine->acceptProposal($order, $driver));
        $this->assertEquals($before, $this->snapshot());
    }

    // Competing real connection (child PHP process, own PDO connection)

    /**
     * @return array{0: resource, 1: array}
     */
    private function startCompetitor(array $statements, int $holdMs): array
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
usleep((int) getenv('V2T_HOLD_MS') * 1000);
$pdo->commit();
fwrite(STDOUT, "COMMITTED\n");
PHP;

        $env = array_merge(getenv(), [
            'V2T_DSN' => sprintf('mysql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
            'V2T_USER' => (string) $config['username'],
            'V2T_PASS' => (string) $config['password'],
            'V2T_SQL' => json_encode($statements),
            'V2T_HOLD_MS' => (string) $holdMs,
        ]);

        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $this->assertIsResource($process);

        $line = fgets($pipes[1]);
        if (trim((string) $line) !== 'LOCKED') {
            $this->fail('Competitor did not acquire its lock: ' . $line . stream_get_contents($pipes[2]));
        }

        return [$process, $pipes];
    }

    private function acceptAgainst(array $statements, Order $order, User $driver, int $holdMs = 1500): Result
    {
        [$process, $pipes] = $this->startCompetitor($statements, $holdMs);

        $started = microtime(true);
        $result = $this->engine->acceptProposal($order, $driver);
        $waitedMs = (microtime(true) - $started) * 1000;

        $rest = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), 'Competitor failed: ' . $errors);
        $this->assertStringContainsString('COMMITTED', $rest);
        $this->assertGreaterThan($holdMs * 0.6, $waitedMs, 'acceptProposal() did not wait for the order lock.');

        return $result;
    }

    // 1. Accepted in time

    public function test_proposed_driver_accepts_in_time(): void
    {
        $this->freezeAt(self::T0, 30_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);

        $this->assertSame(Result::Accepted, $this->engine->acceptProposal($order, $driver));

        $row = $this->orderRow($order->id);
        $this->assertSame('active', $row->status);
        $this->assertSame($driver->id, (int) $row->delivery_man_id);
    }

    public function test_end_to_end_proposal_then_acceptance(): void
    {
        $driver = $this->createDriver();
        $orderId = DB::table('orders')->insertGetId([
            'status' => 'create',
            'city_id' => self::CITY,
            'pickup_point' => json_encode(['latitude' => (string) self::PICKUP_LAT, 'longitude' => (string) self::PICKUP_LNG]),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
        $this->orderIds[] = $orderId;
        $order = Order::findOrFail($orderId);

        $this->assertSame($driver->id, $this->engine->proposeAssignment($order, 7.0)->id);
        $this->assertSame(Result::Accepted, $this->engine->acceptProposal($order, $driver));
        $this->assertSame('active', $this->orderRow($orderId)->status);
    }

    public function test_caller_order_instance_is_not_mutated(): void
    {
        $this->freezeAt(self::T0, 1_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);

        $this->engine->acceptProposal($order, $driver);

        $this->assertSame('courier_assigned', $order->status);
    }

    // 2-4. Identity / account

    public function test_wrong_driver_is_rejected(): void
    {
        $this->freezeAt(self::T0, 1_000_000);
        $proposed = $this->createDriver();
        $other = $this->createDriver();
        $order = $this->createProposal($proposed);

        $this->assertRejectedWithoutWrite(Result::WrongDriver, $order, $other);
        $this->assertSame($proposed->id, (int) $this->orderRow($order->id)->delivery_man_id);
    }

    public static function invalid_accounts(): array
    {
        return [
            'inactive account' => [['status' => 0]],
            'not a driver anymore (client)' => [['user_type' => 'client']],
            'not a driver anymore (admin)' => [['user_type' => 'admin']],
            'soft deleted' => [['deleted_at' => '2026-10-01 11:00:00']],
        ];
    }

    /** @dataProvider invalid_accounts */
    public function test_invalid_driver_account_is_rejected(array $change): void
    {
        $this->freezeAt(self::T0, 1_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        DB::table('users')->where('id', $driver->id)->update($change);

        $this->assertRejectedWithoutWrite(Result::DriverAccountInvalid, $order, $driver);
    }

    public function test_non_driver_user_not_assigned_is_wrong_driver(): void
    {
        $this->freezeAt(self::T0, 1_000_000);
        $driver = $this->createDriver();
        $client = $this->createDriver(['user_type' => 'client']);
        $order = $this->createProposal($driver);

        $this->assertRejectedWithoutWrite(Result::WrongDriver, $order, $client);
    }

    // 5-7, 19. Order state

    public static function non_pending_statuses(): array
    {
        $statuses = ['create', 'draft', 'pending', 'active', 'courier_picked_up', 'courier_departed',
            'courier_arrived', 'completed', 'cancelled', 'delayed', 'reschedule', 'failed'];

        return array_combine($statuses, array_map(fn ($s) => [$s], $statuses));
    }

    /** @dataProvider non_pending_statuses */
    public function test_order_not_courier_assigned_is_not_accepted(string $status): void
    {
        $this->freezeAt(self::T0, 1_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver, self::T0, ['status' => $status]);

        $this->assertRejectedWithoutWrite(Result::NotPending, $order, $driver);
    }

    public function test_courier_assigned_without_driver_is_not_accepted(): void
    {
        $this->freezeAt(self::T0, 1_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver, self::T0, ['delivery_man_id' => null]);

        $this->assertRejectedWithoutWrite(Result::NotPending, $order, $driver);
    }

    public function test_soft_deleted_order_is_not_accepted(): void
    {
        $this->freezeAt(self::T0, 1_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver, self::T0, ['deleted_at' => self::T0]);

        $this->assertRejectedWithoutWrite(Result::NotPending, $order, $driver);
    }

    public function test_legacy_proposal_without_assignment_proposed_at_is_never_accepted(): void
    {
        $this->freezeAt(self::T0, 1_000_000);
        $driver = $this->createDriver();
        // Fresh created_at / updated_at: must NOT be used as a fallback.
        $order = $this->createProposal($driver, null, ['created_at' => self::T0, 'updated_at' => self::T0]);

        $this->assertRejectedWithoutWrite(Result::NotV2Proposal, $order, $driver);
        $this->assertNull($this->orderRow($order->id)->assignment_proposed_at, 'Never invented.');
    }

    public function test_legacy_proposal_check_comes_after_identity(): void
    {
        $this->freezeAt(self::T0, 1_000_000);
        $driver = $this->createDriver();
        $other = $this->createDriver();
        $order = $this->createProposal($driver, null);

        $this->assertRejectedWithoutWrite(Result::WrongDriver, $order, $other);
    }

    // 8-10. Boundary on the STORED instant S: valid while now <= S + 60 s (product timeout)
    // + 1 s (DATETIME(0) storage margin). Frozen clock with microseconds: Carbon/PHP DateTime
    // compare at microsecond precision, so these cases are exact (no rounding API involved).

    public static function boundaries(): array
    {
        return [
            '0 s' => [0, Result::Accepted],
            'S + 59.999 s' => [59_999_000, Result::Accepted],
            'S + 60.000 s' => [60_000_000, Result::Accepted],
            'S + 60.001 s' => [60_001_000, Result::Accepted],
            'S + 60.999 s' => [60_999_000, Result::Accepted],
            'S + 61.000 s (exact deadline)' => [61_000_000, Result::Accepted],
            'S + 61.000001 s' => [61_000_001, Result::Expired],
            'S + 61.001 s' => [61_001_000, Result::Expired],
            'S + 62 s' => [62_000_000, Result::Expired],
            '1 h' => [3_600_000_000, Result::Expired],
        ];
    }

    /** @dataProvider boundaries */
    public function test_timeout_boundary(int $elapsedMicroseconds, Result $expected): void
    {
        $driver = $this->createDriver();
        $order = $this->createProposal($driver, self::T0);
        $this->freezeAt(self::T0, $elapsedMicroseconds);
        $before = $this->snapshot();

        $this->assertSame($expected, $this->engine->acceptProposal($order, $driver));

        if ($expected === Result::Expired) {
            $this->assertEquals($before, $this->snapshot(), 'Expired: nothing written (no release either).');
            $this->assertSame('courier_assigned', $this->orderRow($order->id)->status);
            $this->assertSame($driver->id, (int) $this->orderRow($order->id)->delivery_man_id);
        } else {
            $this->assertSame('active', $this->orderRow($order->id)->status);
        }
    }

    public function test_timeout_is_read_from_settings(): void
    {
        $driver = $this->createDriver();
        $order = $this->createProposal($driver, self::T0);
        $this->freezeAt(self::T0, 90_000_000);
        $this->assertSame(Result::Expired, $this->engine->acceptProposal($order, $driver));

        DB::table('app_settings')->update(['assignment_response_timeout_seconds' => 120]);
        $this->assertSame(Result::Accepted, $this->engine->acceptProposal($order, $driver));
    }

    public function test_is_proposal_expired_helper(): void
    {
        $driver = $this->createDriver();
        $order = $this->createProposal($driver, self::T0);
        $t0 = Carbon::parse(self::T0);

        $this->assertFalse($this->engine->isProposalExpired($order, $t0->copy()->addMicroseconds(59_999_000)));
        $this->assertFalse($this->engine->isProposalExpired($order, $t0->copy()->addSeconds(60)));
        $this->assertFalse($this->engine->isProposalExpired($order, $t0->copy()->addMicroseconds(60_001_000)));
        $this->assertFalse($this->engine->isProposalExpired($order, $t0->copy()->addMicroseconds(60_999_000)));
        $this->assertFalse($this->engine->isProposalExpired($order, $t0->copy()->addSeconds(61)));
        $this->assertTrue($this->engine->isProposalExpired($order, $t0->copy()->addMicroseconds(61_001_000)));
    }

    /**
     * Product guarantee: the real proposal instant T lies in [S, S + 1 s) because Laravel truncates
     * microseconds when storing DATETIME(0). For every such T (including the worst case
     * T = S + 0.999999 s), the proposal is still valid at T + 60 s: the Driver always gets at
     * least the 60 product seconds. It expires at most ~1 s later (T = S -> valid until S + 61 s).
     * Pure time logic on the stored S; T itself is never stored.
     */
    public function test_driver_always_gets_at_least_the_product_timeout_in_real_time(): void
    {
        $order = $this->createProposal($this->createDriver(), self::T0);
        $s = Carbon::parse(self::T0);
        $timeout = $this->engine->assignmentResponseTimeoutSeconds();
        $this->assertSame(60, $timeout, 'Product timeout unchanged (the margin is not part of it).');
        $this->assertSame(1, AutoAssignEngineV2::PROPOSED_AT_STORAGE_MARGIN_SECONDS);

        foreach ([0, 1, 250_000, 500_000, 900_000, 999_999] as $fractionMicroseconds) {
            $t = $s->copy()->addMicroseconds($fractionMicroseconds);   // real proposal instant
            $this->assertSame($s->format('Y-m-d H:i:s'), $t->format('Y-m-d H:i:s'), 'T truncates to S.');

            $atTimeout = $t->copy()->addSeconds($timeout);
            $this->assertFalse(
                $this->engine->isProposalExpired($order, $atTimeout),
                "Still valid {$timeout} s after T = S + {$fractionMicroseconds} µs."
            );
        }

        // Worst case T = S + 0.999999 s: expires 1 µs after S + 61 s, i.e. T + 60.000002 s (> 60 s).
        $worstT = $s->copy()->addMicroseconds(999_999);
        $this->assertTrue($this->engine->isProposalExpired($order, $worstT->copy()->addMicroseconds(60_000_002)));
        // Best case T = S: still valid at T + 61 s (window < 61 s strictly after that).
        $this->assertFalse($this->engine->isProposalExpired($order, $s->copy()->addSeconds(61)));
    }

    public function test_is_proposal_expired_refuses_legacy_proposal(): void
    {
        $order = $this->createProposal($this->createDriver(), null);

        $this->expectException(InvalidArgumentException::class);
        $this->engine->isProposalExpired($order, Carbon::parse(self::T0));
    }

    // 11-12. Configuration

    public static function invalid_timeouts(): array
    {
        return ['NULL' => [null], 'zero' => [0], 'negative' => [-1], 'empty' => [''], 'text' => ['abc'], 'decimal' => ['2.5'], 'boolean' => [true]];
    }

    /** @dataProvider invalid_timeouts */
    public function test_invalid_timeout_config_throws($value): void
    {
        $this->expectException(AutoAssignV2ConfigurationException::class);
        AutoAssignEngineV2::resolveAssignmentResponseTimeoutSeconds((new AppSetting())->setRawAttributes([
            'assignment_response_timeout_seconds' => $value,
        ]));
    }

    public function test_missing_timeout_config_throws(): void
    {
        try {
            AutoAssignEngineV2::resolveAssignmentResponseTimeoutSeconds(null);
            $this->fail('Expected exception for missing row.');
        } catch (AutoAssignV2ConfigurationException $e) {
        }

        $this->expectException(AutoAssignV2ConfigurationException::class);
        AutoAssignEngineV2::resolveAssignmentResponseTimeoutSeconds((new AppSetting())->setRawAttributes(['id' => 1]));
    }

    public function test_invalid_timeout_in_db_fails_closed_without_write(): void
    {
        $this->freezeAt(self::T0, 1_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        DB::table('app_settings')->update(['assignment_response_timeout_seconds' => 0]);
        $before = $this->snapshot();

        try {
            $this->engine->acceptProposal($order, $driver);
            $this->fail('Expected AutoAssignV2ConfigurationException.');
        } catch (AutoAssignV2ConfigurationException $e) {
            $this->assertSame(0, DB::transactionLevel());
        }
        $this->assertEquals($before, $this->snapshot());
    }

    // 13-15. Not re-checked at acceptance

    public static function post_proposal_changes(): array
    {
        return [
            'availability OFF' => [['is_available' => 0]],
            'gps stale' => [['last_location_update_at' => '2026-10-01 10:00:00']],
            'gps lost' => [['latitude' => null, 'longitude' => null, 'last_location_update_at' => null]],
            'moved far away' => [['latitude' => '45.0']],
            'other city' => [['city_id' => 990299]],
            'documents unverified' => [['document_verified_at' => null]],
        ];
    }

    /** @dataProvider post_proposal_changes */
    public function test_changes_after_proposal_do_not_block_acceptance(array $change): void
    {
        $this->freezeAt(self::T0, 20_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        DB::table('users')->where('id', $driver->id)->update($change);

        $this->assertSame(Result::Accepted, $this->engine->acceptProposal($order, $driver));
        $this->assertSame('active', $this->orderRow($order->id)->status);
    }

    public function test_driver_at_capacity_still_accepts_without_load_change(): void
    {
        $this->freezeAt(self::T0, 10_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        $this->giveOrders($driver->id, 4);
        $this->assertSame(5, $this->engine->activeOrderCount($driver->id));
        $this->assertFalse($this->engine->hasCapacity($driver->id));

        $this->assertSame(Result::Accepted, $this->engine->acceptProposal($order, $driver));
        $this->assertSame(5, $this->engine->activeOrderCount($driver->id), 'courier_assigned -> active: same load.');
    }

    public function test_driver_over_capacity_still_accepts(): void
    {
        $this->freezeAt(self::T0, 10_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        $this->giveOrders($driver->id, 6, 'courier_picked_up');

        $this->assertSame(Result::Accepted, $this->engine->acceptProposal($order, $driver));
        $this->assertSame(7, $this->engine->activeOrderCount($driver->id));
    }

    // 16. Only status changes

    public function test_acceptance_changes_only_status(): void
    {
        $this->freezeAt(self::T0, 10_000_000);
        $driver = $this->createDriver(['last_assigned_at' => self::T0]);
        $order = $this->createProposal($driver);
        $orderBefore = (array) $this->orderRow($order->id);
        $userBefore = $this->userRow($driver->id);

        $this->engine->acceptProposal($order, $driver);

        $orderAfter = (array) $this->orderRow($order->id);
        $changed = array_keys(array_diff_assoc(array_map('strval', $orderAfter), array_map('strval', $orderBefore)));
        $this->assertSame([], array_diff($changed, ['status', 'updated_at']), 'Only status (+ updated_at) may change.');
        $this->assertSame($orderBefore['delivery_man_id'], $orderAfter['delivery_man_id']);
        $this->assertSame($orderBefore['assignment_proposed_at'], $orderAfter['assignment_proposed_at']);
        foreach (['search_status', 'search_started_at', 'search_radius_current', 'search_retry_count', 'auto_assign', 'assign_datetime', 'cancelled_delivery_man_ids'] as $column) {
            $this->assertSame($orderBefore[$column], $orderAfter[$column], $column);
        }
        $this->assertEquals($userBefore, $this->userRow($driver->id), 'Driver row untouched (last_assigned_at included).');
    }

    // 17. Double acceptance

    public function test_second_acceptance_has_no_effect(): void
    {
        $this->freezeAt(self::T0, 10_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);

        $this->assertSame(Result::Accepted, $this->engine->acceptProposal($order, $driver));
        // Same stale instance (still courier_assigned in memory).
        $this->assertRejectedWithoutWrite(Result::NotPending, $order, $driver);
    }

    // 18. Real concurrency (second MySQL connection, real clock)

    public function test_concurrent_double_acceptance_single_transition(): void
    {
        $driver = $this->createDriver();
        $order = $this->createProposal($driver, Carbon::now()->subSeconds(5)->format('Y-m-d H:i:s'));

        // The competitor is the other acceptance: it locks the order and activates it.
        $result = $this->acceptAgainst([
            sprintf('SELECT id FROM orders WHERE id = %d FOR UPDATE', $order->id),
            sprintf("UPDATE orders SET status = 'active' WHERE id = %d", $order->id),
        ], $order, $driver);

        $this->assertSame(Result::NotPending, $result, 'Second acceptance sees the committed transition.');
        $this->assertSame('active', $this->orderRow($order->id)->status);
        $this->assertSame($driver->id, (int) $this->orderRow($order->id)->delivery_man_id);
    }

    public function test_concurrent_other_driver_never_takes_the_order(): void
    {
        $proposed = $this->createDriver();
        $intruder = $this->createDriver();
        $order = $this->createProposal($proposed, Carbon::now()->subSeconds(5)->format('Y-m-d H:i:s'));

        // While the proposed Driver's acceptance holds the lock, another Driver tries to accept.
        $result = $this->acceptAgainst([
            sprintf('SELECT id FROM orders WHERE id = %d FOR UPDATE', $order->id),
            sprintf("UPDATE orders SET status = 'active' WHERE id = %d", $order->id),
        ], $order, $intruder);

        $this->assertSame(Result::NotPending, $result);
        $this->assertSame($proposed->id, (int) $this->orderRow($order->id)->delivery_man_id);

        // And without competition, the intruder is identified as such.
        $other = $this->createProposal($proposed, Carbon::now()->subSeconds(5)->format('Y-m-d H:i:s'));
        $this->assertSame(Result::WrongDriver, $this->engine->acceptProposal($other, $intruder));
        $this->assertSame('courier_assigned', $this->orderRow($other->id)->status);
    }

    public function test_expiry_is_evaluated_after_the_lock(): void
    {
        $driver = $this->createDriver();
        // 59-60 s after S when the call starts (valid until S + 61 s); the competitor keeps the
        // order locked 3 s, so the lock is released at >= S + 62 s.
        $order = $this->createProposal($driver, Carbon::now()->subSeconds(59)->format('Y-m-d H:i:s'));
        $this->assertFalse($this->engine->isProposalExpired($order, Carbon::now()), 'Still valid when the call starts.');

        $result = $this->acceptAgainst([
            sprintf('SELECT id FROM orders WHERE id = %d FOR UPDATE', $order->id),
        ], $order, $driver, 3000);

        $this->assertSame(Result::Expired, $result, 'Deadline passed while waiting for the lock.');
        $this->assertSame('courier_assigned', $this->orderRow($order->id)->status);
    }

    public function test_acceptance_waits_and_succeeds_when_lock_holder_changes_nothing(): void
    {
        $driver = $this->createDriver();
        $order = $this->createProposal($driver, Carbon::now()->subSeconds(5)->format('Y-m-d H:i:s'));

        $result = $this->acceptAgainst([
            sprintf('SELECT id FROM orders WHERE id = %d FOR UPDATE', $order->id),
        ], $order, $driver);

        $this->assertSame(Result::Accepted, $result);
        $this->assertSame('active', $this->orderRow($order->id)->status);
    }

    // Guards / side effects / runtime

    public function test_refuses_to_run_inside_an_open_transaction(): void
    {
        $this->freezeAt(self::T0, 1_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);

        DB::beginTransaction();
        try {
            $this->engine->acceptProposal($order, $driver);
            $this->fail('Expected LogicException.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('acceptProposal() must own its transaction', $e->getMessage());
        } finally {
            DB::rollBack();
        }
        $this->assertSame('courier_assigned', $this->orderRow($order->id)->status);
    }

    public function test_unsaved_order_or_driver_throws(): void
    {
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);

        try {
            $this->engine->acceptProposal(new Order(), $driver);
            $this->fail('Expected InvalidArgumentException (order).');
        } catch (InvalidArgumentException $e) {
        }

        $this->expectException(InvalidArgumentException::class);
        $this->engine->acceptProposal($order, new User());
    }

    public function test_result_values_are_distinct(): void
    {
        $values = array_map(fn (Result $r) => $r->value, Result::cases());

        $this->assertSame(count($values), count(array_unique($values)));
        $this->assertContains('accepted', $values);
        $this->assertContains('expired', $values);
        $this->assertContains('wrong_driver', $values);
        $this->assertContains('not_pending', $values);
    }

    public function test_no_history_notification_or_job_created(): void
    {
        $this->freezeAt(self::T0, 1_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        $histories = DB::table('order_histories')->count();
        $notifications = DB::table('notifications')->count();

        $this->assertSame(Result::Accepted, $this->engine->acceptProposal($order, $driver));

        $this->assertSame($histories, DB::table('order_histories')->count());
        $this->assertSame($notifications, DB::table('notifications')->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_acceptance_has_no_runtime_caller(): void
    {
        $engine = realpath(app_path('Services/AutoAssignEngineV2.php'));
        $result = realpath(app_path('Services/AutoAssignV2AcceptanceResult.php'));
        // V2 engine family (Phase 3K orchestrator: itself without runtime caller, see its own test).
        $orchestrator = realpath(app_path('Services/AutoAssignV2SearchOrchestrator.php'));
        $runtime = realpath(app_path('Services/AutoAssignV2Runtime.php')); // Phase 3L runtime (entry points pinned by its own test)
        $acceptanceHook = realpath(app_path('Services/AutoAssignV2AcceptanceHook.php')); // Phase 3M acceptance hook
        $driverProposal = realpath(app_path('Services/AutoAssignV2DriverProposal.php')); // Phase 3N-D read-only Driver proposal view
        $callers = [];

        foreach ([app_path(), base_path('routes'), resource_path()] as $root) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php' || in_array($file->getRealPath(), [$engine, $result, $orchestrator, $runtime, $acceptanceHook, $driverProposal], true)) {
                    continue;
                }
                if (preg_match('/AutoAssignEngineV2|AutoAssignV2AcceptanceResult|acceptProposal|isProposalExpired|proposeAssignment/', file_get_contents($file->getPathname()))) {
                    $callers[] = $file->getPathname();
                }
            }
        }

        $this->assertSame([], $callers);
    }
}
