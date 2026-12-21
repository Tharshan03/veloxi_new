<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\AutoAssignEngineV2;
use App\Services\AutoAssignV2ReleaseResult as Release;
use App\Services\AutoAssignV2Runtime;
use App\Services\AutoAssignV2SearchOrchestrator;
use App\Services\AutoAssignV2SearchTickResult as Tick;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Auto-Assign V2 — Phase 3L: local runtime (finite scanner + event hooks), no queue.
 *
 * Runs ONLY against veloxi_local_test, without DatabaseTransactions (engine, orchestrator and runner
 * own their transactions; races need committed data). Fixtures in a dedicated city, deleted in
 * tearDown() (with their Sanctum tokens); temporary SLEEP trigger dropped; runner lock released;
 * app_settings restored.
 *
 * Time tests freeze the clock and inject a sleeper that advances it (no real 30 s wait). Race tests
 * use the real clock and a child PHP process running the REAL runtime code.
 */
class AutoAssignV2RuntimeTest extends TestCase
{
    private const CITY = 990701;

    private const OTHER_CITY = 990702;

    private const PICKUP_LAT = 48.9;

    private const PICKUP_LNG = 2.4;

    private const T0 = '2026-10-01 12:00:00';

    private const SLOW_TRIGGER = 'v2t_runtime_orders_slow';

    private array $driverIds = [];

    private array $orderIds = [];

    private ?array $settingsBackup = null;

    private array $sleeps = [];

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
        // phpunit.xml forces CACHE_DRIVER=array (per-process memory): use the real shared 'file' store,
        // as the cron-started runners will, so the runner lock is visible across processes.
        config(['cache.default' => 'file']);
        Cache::lock(AutoAssignV2Runtime::LOCK_NAME)->forceRelease();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        Carbon::setTestNow();
        Cache::lock(AutoAssignV2Runtime::LOCK_NAME)->forceRelease();
        DB::unprepared('DROP TRIGGER IF EXISTS ' . self::SLOW_TRIGGER);

        $fixtureOrderIds = DB::table('orders')->whereIn('city_id', [self::CITY, self::OTHER_CITY])->pluck('id')->merge($this->orderIds)->all();
        if ($fixtureOrderIds !== []) {
            DB::table('order_histories')->whereIn('order_id', $fixtureOrderIds)->delete();
        }
        DB::table('orders')->whereIn('city_id', [self::CITY, self::OTHER_CITY])->delete();
        if ($this->driverIds !== []) {
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $this->driverIds)->delete();
            DB::table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', $this->driverIds)->delete(); // roles auto-assigned by the assign_user_role middleware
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

    // Clock / fixtures

    private function at(float $seconds): Carbon
    {
        $now = Carbon::parse(self::T0)->addMicroseconds((int) round($seconds * 1000000));
        Carbon::setTestNow($now);
        $this->refreshGps();

        return $now;
    }

    private function refreshGps(): void
    {
        if ($this->driverIds !== []) {
            DB::table('users')->whereIn('id', $this->driverIds)->update(['last_location_update_at' => Carbon::now()->format('Y-m-d H:i:s')]);
        }
    }

    /** Runtime whose sleeper advances the frozen clock (records each requested wait). */
    private function runtime(): AutoAssignV2Runtime
    {
        return new AutoAssignV2Runtime(null, null, function (float $seconds): void {
            $this->sleeps[] = $seconds;
            Carbon::setTestNow(Carbon::now()->addMicroseconds((int) round($seconds * 1000000)));
            $this->refreshGps();
        });
    }

    private function orchestrator(): AutoAssignV2SearchOrchestrator
    {
        return new AutoAssignV2SearchOrchestrator();
    }

    private function createDriver(float $km, array $overrides = []): User
    {
        $suffix = uniqid('rt_', true);
        $now = Carbon::now();

        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Runtime V2 test driver', 'email' => $suffix . '@example.test', 'username' => $suffix,
            'password' => 'not-a-real-hash', 'user_type' => 'delivery_man', 'status' => 1, 'city_id' => self::CITY,
            'email_verified_at' => $now, 'otp_verify_at' => $now, 'document_verified_at' => $now, 'is_available' => 1,
            'latitude' => sprintf('%.12F', self::PICKUP_LAT + rad2deg($km / AutoAssignEngineV2::EARTH_RADIUS_KM)),
            'longitude' => sprintf('%.12F', self::PICKUP_LNG), 'last_location_update_at' => $now, 'last_assigned_at' => null,
            'created_at' => $now, 'updated_at' => $now,
        ], $overrides));
        $this->driverIds[] = $id;

        return User::findOrFail($id);
    }

    private function createOrder(array $overrides = []): Order
    {
        $id = DB::table('orders')->insertGetId(array_merge([
            'status' => 'create', 'city_id' => self::CITY,
            'pickup_point' => json_encode(['latitude' => sprintf('%.12F', self::PICKUP_LAT), 'longitude' => sprintf('%.12F', self::PICKUP_LNG)]),
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ], $overrides));
        $this->orderIds[] = $id;

        return Order::withTrashed()->findOrFail($id);
    }

    /** A running V2 search state (as 3K writes it) for fixtures with the real clock. */
    private function runningSearch(string $status = 'searching', int $startedSecondsAgo = 45, int $lastAttemptSecondsAgo = 44): array
    {
        return [
            'search_started_at' => Carbon::now()->subSeconds($startedSecondsAgo)->format('Y-m-d H:i:s'),
            'search_window_started_at' => Carbon::now()->subSeconds($startedSecondsAgo)->format('Y-m-d H:i:s'),
            'search_status' => $status,
            'search_last_attempt_at' => Carbon::now()->subSeconds($lastAttemptSecondsAgo)->format('Y-m-d H:i:s'),
            'search_retry_count' => 1,
        ];
    }

    private function row(Order $order): object
    {
        return DB::table('orders')->where('id', $order->id)->first();
    }

    private function token(User $user): string
    {
        return $user->createToken('phase3l-test')->plainTextToken;
    }

    // A. Finite runner

    public function test_runner_does_two_passes_30s_apart_then_exits(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator()->tick($order); // search started, nobody around

        $this->at(10);
        $stats = $this->runtime()->run(2, 30.0);

        $this->assertCount(2, $stats);
        $this->assertCount(1, $this->sleeps);
        $this->assertEqualsWithDelta(30.0, $this->sleeps[0], 0.01, 'Second pass at start + 30 s.');
        $this->assertSame(1, $stats[0]['scanned']);
        $this->assertSame(1, $stats[0][Tick::NotDue->value], 'Pass 1 at T+10: slot 0 already attempted.');
        $this->assertSame(1, $stats[1][Tick::NoCandidate->value], 'Pass 2 at T+40: slot 1 attempted.');
        $this->assertSame(2, (int) $this->row($order)->search_retry_count);
    }

    public function test_command_runs_and_exits(): void
    {
        $this->assertSame(0, Artisan::call('veloxi:auto-assign-v2-run', ['--passes' => 2, '--interval' => 0]));
        $output = Artisan::output();
        $this->assertStringContainsString('pass 1:', $output);
        $this->assertStringContainsString('pass 2:', $output);
    }

    // C. Scan selection

    public function test_only_active_v2_searches_are_scanned(): void
    {
        $this->at(0);
        $a = $this->createDriver(9.0); // out of every radius: nothing proposed
        $searching = $this->createOrder($this->frozenSearch('searching'));
        $proposedSearching = $this->createOrder(array_merge($this->frozenSearch('searching'), [
            'status' => 'courier_assigned', 'delivery_man_id' => $a->id, 'assignment_proposed_at' => self::T0]));
        $proposedPaused = $this->createOrder(array_merge($this->frozenSearch('paused'), [
            'status' => 'courier_assigned', 'delivery_man_id' => $a->id, 'assignment_proposed_at' => self::T0]));
        $ignored = [
            $this->createOrder($this->frozenSearch('paused')),
            $this->createOrder(), // legacy create
            $this->createOrder(['status' => 'courier_assigned', 'delivery_man_id' => $a->id]), // legacy proposal
            $this->createOrder(array_merge($this->frozenSearch('searching'), ['status' => 'active', 'delivery_man_id' => $a->id])),
            $this->createOrder(array_merge($this->frozenSearch('searching'), ['status' => 'completed'])),
            $this->createOrder(array_merge($this->frozenSearch('searching'), ['status' => 'cancelled'])),
            $this->createOrder(array_merge($this->frozenSearch('searching'), ['status' => 'draft'])),
            $this->createOrder(['search_status' => 'searching']), // no search_started_at
        ];

        $ids = AutoAssignV2Runtime::activeSearches()->whereIn('city_id', [self::CITY])->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $this->assertSame([$searching->id, $proposedSearching->id, $proposedPaused->id], $ids);

        $before = array_map(fn (Order $o) => (array) $this->row($o), $ignored);
        $this->at(5);
        $this->runtime()->scanOnce();
        $this->assertEquals($before, array_map(fn (Order $o) => (array) $this->row($o), $ignored), 'Ignored orders untouched.');
    }

    private function frozenSearch(string $status): array
    {
        return [
            'search_started_at' => self::T0, 'search_window_started_at' => self::T0, 'search_status' => $status,
            'search_last_attempt_at' => self::T0, 'search_retry_count' => 1,
        ];
    }

    // F. Delay / crash: radius from elapsed time

    public function test_runner_absent_40s_and_90s_radius_from_real_time(): void
    {
        $this->at(0);
        $this->createDriver(9.0);
        $x = $this->createOrder();
        $y = $this->createOrder();
        $this->orchestrator()->tick($x);
        $this->orchestrator()->tick($y);

        $this->at(40);   // runner was absent 40 s
        $this->runtime()->scanOnce();
        $this->assertEquals(3.0, $this->row($x)->search_radius_current);

        $this->at(130);  // absent 90 s more (and y never seen in between)
        $this->runtime()->scanOnce();
        $this->assertEquals(6.0, $this->row($x)->search_radius_current);
        $this->assertEquals(6.0, $this->row($y)->search_radius_current, 'Not 3 km: radius follows elapsed time.');
        $this->assertSame(3, (int) $this->row($x)->search_retry_count);
        $this->assertSame(3, (int) $this->row($y)->search_retry_count);
    }

    public function test_late_runner_finds_driver_at_the_radius_of_elapsed_time(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator()->tick($order);
        $far = $this->createDriver(3.8);

        $this->at(72);
        $this->runtime()->scanOnce();

        $this->assertSame($far->id, (int) $this->row($order)->delivery_man_id);
        $this->assertEquals(4.0, $this->row($order)->search_radius_current);
    }

    public function test_double_scan_in_same_slot_is_idempotent(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator()->tick($order);
        $this->at(31);
        $first = $this->runtime()->scanOnce();
        $second = $this->runtime()->scanOnce();

        $this->assertSame(1, $first[Tick::NoCandidate->value]);
        $this->assertSame(1, $second[Tick::NotDue->value]);
        $this->assertSame(2, (int) $this->row($order)->search_retry_count);
    }

    // G. Expiration through 3K (3I/3J primitives)

    public function test_pending_proposal_is_kept_then_expired_and_retried_by_the_runner(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $order = $this->createOrder();
        $this->orchestrator()->tick($order);
        $b = $this->createDriver(1.0);

        $this->at(30);
        $this->runtime()->scanOnce();
        $this->assertSame($a->id, (int) $this->row($order)->delivery_man_id, 'Not expired: intact.');

        $this->at(61.001);
        $this->runtime()->scanOnce();
        $this->assertSame($b->id, (int) $this->row($order)->delivery_man_id);
        $this->assertSame('expired', DB::table('order_driver_exclusions')->where('order_id', $order->id)->where('delivery_man_id', $a->id)->value('reason'));
    }

    public function test_runner_has_no_expiration_formula_of_its_own(): void
    {
        $source = file_get_contents(app_path('Services/AutoAssignV2Runtime.php'));

        foreach (['assignment_response_timeout_seconds', 'addSeconds', 'addMinutes', 'isProposalExpired', 'expireProposal', 'search_radius', 'radiusKm', 'max_initial_search_duration', 'search_window_started_at', 'search_last_attempt_at'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $source, $forbidden);
        }
    }

    public function test_event_retry_works_in_the_same_slot_with_before_after_values(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->createOrder();
        $this->orchestrator()->tick($order); // slot 0 attempt -> A
        $before = $this->row($order);
        $this->assertSame(self::T0, $before->search_last_attempt_at);
        $this->assertSame(1, (int) $before->search_retry_count);

        $this->at(5); // still slot 0
        $this->assertSame(Release::ReleasedRefused, (new AutoAssignEngineV2())->refuseProposal($order, $a));
        $this->assertSame(Tick::NotDue, $this->orchestrator()->tick($order), 'Periodic tick: slot 0 already attempted.');
        $this->assertSame(Tick::Proposed, $this->orchestrator()->tick($order, true), 'Event tick: retries in the same slot.');

        $after = $this->row($order);
        $this->assertSame('2026-10-01 12:00:05', $after->search_last_attempt_at);
        $this->assertSame(2, (int) $after->search_retry_count);
        $this->assertSame($b->id, (int) $after->delivery_man_id);
    }

    public function test_missed_event_retry_is_recovered_by_the_next_periodic_pass(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->createOrder();
        $this->orchestrator()->tick($order); // slot 0 -> A

        $this->at(5);
        // Refusal WITHOUT the immediate retry (simulates a lost/failed event): order create + searching.
        (new AutoAssignEngineV2())->refuseProposal($order, $a);
        $this->assertSame('create', $this->row($order)->status);

        // Runner started at T+10: pass 1 (slot 0, already attempted) -> not due; pass 2 at T+40 (slot 1) -> B.
        $this->at(10);
        $stats = $this->runtime()->run(2, 30.0);
        $this->assertSame(1, $stats[0][Tick::NotDue->value]);
        $this->assertSame(1, $stats[1][Tick::Proposed->value]);
        $this->assertSame($b->id, (int) $this->row($order)->delivery_man_id, 'Never lost: recovered at the next 30 s slot.');
        $this->assertSame('2026-10-01 12:00:40', $this->row($order)->search_last_attempt_at);
    }

    // H. Pause

    public function test_paused_search_is_never_woken_by_the_runner(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator()->tick($order);
        $this->at(900);
        $this->assertSame(Tick::Paused, $this->orchestrator()->tick($order));
        $this->createDriver(0.5);

        foreach ([930, 960, 3600] as $s) {
            $this->at($s);
            $this->runtime()->run(2, 30.0);
        }

        $this->assertSame('paused', $this->row($order)->search_status);
        $this->assertNull($this->row($order)->delivery_man_id);
    }

    // I. Refusal hooks (real HTTP endpoint)

    public function test_v2_refusal_via_endpoint_retries_immediately(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->createOrder(['cancelled_delivery_man_ids' => '[]']);
        $this->orchestrator()->tick($order);
        $this->assertSame($a->id, (int) $this->row($order)->delivery_man_id);

        $this->at(5); // same 30 s slot: only the event can retry now
        $response = $this->withHeader('Authorization', 'Bearer ' . $this->token($a))
            ->postJson('/api/order-auto-assign', ['id' => $order->id, 'cancelled_delivery_man_ids' => [$a->id]]);

        $response->assertOk();
        $this->assertSame($order->id, (int) $response->json('order_id'));
        $this->assertSame($b->id, (int) $this->row($order)->delivery_man_id, 'B proposed immediately.');
        $this->assertSame('refused', DB::table('order_driver_exclusions')->where('order_id', $order->id)->where('delivery_man_id', $a->id)->value('reason'));
        $this->assertSame('[]', $this->row($order)->cancelled_delivery_man_ids, 'Legacy field untouched by V2.');
    }

    public function test_v2_refusal_by_another_driver_is_forbidden(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $other = $this->createDriver(1.0);
        $order = $this->createOrder();
        $this->orchestrator()->tick($order);
        $before = (array) $this->row($order);

        $this->at(5);
        $this->withHeader('Authorization', 'Bearer ' . $this->token($other))
            ->postJson('/api/order-auto-assign', ['id' => $order->id, 'cancelled_delivery_man_ids' => [$other->id]])
            ->assertStatus(403);

        $this->assertEquals($before, (array) $this->row($order));
    }

    public function test_legacy_refusal_keeps_the_legacy_flow(): void
    {
        $driver = $this->createDriver(0.5);
        $order = $this->createOrder(); // no V2 state
        $response = $this->withHeader('Authorization', 'Bearer ' . $this->token($driver))
            ->postJson('/api/order-auto-assign', ['id' => $order->id, 'cancelled_delivery_man_ids' => [$driver->id]]);

        $response->assertOk();
        $this->assertSame($order->id, (int) $response->json('order_id'));
        $row = $this->row($order);
        // Legacy autoAssignOrder(): request list stored, no candidate -> create / auto_assign 0.
        $this->assertSame(json_encode([$driver->id]), $row->cancelled_delivery_man_ids);
        $this->assertSame('create', $row->status);
        $this->assertSame(0, (int) $row->auto_assign);
        $this->assertNull($row->search_started_at, 'V2 never involved.');
        $this->assertSame(0, DB::table('order_driver_exclusions')->where('order_id', $order->id)->count());
    }

    // J. Driver OFF -> ON hook (real HTTP endpoint)

    public function test_driver_off_to_on_wakes_city_searches_immediately(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator()->tick($order); // slot 0 attempted, nobody
        $driver = $this->createDriver(0.5, ['is_available' => 0]);

        $this->at(5);
        $this->withHeader('Authorization', 'Bearer ' . $this->token($driver))
            ->postJson('/api/driver-availability', ['is_available' => true])
            ->assertOk()->assertExactJson(['is_available' => true]);

        $this->assertSame($driver->id, (int) $this->row($order)->delivery_man_id, 'Woken immediately, same slot.');
    }

    public function test_driver_on_to_on_does_not_wake(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator()->tick($order);
        $driver = $this->createDriver(9.0, ['is_available' => 1]);

        $this->at(5);
        $this->withHeader('Authorization', 'Bearer ' . $this->token($driver))
            ->postJson('/api/driver-availability', ['is_available' => true])->assertOk();

        $this->assertSame(1, (int) $this->row($order)->search_retry_count, 'No transition: no wake.');
    }

    public function test_driver_on_wakes_neither_other_city_nor_paused(): void
    {
        $this->at(0);
        $other = $this->createOrder(['city_id' => self::OTHER_CITY]);
        $this->orchestrator()->tick($other);
        $paused = $this->createOrder($this->frozenSearch('paused'));
        $driver = $this->createDriver(0.5, ['is_available' => 0]);
        $pausedBefore = (array) $this->row($paused);

        $this->at(5);
        $this->withHeader('Authorization', 'Bearer ' . $this->token($driver))
            ->postJson('/api/driver-availability', ['is_available' => true])->assertOk();

        $this->assertSame(1, (int) $this->row($other)->search_retry_count, 'Other city untouched.');
        $this->assertEquals($pausedBefore, (array) $this->row($paused), 'Paused untouched.');
    }

    public function test_driver_on_with_stale_gps_is_simply_not_selected(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator()->tick($order);
        $driver = $this->createDriver(0.5, ['is_available' => 0]);

        $this->at(5);
        DB::table('users')->where('id', $driver->id)->update(['last_location_update_at' => '2026-10-01 11:00:00']);
        $this->withHeader('Authorization', 'Bearer ' . $this->token($driver))
            ->postJson('/api/driver-availability', ['is_available' => true])->assertOk();

        $this->assertNull($this->row($order)->delivery_man_id, '3G/3C gates stay authoritative.');
        $this->assertSame(2, (int) $this->row($order)->search_retry_count, 'Woken (attempt made), nobody eligible.');
    }

    public function test_wake_failure_never_changes_the_availability_response(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator()->tick($order);
        $driver = $this->createDriver(0.5, ['is_available' => 0]);
        DB::table('app_settings')->update(['auto_assign_retry_interval_seconds' => 0]); // V2 config broken

        $this->withHeader('Authorization', 'Bearer ' . $this->token($driver))
            ->postJson('/api/driver-availability', ['is_available' => true])
            ->assertOk()->assertExactJson(['is_available' => true]);
        $this->assertSame(1, (int) DB::table('users')->where('id', $driver->id)->value('is_available'));
    }

    // B. Lock

    public function test_runner_skips_while_another_holds_the_lock_and_lock_expires_after_crash(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator()->tick($order);

        $crashed = Cache::lock(AutoAssignV2Runtime::LOCK_NAME, AutoAssignV2Runtime::LOCK_SECONDS);
        $this->assertTrue($crashed->get()); // a runner that crashed without releasing

        $this->at(60);
        $this->assertNull($this->runtime()->run(1, 0.0), 'Lock held: skipped.');
        $this->assertSame(0, Artisan::call('veloxi:auto-assign-v2-run', ['--passes' => 1, '--interval' => 0]));
        $this->assertStringContainsString('skipped', Artisan::output());

        $this->at(AutoAssignV2Runtime::LOCK_SECONDS + 1); // lock expired
        $this->assertNotNull($this->runtime()->run(1, 0.0));
        $this->assertSame(2, (int) $this->row($order)->search_retry_count);

        $this->assertTrue(Cache::lock(AutoAssignV2Runtime::LOCK_NAME, 5)->get(), 'Released at the end of a normal run.');
    }

    // Runtime entry points / no queue

    public function test_runtime_entry_points_are_exactly_the_three_hooks_and_no_queue(): void
    {
        $family = array_map('realpath', array_merge(glob(app_path('Services/AutoAssignV2*.php')), [app_path('Services/AutoAssignEngineV2.php')]));
        $entryPoints = [];
        $engineReferences = [];

        foreach ([app_path(), base_path('routes'), resource_path()] as $root) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php' || in_array($file->getRealPath(), $family, true)) {
                    continue;
                }
                $content = file_get_contents($file->getPathname());
                if (str_contains($content, 'AutoAssignV2Runtime')) {
                    $entryPoints[] = str_replace(base_path() . '/', '', $file->getRealPath());
                }
                if (preg_match('/AutoAssignEngineV2|AutoAssignV2SearchOrchestrator|proposeAssignment|refuseProposal|expireProposal|acceptProposal/', $content)) {
                    $engineReferences[] = $file->getPathname();
                }
            }
        }
        sort($entryPoints);

        $this->assertSame([
            'app/Console/Commands/AutoAssignV2RunCommand.php',
            'app/Http/Controllers/API/DriverAvailabilityController.php',
            'app/Http/Controllers/OrderController.php',
        ], $entryPoints);
        $this->assertSame([], $engineReferences, 'Only the V2 runtime talks to the engine/orchestrator.');
        $this->assertSame('sync', config('queue.default'));
        $this->assertDirectoryDoesNotExist(app_path('Jobs'));
        $this->assertSame(0, DB::table('jobs')->count());
    }

    // L. Real concurrency (child process runs the REAL runtime code)

    /**
     * Child runs $op with $args while a SLEEP trigger on the order UPDATE keeps the order lock; the
     * parent runs $parentCall concurrently. Asserts real overlap (child finished after parent start).
     */
    private function race(string $op, array $args, Order $order, callable $parentCall): array
    {
        DB::unprepared('DROP TRIGGER IF EXISTS ' . self::SLOW_TRIGGER);
        DB::unprepared('CREATE TRIGGER ' . self::SLOW_TRIGGER . ' BEFORE UPDATE ON orders FOR EACH ROW BEGIN '
            . sprintf('IF NEW.id = %d THEN DO SLEEP(1.2); END IF;', $order->id) . ' END');

        $base = base_path();
        $code = <<<'PHP'
require getenv('V2T_BASE') . '/vendor/autoload.php';
$app = require getenv('V2T_BASE') . '/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.localtest');
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'veloxi_local_test') { exit(3); }
$args = json_decode(getenv('V2T_ARGS'), true);
$runtime = new App\Services\AutoAssignV2Runtime();
fwrite(STDOUT, "STARTING\n");
fflush(STDOUT);
switch (getenv('V2T_OP')) {
    case 'command':
        $result = 'exit_' . Illuminate\Support\Facades\Artisan::call('veloxi:auto-assign-v2-run', ['--passes' => 1, '--interval' => 0]);
        break;
    case 'scan':
        $result = json_encode($runtime->scanOnce());
        break;
    case 'refuse':
        $result = $runtime->onDriverRefusal(App\Models\Order::findOrFail($args['order']), App\Models\User::findOrFail($args['driver']))->value;
        break;
    default:
        $result = 'woken_' . $runtime->onDriverBecameAvailable(App\Models\User::findOrFail($args['driver']));
}
fwrite(STDOUT, 'RESULT:' . str_replace(["\n", ' '], '', $result) . "\nDONE_AT:" . sprintf('%.6F', microtime(true)) . "\n");
PHP;
        $env = array_merge(getenv(), ['V2T_BASE' => $base, 'V2T_OP' => $op, 'V2T_ARGS' => json_encode($args)]);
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
        $this->assertSame(1, preg_match('/RESULT:(\S+)\s+DONE_AT:([0-9.]+)/', $out, $m), $out);
        $this->assertGreaterThan($started, (float) $m[2], 'No real overlap between child and parent.');

        return [$m[1], $parentResult];
    }

    /** Exactly one active proposal, to one of $allowed, and only that Driver got a new proposal. */
    private function assertSingleActiveProposal(Order $order, array $allowed, array $watched, array $assignedBefore): void
    {
        try {
            $this->assertSingleActiveProposalUnsafe($order, $allowed, $watched, $assignedBefore);
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            // Capture the full state BEFORE tearDown cleans the fixtures, then fail with its path.
            $engine = new AutoAssignEngineV2();
            $drivers = [];
            foreach ($watched as $driver) {
                $u = DB::table('users')->where('id', $driver->id)->first();
                $drivers[$driver->id] = ['row' => $u, 'active_orders' => $engine->activeOrderCount($driver->id),
                    'gate_now' => $engine->passesAvailabilityCapacityAndGpsGate(User::find($driver->id))];
            }
            $path = sys_get_temp_dir() . '/veloxi-3l-failure-' . uniqid() . '.json';
            file_put_contents($path, json_encode(['now' => Carbon::now()->format('Y-m-d H:i:s.u'), 'order' => $this->row($order),
                'exclusions' => DB::table('order_driver_exclusions')->where('order_id', $order->id)->get(),
                'drivers' => $drivers, 'last_assigned_before' => $assignedBefore], JSON_PRETTY_PRINT));
            $this->fail($e->getMessage() . "\nState captured: {$path}");
        }
    }

    private function assertSingleActiveProposalUnsafe(Order $order, array $allowed, array $watched, array $assignedBefore): void
    {
        $row = $this->row($order);
        $this->assertSame('courier_assigned', $row->status);
        $this->assertContains((int) $row->delivery_man_id, array_map(fn (User $u) => $u->id, $allowed));
        $newlyProposed = 0;
        foreach ($watched as $driver) {
            $now = DB::table('users')->where('id', $driver->id)->value('last_assigned_at');
            if ($now !== $assignedBefore[$driver->id]) {
                $newlyProposed++;
            }
        }
        $this->assertSame(1, $newlyProposed, 'Exactly one Driver received a new proposal.');
        $this->assertLessThanOrEqual(5, (new AutoAssignEngineV2())->activeOrderCount((int) $row->delivery_man_id));
    }

    private function lastAssigned(array $drivers): array
    {
        $map = [];
        foreach ($drivers as $driver) {
            $map[$driver->id] = DB::table('users')->where('id', $driver->id)->value('last_assigned_at');
        }

        return $map;
    }

    public function test_two_concurrent_runners_second_is_skipped(): void
    {
        $a = $this->createDriver(0.5);
        $order = $this->createOrder($this->runningSearch());
        $before = $this->lastAssigned([$a]);

        [$child, $parent] = $this->race('command', [], $order, fn () => (new AutoAssignV2Runtime())->run(1, 0.0));

        $this->assertSame('exit_0', $child);
        $this->assertNull($parent, 'Lock held by the other runner: skipped.');
        $this->assertSingleActiveProposal($order, [$a], [$a], $before);
        $this->assertSame(2, (int) $this->row($order)->search_retry_count);
    }

    public function test_runner_and_refusal_concurrently_never_repropose_the_refusing_driver(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $c = $this->createDriver(1.2);
        $order = $this->createOrder($this->runningSearch());
        (new AutoAssignEngineV2())->proposeAssignment($order, 2.0);
        $this->assertSame($a->id, (int) $this->row($order)->delivery_man_id);
        $before = $this->lastAssigned([$a, $b, $c]);

        [$child, $parent] = $this->race('refuse', ['order' => $order->id, 'driver' => $a->id], $order,
            fn () => (new AutoAssignV2Runtime())->scanOnce());

        $this->assertSame(Release::ReleasedRefused->value, $child);
        $this->assertSingleActiveProposal($order, [$b, $c], [$a, $b, $c], $before);
        $this->assertSame([$a->id], (new AutoAssignEngineV2())->excludedDriverIds($order));
    }

    public function test_runner_and_driver_on_concurrently_single_proposal(): void
    {
        $b = $this->createDriver(0.5, ['is_available' => 0]);
        $order = $this->createOrder($this->runningSearch());
        $before = $this->lastAssigned([$b]);

        [$child, $parent] = $this->race('scan', [], $order, function () use ($b) {
            DB::table('users')->where('id', $b->id)->update(['is_available' => 1]);

            return (new AutoAssignV2Runtime())->onDriverBecameAvailable(User::findOrFail($b->id));
        });

        $this->assertSingleActiveProposal($order, [$b], [$b], $before);
    }

    public function test_refusal_and_driver_on_concurrently_on_same_order(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $c = $this->createDriver(0.8, ['is_available' => 0]);
        $order = $this->createOrder($this->runningSearch());
        (new AutoAssignEngineV2())->proposeAssignment($order, 2.0);
        $before = $this->lastAssigned([$a, $b, $c]);

        // Real competition: wait until the refusal (exclusion + release) is COMMITTED, then wake while
        // the child's immediate retry is still running (its reservation/proposal UPDATEs sleep). A wake
        // issued before that commit sees 'courier_assigned' and wakes nothing (no competition).
        [$child, $parent] = $this->race('refuse', ['order' => $order->id, 'driver' => $a->id], $order, function () use ($c, $order) {
            $deadline = microtime(true) + 10;
            while (microtime(true) < $deadline && !DB::table('order_driver_exclusions')->where('order_id', $order->id)->exists()) {
                usleep(5000);
            }
            DB::table('users')->where('id', $c->id)->update(['is_available' => 1]);

            return (new AutoAssignV2Runtime())->onDriverBecameAvailable(User::findOrFail($c->id));
        });

        $this->assertSame(Release::ReleasedRefused->value, $child);
        $this->assertSame(1, $parent, 'The Driver ON wake really competed with the post-refusal retry.');
        $this->assertSingleActiveProposal($order, [$b, $c], [$a, $b, $c], $before);
        $this->assertNotSame($a->id, (int) $this->row($order)->delivery_man_id);
        // 1 initial + child's immediate retry (+ the wake's attempt if it got the lock before the proposal).
        $this->assertContains((int) $this->row($order)->search_retry_count, [2, 3]);
    }

    public function test_expired_proposal_during_runner_pass(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->createOrder(array_merge($this->runningSearch('searching', 200, 120), [
            'status' => 'courier_assigned', 'delivery_man_id' => $a->id,
            'assignment_proposed_at' => Carbon::now()->subSeconds(90)->format('Y-m-d H:i:s'),
        ]));
        $before = $this->lastAssigned([$a, $b]);

        // Child: runner pass expires A and retries; parent: A's late refusal at the same time.
        [$child, $parent] = $this->race('scan', [], $order, fn () => (new AutoAssignV2Runtime())->onDriverRefusal(Order::findOrFail($order->id), $a));

        $this->assertSame('expired', DB::table('order_driver_exclusions')->where('order_id', $order->id)->where('delivery_man_id', $a->id)->value('reason'));
        $this->assertSingleActiveProposal($order, [$b], [$a, $b], $before);
    }
}
