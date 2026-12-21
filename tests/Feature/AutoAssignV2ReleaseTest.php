<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\AutoAssignEngineV2;
use App\Services\AutoAssignV2AcceptanceResult as Accept;
use App\Services\AutoAssignV2ReleaseResult as Release;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Auto-Assign V2 — Phase 3J: persistent exclusion + atomic release (refusal / expiration).
 *
 * Runs ONLY against the local test database (veloxi_local_test). NOT wrapped in
 * DatabaseTransactions (the engine owns its transactions; concurrency needs committed data).
 * Fixtures live in a dedicated city and are deleted in tearDown() (exclusions cascade);
 * temporary test triggers are dropped; app_settings values restored.
 *
 * Concurrency: a child PHP process boots the application and runs the REAL engine operation
 * while a temporary MySQL trigger (SLEEP on the order UPDATE) keeps its order lock held, so the
 * parent's real engine operation genuinely competes for the same row.
 */
class AutoAssignV2ReleaseTest extends TestCase
{
    private const CITY = 990301;

    private const PICKUP_LAT = 48.9;

    private const PICKUP_LNG = 2.4;

    private const T0 = '2026-10-01 12:00:00';

    private const TRIGGERS = ['v2t_release_orders_fail', 'v2t_release_exclusions_fail', 'v2t_release_orders_slow'];

    private const SLOW_SECONDS = 1.5;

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

        foreach (self::TRIGGERS as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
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

    private function createDriver(float $km = 0.5, array $overrides = []): User
    {
        $suffix = uniqid('relv2_', true);
        $now = Carbon::now();

        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Release V2 test driver',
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
            'latitude' => sprintf('%.12F', self::PICKUP_LAT + rad2deg($km / AutoAssignEngineV2::EARTH_RADIUS_KM)),
            'longitude' => sprintf('%.12F', self::PICKUP_LNG),
            'last_location_update_at' => $now,
            'last_assigned_at' => '2026-10-01 11:59:00',
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
        $this->driverIds[] = $id;

        return User::withTrashed()->findOrFail($id);
    }

    private function createOrder(array $overrides = []): Order
    {
        $id = DB::table('orders')->insertGetId(array_merge([
            'status' => 'create',
            'city_id' => self::CITY,
            'pickup_point' => json_encode([
                'latitude' => sprintf('%.12F', self::PICKUP_LAT),
                'longitude' => sprintf('%.12F', self::PICKUP_LNG),
            ]),
            'cancelled_delivery_man_ids' => '[7]',
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ], $overrides));
        $this->orderIds[] = $id;

        return Order::withTrashed()->findOrFail($id);
    }

    /** A V2 proposal as written by Phase 3H. */
    private function createProposal(User $driver, $proposedAt = self::T0, array $overrides = []): Order
    {
        return $this->createOrder(array_merge([
            'status' => 'courier_assigned',
            'delivery_man_id' => $driver->id,
            'assignment_proposed_at' => $proposedAt,
        ], $overrides));
    }

    /** Proposal created with the real clock, $ageSeconds ago (stored at second precision). */
    private function createLiveProposal(User $driver, int $ageSeconds): Order
    {
        return $this->createProposal($driver, Carbon::now()->subSeconds($ageSeconds)->format('Y-m-d H:i:s'));
    }

    private function orderRow(int $id): object
    {
        return DB::table('orders')->where('id', $id)->first();
    }

    private function userRow(int $id): object
    {
        return DB::table('users')->where('id', $id)->first();
    }

    private function exclusions(?int $orderId = null): array
    {
        return DB::table('order_driver_exclusions')
            ->when($orderId !== null, fn ($q) => $q->where('order_id', $orderId))
            ->whereIn('delivery_man_id', $this->driverIds === [] ? [0] : $this->driverIds)
            ->orderBy('id')
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();
    }

    private function snapshot(): array
    {
        return [
            DB::table('orders')->where('city_id', self::CITY)->orWhereIn('id', $this->orderIds)->orderBy('id')->get()->toArray(),
            DB::table('users')->whereIn('id', $this->driverIds)->orderBy('id')->get()->toArray(),
            $this->exclusions(),
        ];
    }

    private function assertReleased(Order $order, User $driver, string $reason): void
    {
        $row = $this->orderRow($order->id);
        $this->assertSame('create', $row->status);
        $this->assertNull($row->delivery_man_id);
        $this->assertNull($row->assignment_proposed_at);

        $exclusions = $this->exclusions($order->id);
        $this->assertCount(1, $exclusions);
        $this->assertSame($driver->id, (int) $exclusions[0]['delivery_man_id']);
        $this->assertSame($reason, $exclusions[0]['reason']);
    }

    private function installTrigger(string $name, string $timing, string $table, string $body): void
    {
        DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
        DB::unprepared("CREATE TRIGGER {$name} {$timing} ON {$table} FOR EACH ROW BEGIN {$body} END");
    }

    // Competing REAL engine call in a child process (own MySQL connection)

    /**
     * Starts a child process that runs the real engine operation $op (refuse|accept|expire) on
     * $orderId. A temporary trigger makes the order UPDATE sleep, so the child holds the order
     * lock for SLOW_SECONDS. Returns once the child has started its call.
     */
    private function startEngineCompetitor(string $op, int $orderId, ?int $driverId = null): array
    {
        $this->installTrigger('v2t_release_orders_slow', 'BEFORE UPDATE', 'orders',
            sprintf('IF NEW.id = %d THEN DO SLEEP(%s); END IF;', $orderId, self::SLOW_SECONDS));

        $base = base_path();
        $code = <<<'PHP'
require getenv('V2T_BASE') . '/vendor/autoload.php';
$app = require getenv('V2T_BASE') . '/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.localtest');
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'veloxi_local_test') { exit(3); }
$engine = new App\Services\AutoAssignEngineV2();
$order = App\Models\Order::withTrashed()->findOrFail((int) getenv('V2T_ORDER'));
fwrite(STDOUT, "STARTING\n");
fflush(STDOUT);
$op = getenv('V2T_OP');
if ($op === 'refuse') {
    $result = $engine->refuseProposal($order, App\Models\User::withTrashed()->findOrFail((int) getenv('V2T_DRIVER')));
} elseif ($op === 'accept') {
    $result = $engine->acceptProposal($order, App\Models\User::withTrashed()->findOrFail((int) getenv('V2T_DRIVER')));
} else {
    $result = $engine->expireProposal($order);
}
fwrite(STDOUT, 'RESULT:' . $result->value . "\n");
PHP;

        $env = array_merge(getenv(), [
            'V2T_BASE' => $base,
            'V2T_OP' => $op,
            'V2T_ORDER' => (string) $orderId,
            'V2T_DRIVER' => (string) $driverId,
        ]);

        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $base, $env);
        $this->assertIsResource($process);

        $line = fgets($pipes[1]);
        if (trim((string) $line) !== 'STARTING') {
            $this->fail('Competitor did not start: ' . $line . stream_get_contents($pipes[2]));
        }
        // Let the child lock the order and reach its (sleeping) UPDATE.
        usleep(400_000);

        return [$process, $pipes];
    }

    private function finishEngineCompetitor(array $competitor): string
    {
        [$process, $pipes] = $competitor;
        $out = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), 'Competitor failed: ' . $errors . $out);
        $this->assertSame(1, preg_match('/RESULT:(\w+)/', $out, $m), 'No competitor result: ' . $out);

        return $m[1];
    }

    /**
     * Runs $parentCall while the child's real engine operation holds the order lock.
     *
     * @return array{0: string, 1: mixed} child result value, parent result
     */
    private function race(string $childOp, Order $order, ?User $childDriver, callable $parentCall): array
    {
        $competitor = $this->startEngineCompetitor($childOp, $order->id, $childDriver === null ? null : $childDriver->id);

        $started = microtime(true);
        $parentResult = $parentCall();
        $waitedMs = (microtime(true) - $started) * 1000;

        $childResult = $this->finishEngineCompetitor($competitor);
        DB::unprepared('DROP TRIGGER IF EXISTS v2t_release_orders_slow');
        $this->assertGreaterThan(500, $waitedMs, 'The parent call did not wait for the order lock.');

        return [$childResult, $parentResult];
    }

    // 1, 5, 9-13. Valid refusal

    public function test_valid_refusal_excludes_and_releases(): void
    {
        $this->freezeAt(self::T0, 20_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        $userBefore = $this->userRow($driver->id);

        $this->assertSame(Release::ReleasedRefused, $this->engine->refuseProposal($order, $driver));

        $this->assertReleased($order, $driver, 'refused');
        $exclusion = $this->exclusions($order->id)[0];
        $this->assertSame(self::T0, $exclusion['assignment_proposed_at'], 'Original proposal instant kept as trace.');
        $this->assertEquals($userBefore, $this->userRow($driver->id), 'is_available, GPS, last_assigned_at untouched.');
        $this->assertSame('[7]', $this->orderRow($order->id)->cancelled_delivery_man_ids, 'Legacy field untouched.');
    }

    public function test_release_changes_only_expected_order_columns(): void
    {
        $this->freezeAt(self::T0, 20_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        $before = (array) $this->orderRow($order->id);

        $this->engine->refuseProposal($order, $driver);

        $after = (array) $this->orderRow($order->id);
        $changed = array_keys(array_diff_assoc(array_map('strval', $after), array_map('strval', $before)));
        $this->assertSame([], array_values(array_diff($changed, ['assignment_proposed_at', 'delivery_man_id', 'status', 'updated_at'])), 'Unexpected order columns changed.');
        foreach (['assignment_proposed_at', 'delivery_man_id', 'status'] as $column) {
            $this->assertContains($column, $changed);
        }
    }

    public function test_caller_instance_is_not_mutated(): void
    {
        $this->freezeAt(self::T0, 20_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);

        $this->engine->refuseProposal($order, $driver);

        $this->assertSame('courier_assigned', $order->status);
        $this->assertSame($driver->id, $order->delivery_man_id);
    }

    // 2-4. Refusal rejected without write

    public function test_wrong_driver_refusal_changes_nothing(): void
    {
        $this->freezeAt(self::T0, 20_000_000);
        $driver = $this->createDriver();
        $other = $this->createDriver();
        $order = $this->createProposal($driver);
        $before = $this->snapshot();

        $this->assertSame(Release::WrongDriver, $this->engine->refuseProposal($order, $other));
        $this->assertEquals($before, $this->snapshot());
    }

    public static function non_pending_statuses(): array
    {
        $statuses = ['create', 'draft', 'pending', 'active', 'courier_picked_up', 'courier_departed',
            'courier_arrived', 'completed', 'cancelled', 'delayed', 'reschedule', 'failed'];

        return array_combine($statuses, array_map(fn ($s) => [$s], $statuses));
    }

    /** @dataProvider non_pending_statuses */
    public function test_order_not_courier_assigned_is_left_intact(string $status): void
    {
        $this->freezeAt(self::T0, 90_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver, self::T0, ['status' => $status]);
        $before = $this->snapshot();

        $this->assertSame(Release::NotPending, $this->engine->refuseProposal($order, $driver));
        $this->assertSame(Release::NotPending, $this->engine->expireProposal($order));
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_courier_assigned_without_driver_or_soft_deleted_is_left_intact(): void
    {
        $this->freezeAt(self::T0, 90_000_000);
        $driver = $this->createDriver();
        $noDriver = $this->createProposal($driver, self::T0, ['delivery_man_id' => null]);
        $deleted = $this->createProposal($driver, self::T0, ['deleted_at' => self::T0]);
        $before = $this->snapshot();

        $this->assertSame(Release::NotPending, $this->engine->refuseProposal($noDriver, $driver));
        $this->assertSame(Release::NotPending, $this->engine->expireProposal($noDriver));
        $this->assertSame(Release::NotPending, $this->engine->refuseProposal($deleted, $driver));
        $this->assertSame(Release::NotPending, $this->engine->expireProposal($deleted));
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_legacy_proposal_is_never_handled_by_v2(): void
    {
        $this->freezeAt(self::T0, 90_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver, null);
        $before = $this->snapshot();

        $this->assertSame(Release::NotV2Proposal, $this->engine->refuseProposal($order, $driver));
        $this->assertSame(Release::NotV2Proposal, $this->engine->expireProposal($order));
        $this->assertEquals($before, $this->snapshot());
    }

    // 5-8. Reason decided under lock with the 3I rule (S + 60 s + 1 s margin)

    public static function refusal_times(): array
    {
        return [
            'S + 10 s' => [10_000_000, Release::ReleasedRefused, 'refused'],
            'S + 60.000 s' => [60_000_000, Release::ReleasedRefused, 'refused'],
            'S + 61.000 s (deadline)' => [61_000_000, Release::ReleasedRefused, 'refused'],
            'S + 61.001 s' => [61_001_000, Release::ReleasedExpired, 'expired'],
            'S + 5 min' => [300_000_000, Release::ReleasedExpired, 'expired'],
        ];
    }

    /** @dataProvider refusal_times */
    public function test_refusal_reason_follows_expiry_rule(int $elapsed, Release $expected, string $reason): void
    {
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        $this->freezeAt(self::T0, $elapsed);

        $this->assertSame($expected, $this->engine->refuseProposal($order, $driver));
        $this->assertReleased($order, $driver, $reason);
    }

    public static function timeout_times(): array
    {
        return [
            'S + 10 s' => [10_000_000, Release::NotExpired],
            'S + 61.000 s (deadline)' => [61_000_000, Release::NotExpired],
            'S + 61.001 s' => [61_001_000, Release::ReleasedExpired],
            'S + 5 min' => [300_000_000, Release::ReleasedExpired],
        ];
    }

    /** @dataProvider timeout_times */
    public function test_timeout_releases_only_expired_proposals(int $elapsed, Release $expected): void
    {
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        $this->freezeAt(self::T0, $elapsed);
        $before = $this->snapshot();

        $this->assertSame($expected, $this->engine->expireProposal($order));

        if ($expected === Release::NotExpired) {
            $this->assertEquals($before, $this->snapshot(), 'Not expired: nothing released, nothing excluded.');
            $this->assertTrue(! $this->engine->isProposalExpired($order, Carbon::now()), 'Same rule as 3I.');
        } else {
            $this->assertReleased($order, $driver, 'expired');
        }
    }

    public function test_timeout_uses_configured_product_timeout(): void
    {
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        $this->freezeAt(self::T0, 90_000_000);
        DB::table('app_settings')->update(['assignment_response_timeout_seconds' => 120]);

        $this->assertSame(Release::NotExpired, $this->engine->expireProposal($order));

        DB::table('app_settings')->update(['assignment_response_timeout_seconds' => 60]);
        $this->assertSame(Release::ReleasedExpired, $this->engine->expireProposal($order));
    }

    // 14-15. Capacity / other orders

    public function test_release_frees_capacity_and_driver_stays_proposable(): void
    {
        $this->freezeAt(self::T0, 10_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        for ($i = 0; $i < 4; $i++) {
            $this->createOrder(['status' => 'active', 'delivery_man_id' => $driver->id]);
        }
        $this->assertSame(5, $this->engine->activeOrderCount($driver->id));
        $this->assertFalse($this->engine->hasCapacity($driver->id));

        $this->engine->refuseProposal($order, $driver);

        $this->assertSame(4, $this->engine->activeOrderCount($driver->id));
        $this->assertTrue($this->engine->hasCapacity($driver->id));
        $this->assertTrue($this->engine->passesAvailabilityCapacityAndGpsGate(User::findOrFail($driver->id)));
    }

    public function test_exclusion_concerns_only_that_order(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(2.0);
        $o150 = $this->createOrder();
        $o151 = $this->createOrder();

        $this->assertSame($a->id, $this->engine->proposeAssignment($o150, 7.0)->id);
        $this->assertSame(Release::ReleasedRefused, $this->engine->refuseProposal($o150, $a));

        // #150 continues with the V2 exclusion list -> B; #151 still goes to A.
        $this->assertSame([$a->id], $this->engine->excludedDriverIds($o150));
        $this->assertSame([], $this->engine->excludedDriverIds($o151));
        $this->assertSame($b->id, $this->engine->proposeAssignment($o150, 7.0, $this->engine->excludedDriverIds($o150))->id);
        $this->assertSame($a->id, $this->engine->proposeAssignment($o151, 7.0, $this->engine->excludedDriverIds($o151))->id);
    }

    public function test_exclusion_lasts_for_the_whole_order_life(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->createOrder();

        $this->engine->proposeAssignment($order, 7.0);
        $this->engine->refuseProposal($order, $a);
        $this->engine->proposeAssignment($order, 7.0, $this->engine->excludedDriverIds($order));
        $this->engine->refuseProposal($order, $b);

        $this->assertSame([$a->id, $b->id], $this->engine->excludedDriverIds($order));
        // Later attempts (wider radius, retries) still exclude both: nobody left.
        $this->assertNull($this->engine->proposeAssignment($order, 7.0, $this->engine->excludedDriverIds($order)));
        $this->assertSame('create', $this->orderRow($order->id)->status);
    }

    // 16-18. Uniqueness / idempotence

    public function test_unique_order_driver_pair_is_enforced_by_the_database(): void
    {
        $driver = $this->createDriver();
        $order = $this->createOrder();
        $row = ['order_id' => $order->id, 'delivery_man_id' => $driver->id, 'reason' => 'refused',
            'assignment_proposed_at' => self::T0, 'created_at' => self::T0, 'updated_at' => self::T0];
        DB::table('order_driver_exclusions')->insert($row);

        try {
            DB::table('order_driver_exclusions')->insert(array_merge($row, ['reason' => 'expired']));
            $this->fail('Duplicate pair accepted.');
        } catch (QueryException $e) {
            $this->assertSame(1062, (int) $e->errorInfo[1]);
        }

        try {
            DB::table('order_driver_exclusions')->insert([
                'order_id' => $order->id, 'delivery_man_id' => $this->createDriver()->id, 'reason' => 'other',
                'assignment_proposed_at' => self::T0,
            ]);
            $this->fail('Invalid reason accepted.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('reason', $e->getMessage());
        }
    }

    public function test_double_refusal_and_double_timeout_are_idempotent(): void
    {
        $driver = $this->createDriver();
        $refused = $this->createProposal($driver);
        $expired = $this->createProposal($driver);
        $this->freezeAt(self::T0, 10_000_000);
        $this->assertSame(Release::ReleasedRefused, $this->engine->refuseProposal($refused, $driver));
        $this->freezeAt(self::T0, 90_000_000);
        $this->assertSame(Release::ReleasedExpired, $this->engine->expireProposal($expired));
        $before = $this->snapshot();

        $this->assertSame(Release::NotPending, $this->engine->refuseProposal($refused, $driver));
        $this->assertSame(Release::NotPending, $this->engine->expireProposal($expired));
        $this->assertSame(Release::NotPending, $this->engine->expireProposal($refused));
        $this->assertEquals($before, $this->snapshot());
        $this->assertCount(1, $this->exclusions($refused->id));
        $this->assertCount(1, $this->exclusions($expired->id));
    }

    public function test_existing_pair_keeps_first_reason_and_order_is_still_released(): void
    {
        // Stale re-proposal to an already excluded Driver (the documented 3H blocker scenario).
        $this->freezeAt(self::T0, 90_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        DB::table('order_driver_exclusions')->insert([
            'order_id' => $order->id, 'delivery_man_id' => $driver->id, 'reason' => 'refused',
            'assignment_proposed_at' => '2026-10-01 11:50:00', 'created_at' => self::T0, 'updated_at' => self::T0,
        ]);

        $this->assertSame(Release::ReleasedExpired, $this->engine->expireProposal($order));

        $exclusions = $this->exclusions($order->id);
        $this->assertCount(1, $exclusions);
        $this->assertSame('refused', $exclusions[0]['reason']);
        $this->assertSame('create', $this->orderRow($order->id)->status);
        $this->assertNull($this->orderRow($order->id)->delivery_man_id);
    }

    // 22. Real rollback (MySQL errors inside the transaction)

    public function test_failure_on_order_release_rolls_back_the_exclusion(): void
    {
        $this->freezeAt(self::T0, 10_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        $before = $this->snapshot();

        // Exclusion INSERT runs first, then the order UPDATE fails for real.
        $this->installTrigger('v2t_release_orders_fail', 'BEFORE UPDATE', 'orders',
            sprintf("IF NEW.id = %d THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'v2 test forced release failure'; END IF;", $order->id));

        try {
            $this->engine->refuseProposal($order, $driver);
            $this->fail('Expected the forced failure.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('v2 test forced release failure', $e->getMessage());
        }

        $this->assertSame(0, DB::transactionLevel());
        $this->assertEquals($before, $this->snapshot(), 'Forbidden case A: no exclusion survives without release.');
        $this->assertSame([], $this->exclusions($order->id));
        $this->assertSame('courier_assigned', $this->orderRow($order->id)->status);
    }

    public function test_failure_on_exclusion_insert_leaves_order_proposed(): void
    {
        $this->freezeAt(self::T0, 90_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        $before = $this->snapshot();

        $this->installTrigger('v2t_release_exclusions_fail', 'BEFORE INSERT', 'order_driver_exclusions',
            sprintf("IF NEW.order_id = %d THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'v2 test forced exclusion failure'; END IF;", $order->id));

        try {
            $this->engine->expireProposal($order);
            $this->fail('Expected the forced failure.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('v2 test forced exclusion failure', $e->getMessage());
        }

        $this->assertEquals($before, $this->snapshot(), 'Forbidden case B: no release without exclusion.');
        $this->assertSame($driver->id, (int) $this->orderRow($order->id)->delivery_man_id);
    }

    // 19-21. Real concurrency: real engine vs real engine (child process holds the order lock)

    public function test_refusal_wins_then_acceptance_is_impossible(): void
    {
        $driver = $this->createDriver();
        $order = $this->createLiveProposal($driver, 5);

        [$child, $parent] = $this->race('refuse', $order, $driver, fn () => $this->engine->acceptProposal($order, $driver));

        $this->assertSame('released_refused', $child);
        $this->assertSame(Accept::NotPending, $parent);
        $this->assertReleased($order, $driver, 'refused');
    }

    public function test_acceptance_wins_then_refusal_is_impossible(): void
    {
        $driver = $this->createDriver();
        $order = $this->createLiveProposal($driver, 5);

        [$child, $parent] = $this->race('accept', $order, $driver, fn () => $this->engine->refuseProposal($order, $driver));

        $this->assertSame('accepted', $child);
        $this->assertSame(Release::NotPending, $parent);
        $this->assertSame('active', $this->orderRow($order->id)->status);
        $this->assertSame($driver->id, (int) $this->orderRow($order->id)->delivery_man_id);
        $this->assertSame([], $this->exclusions($order->id), 'No incorrect exclusion.');
    }

    public function test_acceptance_wins_then_timeout_does_nothing(): void
    {
        $driver = $this->createDriver();
        $order = $this->createLiveProposal($driver, 5);

        [$child, $parent] = $this->race('accept', $order, $driver, fn () => $this->engine->expireProposal($order));

        $this->assertSame('accepted', $child);
        $this->assertSame(Release::NotPending, $parent);
        $this->assertSame('active', $this->orderRow($order->id)->status);
        $this->assertSame([], $this->exclusions($order->id));
    }

    public function test_timeout_wins_then_acceptance_is_impossible(): void
    {
        $driver = $this->createDriver();
        $order = $this->createLiveProposal($driver, 90);

        [$child, $parent] = $this->race('expire', $order, null, fn () => $this->engine->acceptProposal($order, $driver));

        $this->assertSame('released_expired', $child);
        $this->assertSame(Accept::NotPending, $parent);
        $this->assertReleased($order, $driver, 'expired');
    }

    public function test_timeout_wins_over_late_refusal(): void
    {
        $driver = $this->createDriver();
        $order = $this->createLiveProposal($driver, 90);

        [$child, $parent] = $this->race('expire', $order, null, fn () => $this->engine->refuseProposal($order, $driver));

        $this->assertSame('released_expired', $child);
        $this->assertSame(Release::NotPending, $parent);
        $this->assertReleased($order, $driver, 'expired');
    }

    public function test_late_refusal_wins_over_timeout_with_reason_expired(): void
    {
        $driver = $this->createDriver();
        $order = $this->createLiveProposal($driver, 90);

        [$child, $parent] = $this->race('refuse', $order, $driver, fn () => $this->engine->expireProposal($order));

        $this->assertSame('released_expired', $child, 'Refusal evaluated after expiry -> reason expired.');
        $this->assertSame(Release::NotPending, $parent);
        $this->assertReleased($order, $driver, 'expired');
    }

    public function test_concurrent_double_refusal_single_exclusion(): void
    {
        $driver = $this->createDriver();
        $order = $this->createLiveProposal($driver, 5);

        [$child, $parent] = $this->race('refuse', $order, $driver, fn () => $this->engine->refuseProposal($order, $driver));

        $this->assertSame('released_refused', $child);
        $this->assertSame(Release::NotPending, $parent);
        $this->assertReleased($order, $driver, 'refused');
    }

    public function test_concurrent_double_timeout_single_exclusion(): void
    {
        $driver = $this->createDriver();
        $order = $this->createLiveProposal($driver, 90);

        [$child, $parent] = $this->race('expire', $order, null, fn () => $this->engine->expireProposal($order));

        $this->assertSame('released_expired', $child);
        $this->assertSame(Release::NotPending, $parent);
        $this->assertReleased($order, $driver, 'expired');
    }

    // 24. Exclusion list (read-only)

    public function test_excluded_driver_ids_reads_the_v2_table_only(): void
    {
        $a = $this->createDriver();
        $b = $this->createDriver();
        $order = $this->createOrder(['cancelled_delivery_man_ids' => json_encode([$a->id, $b->id, 999])]);

        $this->assertSame([], $this->engine->excludedDriverIds($order), 'Legacy field is never a V2 source.');

        foreach ([$b, $a] as $driver) {
            DB::table('order_driver_exclusions')->insert([
                'order_id' => $order->id, 'delivery_man_id' => $driver->id, 'reason' => 'refused',
                'assignment_proposed_at' => self::T0, 'created_at' => self::T0, 'updated_at' => self::T0,
            ]);
        }

        $ids = [$a->id, $b->id];
        sort($ids);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $this->engine->excludedDriverIds($order);
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame($ids, $result);
        $this->assertCount(1, $log);
        $this->assertMatchesRegularExpression('/^\s*select\b/i', $log[0]['query'], 'Read-only.');
        $this->assertSame([], $this->engine->excludedDriverIds(new Order()));
    }

    // Guards / side effects / runtime

    public function test_guards(): void
    {
        $this->freezeAt(self::T0, 10_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);

        DB::beginTransaction();
        try {
            $this->engine->refuseProposal($order, $driver);
            $this->fail('Expected LogicException.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('refuseProposal() must own its transaction', $e->getMessage());
        } finally {
            DB::rollBack();
        }

        foreach ([fn () => $this->engine->refuseProposal(new Order(), $driver),
            fn () => $this->engine->refuseProposal($order, new User()),
            fn () => $this->engine->expireProposal(new Order())] as $call) {
            try {
                $call();
                $this->fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException $e) {
            }
        }

        $this->assertSame('courier_assigned', $this->orderRow($order->id)->status);
        $this->assertSame([], $this->exclusions($order->id));
    }

    public function test_invalid_timeout_config_fails_closed_without_write(): void
    {
        $this->freezeAt(self::T0, 90_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        DB::table('app_settings')->update(['assignment_response_timeout_seconds' => 0]);
        $before = $this->snapshot();

        foreach ([fn () => $this->engine->refuseProposal($order, $driver), fn () => $this->engine->expireProposal($order)] as $call) {
            try {
                $call();
                $this->fail('Expected configuration exception.');
            } catch (\App\Exceptions\AutoAssignV2ConfigurationException $e) {
            }
        }
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_no_history_notification_or_job_and_no_legacy_write(): void
    {
        $this->freezeAt(self::T0, 10_000_000);
        $driver = $this->createDriver();
        $order = $this->createProposal($driver);
        $histories = DB::table('order_histories')->count();
        $notifications = DB::table('notifications')->count();

        $this->engine->refuseProposal($order, $driver);

        $this->assertSame($histories, DB::table('order_histories')->count());
        $this->assertSame($notifications, DB::table('notifications')->count());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame('[7]', $this->orderRow($order->id)->cancelled_delivery_man_ids);
    }

    public function test_release_has_no_runtime_caller(): void
    {
        $own = array_map('realpath', [
            app_path('Services/AutoAssignEngineV2.php'),
            app_path('Services/AutoAssignV2AcceptanceResult.php'),
            app_path('Services/AutoAssignV2ReleaseResult.php'),
            // V2 engine family (Phase 3K orchestrator: itself without runtime caller, see its own test).
            app_path('Services/AutoAssignV2SearchOrchestrator.php'),
            app_path('Services/AutoAssignV2Runtime.php'), // Phase 3L runtime (entry points pinned by its own test)
            app_path('Services/AutoAssignV2AcceptanceHook.php'), // Phase 3M acceptance hook
            app_path('Services/AutoAssignV2DriverProposal.php'), // Phase 3N-D read-only Driver proposal view
        ]);
        $callers = [];

        foreach ([app_path(), base_path('routes'), resource_path()] as $root) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php' || in_array($file->getRealPath(), $own, true)) {
                    continue;
                }
                if (preg_match('/AutoAssignEngineV2|AutoAssignV2ReleaseResult|refuseProposal|expireProposal|excludedDriverIds|order_driver_exclusions/', file_get_contents($file->getPathname()))) {
                    $callers[] = $file->getPathname();
                }
            }
        }

        $this->assertSame([], $callers);
    }
}
