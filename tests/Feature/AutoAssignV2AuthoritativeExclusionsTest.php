<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\AutoAssignEngineV2;
use App\Services\AutoAssignV2ReleaseResult as Release;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Auto-Assign V2 — post-3J correction of 3H: authoritative exclusions.
 *
 * proposeAssignment() must re-read order_driver_exclusions AFTER locking the order and use
 * DB exclusions UNION the caller's list (a caller list can only add, never remove).
 *
 * Runs ONLY against veloxi_local_test, without DatabaseTransactions (the engine owns its
 * transactions; the race needs committed data). Fixtures in a dedicated city, deleted in
 * tearDown() (exclusions cascade); the temporary SLEEP trigger is dropped.
 */
class AutoAssignV2AuthoritativeExclusionsTest extends TestCase
{
    private const CITY = 990401;

    private const PICKUP_LAT = 48.9;

    private const PICKUP_LNG = 2.4;

    private const SLOW_TRIGGER = 'v2t_authexcl_orders_slow';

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

        DB::unprepared('DROP TRIGGER IF EXISTS ' . self::SLOW_TRIGGER);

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

        parent::tearDown();
    }

    // Fixtures (committed, real clock)

    private function createDriver(float $km, array $overrides = []): User
    {
        $suffix = uniqid('authx_', true);
        $now = Carbon::now();

        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Authoritative exclusions test driver',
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
            'last_assigned_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
        $this->driverIds[] = $id;

        return User::findOrFail($id);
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
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ], $overrides));
        $this->orderIds[] = $id;

        return Order::findOrFail($id);
    }

    private function exclude(Order $order, User $driver, string $reason = 'refused'): void
    {
        DB::table('order_driver_exclusions')->insert([
            'order_id' => $order->id,
            'delivery_man_id' => $driver->id,
            'reason' => $reason,
            'assignment_proposed_at' => Carbon::now()->subMinute()->format('Y-m-d H:i:s'),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    private function proposedTo(Order $order): ?int
    {
        $id = DB::table('orders')->where('id', $order->id)->value('delivery_man_id');

        return $id === null ? null : (int) $id;
    }

    // 1-4. DB exclusions are authoritative; caller list only adds

    public function test_db_exclusion_respected_with_empty_caller_list(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(3.0);
        $order = $this->createOrder();
        $this->exclude($order, $a);

        $this->assertSame($b->id, $this->engine->proposeAssignment($order, 7.0, [])->id);
    }

    public function test_effective_exclusions_are_db_union_caller(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $c = $this->createDriver(3.0);
        $order = $this->createOrder();
        $this->exclude($order, $a);

        $this->assertSame($c->id, $this->engine->proposeAssignment($order, 7.0, [$b->id])->id);
    }

    public function test_duplicates_are_normalized(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(2.0);
        $order = $this->createOrder();
        $this->exclude($order, $a);

        $this->assertSame([$a->id], AutoAssignEngineV2::normalizeExcludedDriverIds(
            array_merge($this->engine->excludedDriverIds($order), [$a->id, (string) $a->id, $a->id])
        ));
        $this->assertSame($b->id, $this->engine->proposeAssignment($order, 7.0, [$a->id, $a->id, (string) $a->id])->id);
    }

    public function test_caller_list_can_never_remove_a_db_exclusion(): void
    {
        $a = $this->createDriver(0.5);
        $order = $this->createOrder();
        $this->exclude($order, $a, 'expired');

        // No list form re-enables A: nothing else to propose.
        foreach ([[], [999999], ['abc'], [-1 * $a->id]] as $callerList) {
            $this->assertNull($this->engine->proposeAssignment($order, 7.0, $callerList));
        }
        $this->assertNull($this->proposedTo($order));
        $this->assertSame('create', DB::table('orders')->where('id', $order->id)->value('status'));
    }

    public function test_several_excluded_drivers(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(0.8);
        $c = $this->createDriver(1.1);
        $d = $this->createDriver(4.0);
        $order = $this->createOrder();
        foreach ([$a, $b, $c] as $driver) {
            $this->exclude($order, $driver);
        }

        $this->assertSame($d->id, $this->engine->proposeAssignment($order, 7.0)->id);
    }

    // 5-6. Scope: per order

    public function test_exclusion_of_another_order_does_not_affect_this_one(): void
    {
        $a = $this->createDriver(0.5);
        $this->createDriver(3.0);
        $other = $this->createOrder();
        $order = $this->createOrder();
        $this->exclude($other, $a);

        $this->assertSame($a->id, $this->engine->proposeAssignment($order, 7.0)->id);
    }

    public function test_excluded_driver_remains_eligible_for_other_orders(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(3.0);
        $o150 = $this->createOrder();
        $o151 = $this->createOrder();
        $this->exclude($o150, $a);

        $this->assertSame($b->id, $this->engine->proposeAssignment($o150, 7.0)->id);
        $this->assertSame($a->id, $this->engine->proposeAssignment($o151, 7.0)->id);
        $this->assertSame(1, (int) DB::table('users')->where('id', $a->id)->value('is_available'));
    }

    // 7. Legacy field never used

    public function test_legacy_cancelled_ids_neither_excludes_nor_overrides(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(3.0);
        // Legacy says "B excluded": ignored. DB says "A excluded": applied.
        $order = $this->createOrder(['cancelled_delivery_man_ids' => json_encode([$b->id])]);
        $this->exclude($order, $a);

        $this->assertSame($b->id, $this->engine->proposeAssignment($order, 7.0)->id);
        $this->assertSame(json_encode([$b->id]), DB::table('orders')->where('id', $order->id)->value('cancelled_delivery_man_ids'));
    }

    // 8, 10. Selection unchanged without exclusions

    public function test_selection_unchanged_without_exclusions(): void
    {
        $this->createDriver(1.0, ['last_assigned_at' => Carbon::now()->subMinute()]);
        $older = $this->createDriver(1.4, ['last_assigned_at' => Carbon::now()->subDay()]);
        $this->createDriver(1.7);
        $loaded = $this->createDriver(0.1);
        DB::table('orders')->insert(['delivery_man_id' => $loaded->id, 'status' => 'active', 'city_id' => self::CITY,
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        $order = $this->createOrder();

        // Same 3G answer (load first, then d0 + 500 m, then oldest last_assigned_at).
        $this->assertSame($older->id, $this->engine->selectCandidate($order, 7.0)->id);
        $this->assertSame($older->id, $this->engine->proposeAssignment($order, 7.0)->id);
    }

    public function test_capacity_still_enforced_with_exclusions(): void
    {
        $a = $this->createDriver(0.5);
        $full = $this->createDriver(1.0);
        for ($i = 0; $i < 5; $i++) {
            DB::table('orders')->insert(['delivery_man_id' => $full->id, 'status' => 'courier_assigned', 'city_id' => self::CITY,
                'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        }
        $order = $this->createOrder();
        $this->exclude($order, $a);

        $this->assertNull($this->engine->proposeAssignment($order, 7.0));
        $this->assertSame(5, $this->engine->activeOrderCount($full->id));
    }

    // 9. REAL race: stale (empty) caller list vs a committed 3J refusal

    /**
     * Process 2 (child, real engine): refuseProposal() on #150 proposed to A; a temporary trigger
     * makes its order UPDATE sleep, so it holds the order lock until it commits (exclusion A +
     * release). Process 1 (parent, real engine): a "retry" that prepared its exclusion list
     * BEFORE the refusal (empty), then calls proposeAssignment(#150, [], ...) while the refusal is
     * in flight. It must wait for the order lock and must NOT re-propose A.
     */
    public function test_stale_empty_list_never_reproposes_the_refusing_driver(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(3.0);
        $order = $this->createOrder();
        $this->assertSame($a->id, $this->engine->proposeAssignment($order, 7.0)->id);

        // The future retry loads its list before the refusal is committed: [].
        $staleList = $this->engine->excludedDriverIds($order);
        $this->assertSame([], $staleList);

        DB::unprepared('DROP TRIGGER IF EXISTS ' . self::SLOW_TRIGGER);
        DB::unprepared('CREATE TRIGGER ' . self::SLOW_TRIGGER . ' BEFORE UPDATE ON orders FOR EACH ROW BEGIN '
            . sprintf('IF NEW.id = %d THEN DO SLEEP(1.5); END IF;', $order->id) . ' END');

        $base = base_path();
        $code = <<<'PHP'
require getenv('V2T_BASE') . '/vendor/autoload.php';
$app = require getenv('V2T_BASE') . '/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.localtest');
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'veloxi_local_test') { exit(3); }
$engine = new App\Services\AutoAssignEngineV2();
$order = App\Models\Order::findOrFail((int) getenv('V2T_ORDER'));
$driver = App\Models\User::findOrFail((int) getenv('V2T_DRIVER'));
fwrite(STDOUT, "STARTING\n");
fflush(STDOUT);
$result = $engine->refuseProposal($order, $driver)->value;
fwrite(STDOUT, 'RESULT:' . $result . "\n" . 'COMMITTED_AT:' . sprintf('%.6F', microtime(true)) . "\n");
PHP;
        $env = array_merge(getenv(), ['V2T_BASE' => $base, 'V2T_ORDER' => (string) $order->id, 'V2T_DRIVER' => (string) $a->id]);
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $base, $env);
        $this->assertIsResource($process);
        $line = fgets($pipes[1]);
        if (trim((string) $line) !== 'STARTING') {
            $this->fail('Refusal process did not start: ' . $line . stream_get_contents($pipes[2]));
        }
        usleep(400_000); // child now holds the order lock (sleeping in its UPDATE)

        $started = microtime(true);
        $result = $this->engine->proposeAssignment($order, 7.0, $staleList);

        $out = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), 'Refusal process failed: ' . $errors . $out);
        DB::unprepared('DROP TRIGGER IF EXISTS ' . self::SLOW_TRIGGER);

        $this->assertStringContainsString('RESULT:' . Release::ReleasedRefused->value, $out, 'The 3J refusal committed.');
        $this->assertSame(1, preg_match('/COMMITTED_AT:([0-9.]+)/', $out, $m), $out);
        // Real overlap: the refusal committed AFTER the stale proposal call had started.
        $this->assertGreaterThan($started, (float) $m[1], 'No real race: the refusal committed before the proposal started.');
        $this->assertNotNull($result);
        $this->assertNotSame($a->id, $result->id, 'A (just excluded) must never be re-proposed.');
        $this->assertSame($b->id, $result->id);
        $this->assertSame($b->id, $this->proposedTo($order));
        $this->assertSame([$a->id], $this->engine->excludedDriverIds($order));
    }
}
