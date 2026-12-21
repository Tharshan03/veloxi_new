<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\AutoAssignEngineV2;
use App\Services\AutoAssignV2SearchOrchestrator;
use App\Services\AutoAssignV2SearchTickResult as Tick;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Auto-Assign V2 — safety fix of the legacy order:autocancel command.
 *
 * - each candidate is re-checked under its row lock before cancelling (no stale cancel over a V2
 *   proposal);
 * - orders engaged in a V2 search (search_started_at set, search_status searching|paused) are
 *   never cancelled; legacy orders keep the historical rule.
 *
 * Runs ONLY against veloxi_local_test, without DatabaseTransactions (commands and engine own their
 * transactions; races need committed data). Before every autocancel run, the test asserts that the
 * only due candidates in the whole table are this test's fixtures (no real local order touched).
 */
class AutoAssignV2AutocancelSafetyTest extends TestCase
{
    private const CITY = 990601;

    private const PICKUP_LAT = 48.9;

    private const PICKUP_LNG = 2.4;

    private const SLOW_TRIGGER = 'v2t_autocancel_orders_slow';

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

        $columns = ['max_active_orders', 'gps_max_age_minutes', 'close_driver_tolerance_meters', 'assignment_response_timeout_seconds',
            'initial_search_radius_km', 'search_radius_step_km', 'max_search_radius_km', 'auto_assign_retry_interval_seconds',
            'max_initial_search_duration_minutes'];
        $this->settingsBackup = (array) DB::table('app_settings')->select(array_merge(['id'], $columns))->first();
        DB::table('app_settings')->update([
            'max_active_orders' => 5, 'gps_max_age_minutes' => 5, 'close_driver_tolerance_meters' => 500,
            'assignment_response_timeout_seconds' => 60, 'initial_search_radius_km' => 2, 'search_radius_step_km' => 1,
            'max_search_radius_km' => 7, 'auto_assign_retry_interval_seconds' => 30, 'max_initial_search_duration_minutes' => 15,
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

    // Fixtures

    /** end_time string as the app stores it, $minutes from now (UTC, as the command compares). */
    private static function endTime(int $minutes): string
    {
        return Carbon::now()->addMinutes($minutes)->format('Y-m-d H:i');
    }

    private function createDriver(float $km = 0.5): User
    {
        $suffix = uniqid('acx_', true);
        $now = Carbon::now();

        $id = DB::table('users')->insertGetId([
            'name' => 'Autocancel V2 test driver', 'email' => $suffix . '@example.test', 'username' => $suffix,
            'password' => 'not-a-real-hash', 'user_type' => 'delivery_man', 'status' => 1, 'city_id' => self::CITY,
            'email_verified_at' => $now, 'otp_verify_at' => $now, 'document_verified_at' => $now, 'is_available' => 1,
            'latitude' => sprintf('%.12F', self::PICKUP_LAT + rad2deg($km / AutoAssignEngineV2::EARTH_RADIUS_KM)),
            'longitude' => sprintf('%.12F', self::PICKUP_LNG), 'last_location_update_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->driverIds[] = $id;

        return User::findOrFail($id);
    }

    private function createOrder(?string $endTime, array $overrides = []): Order
    {
        $id = DB::table('orders')->insertGetId(array_merge([
            'status' => 'create',
            'city_id' => self::CITY,
            'pickup_point' => json_encode([
                'start_time' => Carbon::now()->format('Y-m-d H:i:s'),
                'end_time' => $endTime,
                'latitude' => sprintf('%.12F', self::PICKUP_LAT),
                'longitude' => sprintf('%.12F', self::PICKUP_LNG),
            ]),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ], $overrides));
        $this->orderIds[] = $id;

        return Order::withTrashed()->findOrFail($id);
    }

    private function v2Search(string $searchStatus): array
    {
        return [
            'search_started_at' => Carbon::now()->subMinutes(5)->format('Y-m-d H:i:s'),
            'search_window_started_at' => Carbon::now()->subMinutes(5)->format('Y-m-d H:i:s'),
            'search_status' => $searchStatus,
            'search_last_attempt_at' => Carbon::now()->subMinutes(1)->format('Y-m-d H:i:s'),
            'search_retry_count' => 3,
        ];
    }

    private function orderStatus(Order $order): string
    {
        return DB::table('orders')->where('id', $order->id)->value('status');
    }

    /** Guard: every order the command could cancel right now is one of this test's fixtures. */
    private function assertOnlyFixtureCandidates(): void
    {
        $due = DB::table('orders')->where('status', 'create')->whereNull('deleted_at')
            ->whereRaw("STR_TO_DATE(JSON_UNQUOTE(JSON_EXTRACT(pickup_point, '$.end_time')), '%Y-%m-%d %H:%i') < ?", [Carbon::now()->addMinutes(31)])
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame([], array_values(array_diff($due, $this->orderIds)), 'A real local order would be cancelled: aborting.');
    }

    private function autocancel(): void
    {
        $this->assertOnlyFixtureCandidates();
        $this->assertSame(0, Artisan::call('order:autocancel'));
    }

    // 1-2, 8. Legacy (non-V2) orders: historical behaviour kept

    public function test_legacy_due_order_is_still_cancelled(): void
    {
        $order = $this->createOrder(self::endTime(10), ['cancelled_delivery_man_ids' => json_encode([12345])]);
        $before = (array) DB::table('orders')->where('id', $order->id)->first();

        $this->autocancel();

        $after = (array) DB::table('orders')->where('id', $order->id)->first();
        $this->assertSame('cancelled', $after['status']);
        $changed = array_keys(array_diff_assoc(array_map('strval', $after), array_map('strval', $before)));
        $this->assertSame([], array_values(array_diff($changed, ['status', 'updated_at'])), 'Only status (+updated_at) written, as before.');
    }

    public function test_legacy_past_end_time_is_cancelled_and_boundary_is_strict(): void
    {
        $past = $this->createOrder(self::endTime(-60));
        $notDue = $this->createOrder(self::endTime(120));
        $noEndTime = $this->createOrder(null);

        $this->autocancel();

        $this->assertSame('cancelled', $this->orderStatus($past));
        $this->assertSame('create', $this->orderStatus($notDue));
        $this->assertSame('create', $this->orderStatus($noEndTime));
    }

    // 3-4, 7, 8. V2 searches protected

    public function test_v2_searching_order_is_never_cancelled(): void
    {
        $order = $this->createOrder(self::endTime(10), array_merge($this->v2Search('searching'), ['cancelled_delivery_man_ids' => '[]']));

        $this->autocancel();

        $this->assertSame('create', $this->orderStatus($order));
    }

    public function test_v2_paused_order_is_never_cancelled(): void
    {
        $order = $this->createOrder(self::endTime(-60), $this->v2Search('paused'));

        $this->autocancel();

        $this->assertSame('create', $this->orderStatus($order));
    }

    public function test_v2_search_without_end_time_is_untouched(): void
    {
        $order = $this->createOrder(null, $this->v2Search('searching'));

        $this->autocancel();

        $this->assertSame('create', $this->orderStatus($order));
    }

    public function test_v2_criterion_requires_both_search_started_at_and_searching_or_paused(): void
    {
        // Not a V2 search by the criterion: historical rule applies.
        $statusOnly = $this->createOrder(self::endTime(10), ['search_status' => 'searching']);
        $startedOnly = $this->createOrder(self::endTime(10), ['search_started_at' => Carbon::now()->subMinutes(5)]);
        $otherStatus = $this->createOrder(self::endTime(10), array_merge($this->v2Search('searching'), ['search_status' => 'exhausted']));

        $this->autocancel();

        $this->assertSame('cancelled', $this->orderStatus($statusOnly));
        $this->assertSame('cancelled', $this->orderStatus($startedOnly));
        $this->assertSame('cancelled', $this->orderStatus($otherStatus));
    }

    // 5-6. Other statuses

    public function test_courier_assigned_and_active_are_never_cancelled(): void
    {
        $driver = $this->createDriver();
        $proposed = $this->createOrder(self::endTime(10), array_merge($this->v2Search('searching'), [
            'status' => 'courier_assigned', 'delivery_man_id' => $driver->id, 'assignment_proposed_at' => Carbon::now(),
        ]));
        $legacyProposed = $this->createOrder(self::endTime(10), ['status' => 'courier_assigned', 'delivery_man_id' => $driver->id]);
        $accepted = $this->createOrder(self::endTime(10), array_merge($this->v2Search('searching'), [
            'status' => 'active', 'delivery_man_id' => $driver->id,
        ]));
        $soft = $this->createOrder(self::endTime(10), ['deleted_at' => Carbon::now()]);

        $this->autocancel();

        $this->assertSame('courier_assigned', $this->orderStatus($proposed));
        $this->assertSame('courier_assigned', $this->orderStatus($legacyProposed));
        $this->assertSame('active', $this->orderStatus($accepted), 'Order status has priority over a stale search_status.');
        $this->assertSame('create', $this->orderStatus($soft));
    }

    // 3K integration (orchestrator states)

    public function test_orchestrator_states_are_protected(): void
    {
        $orchestrator = new AutoAssignV2SearchOrchestrator();
        $searching = $this->createOrder(self::endTime(10));
        $this->assertSame(Tick::NoCandidate, $orchestrator->tick($searching));   // no Driver: V2 search starts
        $paused = $this->createOrder(self::endTime(10), array_merge($this->v2Search('searching'), [
            'search_window_started_at' => Carbon::now()->subMinutes(16)->format('Y-m-d H:i:s'),
        ]));
        $this->assertSame(Tick::Paused, $orchestrator->tick($paused));
        $legacy = $this->createOrder(self::endTime(10));

        $this->autocancel();

        $this->assertSame('create', $this->orderStatus($searching));
        $this->assertSame('create', $this->orderStatus($paused));
        $this->assertSame('cancelled', $this->orderStatus($legacy));

        $this->assertSame(\App\Services\AutoAssignV2ContinueResult::Resumed, $orchestrator->continueSearch($paused));
        $this->autocancel();
        $this->assertSame('create', $this->orderStatus($paused), 'Still protected after Continue.');
    }

    // Real concurrency: autocancel vs 3H proposal (child process holds the order lock)

    /**
     * Child (real code, own MySQL connection) runs $op ('autocancel' | 'propose') while a SLEEP
     * trigger on the order UPDATE keeps its row lock; the parent runs the other operation.
     */
    private function race(string $op, Order $order, callable $parentCall): array
    {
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
fwrite(STDOUT, "STARTING\n");
fflush(STDOUT);
if (getenv('V2T_OP') === 'autocancel') {
    $result = 'exit_' . Illuminate\Support\Facades\Artisan::call('order:autocancel');
} else {
    $driver = (new App\Services\AutoAssignEngineV2())->proposeAssignment(App\Models\Order::findOrFail((int) getenv('V2T_ORDER')), 7.0);
    $result = $driver === null ? 'none' : 'driver_' . $driver->id;
}
fwrite(STDOUT, 'RESULT:' . $result . "\nDONE_AT:" . sprintf('%.6F', microtime(true)) . "\n");
PHP;
        $env = array_merge(getenv(), ['V2T_BASE' => $base, 'V2T_OP' => $op, 'V2T_ORDER' => (string) $order->id]);
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $base, $env);
        $this->assertIsResource($process);
        $line = fgets($pipes[1]);
        if (trim((string) $line) !== 'STARTING') {
            $this->fail('Child did not start: ' . $line . stream_get_contents($pipes[2]));
        }
        usleep(400_000);

        $started = microtime(true);
        $parentResult = $parentCall();

        $out = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), 'Child failed: ' . $errors . $out);
        DB::unprepared('DROP TRIGGER IF EXISTS ' . self::SLOW_TRIGGER);
        $this->assertSame(1, preg_match('/RESULT:(\w+)\s+DONE_AT:([0-9.]+)/', $out, $m), $out);
        $this->assertGreaterThan($started, (float) $m[2], 'No real overlap between child and parent.');

        return [$m[1], $parentResult];
    }

    private function assertNoOrphanProposal(Order $order): void
    {
        $row = DB::table('orders')->where('id', $order->id)->first();
        if ($row->status === 'cancelled') {
            $this->assertNull($row->delivery_man_id, 'Forbidden: cancelled with a Driver.');
            $this->assertNull($row->assignment_proposed_at, 'Forbidden: cancelled with a V2 proposal.');
        }
    }

    public function test_3h_wins_the_lock_then_autocancel_abstains(): void
    {
        $driver = $this->createDriver();
        $order = $this->createOrder(self::endTime(10)); // legacy-due 'create' order, no V2 search state
        $this->assertOnlyFixtureCandidates();

        // Child = real 3H proposal holding the order lock; parent = real order:autocancel (it read
        // the order as a 'create' candidate before the proposal committed).
        [$child, $parent] = $this->race('propose', $order, fn () => Artisan::call('order:autocancel'));

        $this->assertSame('driver_' . $driver->id, $child);
        $this->assertSame(0, $parent);
        $this->assertSame('courier_assigned', $this->orderStatus($order), 'autocancel saw courier_assigned and did not cancel.');
        $this->assertSame($driver->id, (int) DB::table('orders')->where('id', $order->id)->value('delivery_man_id'));
        $this->assertNoOrphanProposal($order);
    }

    public function test_autocancel_wins_the_lock_then_3h_abstains(): void
    {
        $driver = $this->createDriver();
        $order = $this->createOrder(self::endTime(10));
        $this->assertOnlyFixtureCandidates();

        // Child = real order:autocancel holding the order lock while cancelling; parent = real 3H.
        [$child, $parent] = $this->race('autocancel', $order, fn () => (new AutoAssignEngineV2())->proposeAssignment($order, 7.0));

        $this->assertSame('exit_0', $child);
        $this->assertNull($parent, '3H saw a cancelled order: no proposal.');
        $this->assertSame('cancelled', $this->orderStatus($order));
        $this->assertNull(DB::table('users')->where('id', $driver->id)->value('last_assigned_at'));
        $this->assertNoOrphanProposal($order);
    }
}
