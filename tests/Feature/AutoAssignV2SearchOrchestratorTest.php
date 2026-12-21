<?php

namespace Tests\Feature;

use App\Exceptions\AutoAssignV2ConfigurationException;
use App\Models\Order;
use App\Models\User;
use App\Services\AutoAssignEngineV2;
use App\Services\AutoAssignV2AcceptanceResult as Accept;
use App\Services\AutoAssignV2ContinueResult as Cont;
use App\Services\AutoAssignV2ReleaseResult as Release;
use App\Services\AutoAssignV2SearchOrchestrator;
use App\Services\AutoAssignV2SearchTickResult as Tick;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Auto-Assign V2 — Phase 3K: deterministic search orchestrator (tick, 15 min pause, Continue).
 *
 * Runs ONLY against veloxi_local_test, without DatabaseTransactions (engine and orchestrator own
 * their transactions; races need committed data). Fixtures in a dedicated city, deleted in
 * tearDown(); temporary SLEEP trigger dropped; app_settings restored.
 *
 * Time tests freeze the clock (Carbon::setTestNow) and refresh the fixture Drivers' GPS at each
 * step (simulated heartbeat). Race tests use the real clock and a child PHP process running the
 * REAL orchestrator while a temporary trigger (SLEEP on the order UPDATE) keeps its row lock.
 */
class AutoAssignV2SearchOrchestratorTest extends TestCase
{
    private const CITY = 990501;

    private const PICKUP_LAT = 48.9;

    private const PICKUP_LNG = 2.4;

    private const T0 = '2026-10-01 12:00:00';

    private const SLOW_TRIGGER = 'v2t_orch_orders_slow';

    private AutoAssignEngineV2 $engine;

    private AutoAssignV2SearchOrchestrator $orchestrator;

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
        $this->orchestrator = new AutoAssignV2SearchOrchestrator($this->engine);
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
        Carbon::setTestNow();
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

    // Fixtures / clock

    /** Freeze the clock at T0 + $seconds (fractional allowed) and refresh fixture Drivers' GPS. */
    private function at(float $seconds): Carbon
    {
        $now = Carbon::parse(self::T0)->addMicroseconds((int) round($seconds * 1000000));
        Carbon::setTestNow($now);
        if ($this->driverIds !== []) {
            DB::table('users')->whereIn('id', $this->driverIds)->update(['last_location_update_at' => $now->format('Y-m-d H:i:s')]);
        }

        return $now;
    }

    private function createDriver(float $km, array $overrides = []): User
    {
        $suffix = uniqid('orch_', true);
        $now = Carbon::now();

        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Orchestrator V2 test driver',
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

    private function row(Order $order): object
    {
        return DB::table('orders')->where('id', $order->id)->first();
    }

    private function exclusionReasons(Order $order): array
    {
        return DB::table('order_driver_exclusions')->where('order_id', $order->id)
            ->orderBy('delivery_man_id')->pluck('reason', 'delivery_man_id')->map(fn ($r) => $r)->all();
    }

    // Radius (deterministic from time)

    public static function radius_times(): array
    {
        return [
            'T0' => [0, 2.0], 'T+29.999' => [29.999, 2.0], 'T+30' => [30, 3.0], 'T+59.999' => [59.999, 3.0],
            'T+60' => [60, 4.0], 'T+72 (late worker)' => [72, 4.0], 'T+90' => [90, 5.0], 'T+120' => [120, 6.0],
            'T+150' => [150, 7.0], 'T+180' => [180, 7.0], 'T+900' => [900, 7.0], 'T+3 h' => [10800, 7.0],
        ];
    }

    /** @dataProvider radius_times */
    public function test_radius_is_deterministic_from_elapsed_time(float $seconds, float $expected): void
    {
        $t0 = Carbon::parse(self::T0);

        $this->assertSame($expected, $this->orchestrator->radiusKmAt($t0, $t0->copy()->addMicroseconds((int) round($seconds * 1000000))));
    }

    public function test_radius_used_by_attempts_widens_with_time(): void
    {
        $this->at(0);
        $far = $this->createDriver(3.5);
        $order = $this->createOrder();

        $this->assertSame(Tick::NoCandidate, $this->orchestrator->tick($order));   // 2 km
        $this->assertEquals(2.0, $this->row($order)->search_radius_current);
        $this->at(30);
        $this->assertSame(Tick::NoCandidate, $this->orchestrator->tick($order));   // 3 km
        $this->at(60);
        $this->assertSame(Tick::Proposed, $this->orchestrator->tick($order));      // 4 km
        $this->assertEquals(4.0, $this->row($order)->search_radius_current);
        $this->assertSame($far->id, (int) $this->row($order)->delivery_man_id);
        $this->assertSame(3, (int) $this->row($order)->search_retry_count);
    }

    public function test_late_worker_does_not_slow_the_widening(): void
    {
        $this->at(0);
        $this->createDriver(3.8);
        $order = $this->createOrder();

        $this->assertSame(Tick::NoCandidate, $this->orchestrator->tick($order));
        $this->at(72); // missed slots 1 and part of 2
        $this->assertSame(Tick::Proposed, $this->orchestrator->tick($order));
        $this->assertEquals(4.0, $this->row($order)->search_radius_current);
        $this->assertSame(2, (int) $this->row($order)->search_retry_count);
    }

    // Start / cadence

    public function test_first_tick_starts_the_search_idempotently(): void
    {
        $now = $this->at(0);
        $order = $this->createOrder();

        $this->assertSame(Tick::NoCandidate, $this->orchestrator->tick($order));
        $row = $this->row($order);
        $this->assertSame($now->format('Y-m-d H:i:s'), $row->search_started_at);
        $this->assertSame($row->search_started_at, $row->search_window_started_at);
        $this->assertSame('searching', $row->search_status);
        $this->assertSame(1, (int) $row->search_retry_count);

        $this->at(10);
        $this->assertSame(Tick::NotDue, $this->orchestrator->tick($order));
        $this->assertSame($now->format('Y-m-d H:i:s'), $this->row($order)->search_started_at, 'Never restarted.');
    }

    public function test_one_attempt_per_30s_slot(): void
    {
        $this->at(0);
        $order = $this->createOrder();

        $this->assertSame(Tick::NoCandidate, $this->orchestrator->tick($order));
        foreach ([1, 10, 29.999] as $s) {
            $this->at($s);
            $this->assertSame(Tick::NotDue, $this->orchestrator->tick($order), "T+{$s}");
        }
        $this->at(30);
        $this->assertSame(Tick::NoCandidate, $this->orchestrator->tick($order));
        $this->at(45);
        $this->assertSame(Tick::NotDue, $this->orchestrator->tick($order));
        $this->assertSame(2, (int) $this->row($order)->search_retry_count);
    }

    public function test_event_attempts_immediately_and_marks_the_slot(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator->tick($order);

        $this->at(5);
        $driver = $this->createDriver(1.0); // "Driver becomes available"
        $this->assertSame(Tick::Proposed, $this->orchestrator->tick($order, true));
        $this->assertSame($driver->id, (int) $this->row($order)->delivery_man_id);
        $this->assertEquals(2.0, $this->row($order)->search_radius_current, 'Radius of the elapsed time, no reset.');
    }

    public function test_event_during_slot_then_periodic_tick_is_not_due(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator->tick($order);
        $this->at(31);
        $this->assertSame(Tick::NoCandidate, $this->orchestrator->tick($order, true));
        $this->at(40);
        $this->assertSame(Tick::NotDue, $this->orchestrator->tick($order));
        $this->assertSame(2, (int) $this->row($order)->search_retry_count);
    }

    // Pending proposal / expiration / refusal

    public function test_pending_proposal_waits_and_never_proposes_another_driver(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $this->createDriver(1.0);
        $order = $this->createOrder();
        $this->assertSame(Tick::Proposed, $this->orchestrator->tick($order));

        foreach ([10, 30, 61] as $s) {
            $this->at($s);
            $this->assertSame(Tick::Waiting, $this->orchestrator->tick($order, true), "T+{$s}");
            $this->assertSame($a->id, (int) $this->row($order)->delivery_man_id);
        }
        $this->assertSame(1, (int) $this->row($order)->search_retry_count);
    }

    public function test_expired_proposal_is_released_then_retried_immediately(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->createOrder();
        $this->orchestrator->tick($order);

        $this->at(61.001); // S + 60 + 1 s margin exceeded (3I rule)
        $this->assertSame(Tick::Proposed, $this->orchestrator->tick($order));

        $this->assertSame([$a->id => 'expired'], $this->exclusionReasons($order));
        $this->assertSame($b->id, (int) $this->row($order)->delivery_man_id);
        $this->assertEquals(4.0, $this->row($order)->search_radius_current);
    }

    public function test_refusal_then_immediate_retry_keeps_radius_and_exclusions(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->createOrder();
        $this->orchestrator->tick($order);

        $this->at(5);
        $this->assertSame(Release::ReleasedRefused, $this->engine->refuseProposal($order, $a));
        $this->assertSame(Tick::Proposed, $this->orchestrator->tick($order, true), 'Immediate retry, same slot.');
        $this->assertSame($b->id, (int) $this->row($order)->delivery_man_id);
        $this->assertSame(self::T0, $this->row($order)->search_started_at, 'search_started_at kept.');
        $this->assertSame([$a->id => 'refused'], $this->exclusionReasons($order));
    }

    public function test_accepted_order_ends_the_search(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $order = $this->createOrder();
        $this->orchestrator->tick($order);
        $this->at(10);
        $this->assertSame(Accept::Accepted, $this->engine->acceptProposal($order, $a));

        $before = (array) $this->row($order);
        $this->assertSame(Tick::NotEligible, $this->orchestrator->tick($order, true));
        $this->assertEquals($before, (array) $this->row($order));
    }

    // 15 min windows / pause

    public function test_pause_at_end_of_active_window(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator->tick($order);

        $this->at(899.999);
        $this->assertSame(Tick::NoCandidate, $this->orchestrator->tick($order));
        $this->createDriver(0.5); // available, but the window is over
        $this->at(900);
        $this->assertSame(Tick::Paused, $this->orchestrator->tick($order, true));
        $this->assertSame('paused', $this->row($order)->search_status);
        $this->assertNull($this->row($order)->delivery_man_id);
        $this->assertSame('create', $this->row($order)->status, 'orders.status untouched by the pause.');

        $this->at(960);
        $this->assertSame(Tick::Paused, $this->orchestrator->tick($order, true));
        $this->assertNull($this->row($order)->delivery_man_id);
    }

    public function test_pending_proposal_at_threshold_is_kept_then_accepted(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator->tick($order);
        $this->at(885);
        $a = $this->createDriver(0.5);
        $this->assertSame(Tick::Proposed, $this->orchestrator->tick($order, true));

        $this->at(900);
        $this->assertSame(Tick::Waiting, $this->orchestrator->tick($order));
        $this->assertSame($a->id, (int) $this->row($order)->delivery_man_id, 'Not cancelled by the threshold.');
        $this->at(910);
        $this->assertSame(Accept::Accepted, $this->engine->acceptProposal($order, $a));
        $this->assertSame('active', $this->row($order)->status);
    }

    public function test_refusal_after_threshold_pauses_before_any_new_driver(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator->tick($order);
        $this->at(885);
        $a = $this->createDriver(0.5);
        $this->createDriver(1.0);
        $this->orchestrator->tick($order, true);

        $this->at(905);
        $this->assertSame(Release::ReleasedRefused, $this->engine->refuseProposal($order, $a));
        $this->assertSame(Tick::Paused, $this->orchestrator->tick($order, true));
        $this->assertNull($this->row($order)->delivery_man_id, 'No retry to B before the client decides.');
        $this->assertSame('paused', $this->row($order)->search_status);
    }

    public function test_expiration_after_threshold_pauses_before_any_new_driver(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator->tick($order);
        $this->at(885);
        $a = $this->createDriver(0.5);
        $this->createDriver(1.0);
        $this->orchestrator->tick($order, true);

        $this->at(950); // 885 + 61 < 950: expired, and past the 900 s threshold
        $this->assertSame(Tick::Paused, $this->orchestrator->tick($order));
        $this->assertSame([$a->id => 'expired'], $this->exclusionReasons($order));
        $this->assertNull($this->row($order)->delivery_man_id);
        $this->assertSame('paused', $this->row($order)->search_status);
    }

    // Continue

    public function test_continue_after_30_min_pause_opens_a_full_new_window(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $order = $this->createOrder();
        $this->orchestrator->tick($order);
        $this->at(10);
        $this->engine->refuseProposal($order, $a);           // A excluded for the whole order life
        $this->at(900);
        $this->assertSame(Tick::Paused, $this->orchestrator->tick($order, true));

        $continueAt = $this->at(900 + 1800);                 // client answers 30 min later
        $this->assertSame(Cont::Resumed, $this->orchestrator->continueSearch($order));
        $row = $this->row($order);
        $this->assertSame('searching', $row->search_status);
        $this->assertSame(self::T0, $row->search_started_at, 'Same search.');
        $this->assertSame($continueAt->format('Y-m-d H:i:s'), $row->search_window_started_at);
        $this->assertEquals(7.0, $row->search_radius_current, 'Radius already reached is kept (7 km).');
        $this->assertNull($row->delivery_man_id, 'A still excluded after Continue.');
        $this->assertSame([$a->id => 'refused'], $this->exclusionReasons($order));

        // Paused time does not consume the new window: pause again only 15 min after Continue.
        $this->at(900 + 1800 + 899);
        $this->assertSame(Tick::NoCandidate, $this->orchestrator->tick($order));
        $this->at(900 + 1800 + 900);
        $this->assertSame(Tick::Paused, $this->orchestrator->tick($order));
    }

    public function test_continue_proposes_immediately_to_a_new_driver(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $this->orchestrator->tick($order);
        $this->at(900);
        $this->orchestrator->tick($order);
        $this->at(1000);
        $b = $this->createDriver(6.5); // inside 7 km

        $this->assertSame(Cont::Resumed, $this->orchestrator->continueSearch($order));
        $this->assertSame($b->id, (int) $this->row($order)->delivery_man_id);
    }

    public function test_continue_requires_a_paused_search(): void
    {
        $this->at(0);
        $order = $this->createOrder();
        $before = (array) $this->row($order);
        $this->assertSame(Cont::NotEligible, $this->orchestrator->continueSearch($order), 'No search yet.');
        $this->assertEquals($before, (array) $this->row($order));

        $this->orchestrator->tick($order);
        $this->assertSame(Cont::NotPaused, $this->orchestrator->continueSearch($order));

        $active = $this->createOrder(['status' => 'active', 'search_status' => 'paused', 'search_started_at' => self::T0]);
        $this->assertSame(Cont::NotEligible, $this->orchestrator->continueSearch($active));
    }

    // Eligibility / guards / config

    public static function non_searchable_statuses(): array
    {
        $statuses = ['draft', 'pending', 'active', 'courier_picked_up', 'completed', 'cancelled', 'delayed', 'failed'];

        return array_combine($statuses, array_map(fn ($s) => [$s], $statuses));
    }

    /** @dataProvider non_searchable_statuses */
    public function test_non_searchable_order_is_untouched(string $status): void
    {
        $this->at(0);
        $this->createDriver(0.5);
        $order = $this->createOrder(['status' => $status]);
        $before = (array) $this->row($order);

        $this->assertSame(Tick::NotEligible, $this->orchestrator->tick($order, true));
        $this->assertEquals($before, (array) $this->row($order));
    }

    public function test_legacy_proposal_is_untouched(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $order = $this->createOrder(['status' => 'courier_assigned', 'delivery_man_id' => $a->id]);
        $before = (array) $this->row($order);

        $this->assertSame(Tick::NotEligible, $this->orchestrator->tick($order, true));
        $this->assertEquals($before, (array) $this->row($order));
    }

    public function test_legacy_cancelled_ids_are_ignored(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $order = $this->createOrder(['cancelled_delivery_man_ids' => json_encode([$a->id])]);

        $this->assertSame(Tick::Proposed, $this->orchestrator->tick($order));
        $this->assertSame($a->id, (int) $this->row($order)->delivery_man_id);
    }

    public static function invalid_settings(): array
    {
        return [
            'interval 0' => [['auto_assign_retry_interval_seconds' => 0]],
            'window 0' => [['max_initial_search_duration_minutes' => 0]],
            'initial 0' => [['initial_search_radius_km' => 0]],
            'max < initial' => [['max_search_radius_km' => 1]],
        ];
    }

    /** @dataProvider invalid_settings */
    public function test_invalid_settings_fail_closed_without_write(array $change): void
    {
        $this->at(0);
        $order = $this->createOrder();
        DB::table('app_settings')->update($change);
        $before = (array) $this->row($order);

        try {
            $this->orchestrator->tick($order);
            $this->fail('Expected configuration exception.');
        } catch (AutoAssignV2ConfigurationException $e) {
        }
        $this->assertEquals($before, (array) $this->row($order));
    }

    public function test_guards_and_hidden_fields(): void
    {
        $this->at(0);
        $order = $this->createOrder();

        DB::beginTransaction();
        try {
            $this->orchestrator->tick($order);
            $this->fail('Expected LogicException.');
        } catch (LogicException $e) {
        } finally {
            DB::rollBack();
        }

        try {
            $this->orchestrator->tick(new Order());
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
        }

        $this->orchestrator->tick($order);
        $array = Order::findOrFail($order->id)->toArray();
        foreach (['search_last_attempt_at', 'search_window_started_at', 'search_status', 'search_started_at'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $array);
        }
        $this->assertNotContains('search_last_attempt_at', (new Order())->getFillable());
        $this->assertNotContains('search_window_started_at', (new Order())->getFillable());
    }

    public function test_no_history_notification_or_job(): void
    {
        $this->at(0);
        $this->createDriver(0.5);
        $order = $this->createOrder();
        $histories = DB::table('order_histories')->count();
        $notifications = DB::table('notifications')->count();

        $this->assertSame(Tick::Proposed, $this->orchestrator->tick($order));

        $this->assertSame($histories, DB::table('order_histories')->count());
        $this->assertSame($notifications, DB::table('notifications')->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_orchestrator_has_no_runtime_caller(): void
    {
        $own = array_map('realpath', array_merge(glob(app_path('Services/AutoAssignV2*.php')), [app_path('Services/AutoAssignEngineV2.php')]));
        $callers = [];

        foreach ([app_path(), base_path('routes'), resource_path()] as $root) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php' || in_array($file->getRealPath(), $own, true)) {
                    continue;
                }
                if (preg_match('/AutoAssignV2SearchOrchestrator|continueSearch|AutoAssignEngineV2/', file_get_contents($file->getPathname()))) {
                    $callers[] = $file->getPathname();
                }
            }
        }

        $this->assertSame([], $callers);
    }

    // Real concurrency (child process runs the REAL orchestrator, real clock)

    /**
     * Child runs $op ('tick'|'event'|'continue') on $order while a SLEEP trigger on the order UPDATE
     * keeps the order lock; the parent runs $parentCall concurrently. Returns [childResult,
     * parentResult]; asserts the child finished after the parent call started (real overlap).
     */
    private function race(string $op, Order $order, callable $parentCall): array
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
$orchestrator = new App\Services\AutoAssignV2SearchOrchestrator();
$order = App\Models\Order::findOrFail((int) getenv('V2T_ORDER'));
fwrite(STDOUT, "STARTING\n");
fflush(STDOUT);
$op = getenv('V2T_OP');
$result = $op === 'continue' ? $orchestrator->continueSearch($order) : $orchestrator->tick($order, $op === 'event');
fwrite(STDOUT, 'RESULT:' . $result->value . "\nDONE_AT:" . sprintf('%.6F', microtime(true)) . "\n");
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

    private function assertSingleProposal(Order $order, array $drivers): void
    {
        $row = $this->row($order);
        $this->assertSame('courier_assigned', $row->status);
        $proposedTo = 0;
        foreach ($drivers as $driver) {
            if (DB::table('users')->where('id', $driver->id)->value('last_assigned_at') !== null) {
                $proposedTo++;
            }
        }
        $this->assertSame(1, $proposedTo, 'Exactly one Driver ever received this order.');
    }

    public function test_two_concurrent_ticks_single_attempt_and_single_proposal(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->createOrder();

        [$child, $parent] = $this->race('tick', $order, fn () => $this->orchestrator->tick($order));

        $this->assertSame('proposed', $child);
        $this->assertSame(Tick::NotDue, $parent, 'Same slot already attempted by the concurrent tick.');
        $this->assertSame(1, (int) $this->row($order)->search_retry_count);
        $this->assertSingleProposal($order, [$a, $b]);
    }

    public function test_two_concurrent_ticks_on_running_search_reserve_the_slot_once(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        // Running search: slot 0 attempted 40 s ago, now in slot 1 -> exactly one attempt is due.
        $order = $this->createOrder([
            'search_started_at' => Carbon::now()->subSeconds(45)->format('Y-m-d H:i:s'),
            'search_window_started_at' => Carbon::now()->subSeconds(45)->format('Y-m-d H:i:s'),
            'search_status' => 'searching',
            'search_last_attempt_at' => Carbon::now()->subSeconds(44)->format('Y-m-d H:i:s'),
            'search_retry_count' => 1,
        ]);

        [$child, $parent] = $this->race('tick', $order, fn () => $this->orchestrator->tick($order));

        $this->assertSame('proposed', $child);
        $this->assertSame(Tick::NotDue, $parent, 'Slot 1 already reserved by the concurrent tick.');
        $this->assertSame(2, (int) $this->row($order)->search_retry_count);
        $this->assertSingleProposal($order, [$a, $b]);
    }

    public function test_concurrent_tick_and_event_single_proposal(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->createOrder();

        [$child, $parent] = $this->race('tick', $order, fn () => $this->orchestrator->tick($order, true));

        $results = [$child, $parent->value];
        $this->assertSame(1, count(array_keys($results, 'proposed', true)), implode(',', $results));
        $this->assertSingleProposal($order, [$a, $b]);
    }

    public function test_two_concurrent_events_single_proposal(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->createOrder();

        [$child, $parent] = $this->race('event', $order, fn () => $this->orchestrator->tick($order, true));

        $results = [$child, $parent->value];
        $this->assertSame(1, count(array_keys($results, 'proposed', true)), implode(',', $results));
        $this->assertSingleProposal($order, [$a, $b]);
    }

    public function test_threshold_pause_with_concurrent_tick_never_proposes(): void
    {
        $this->createDriver(0.5);
        $order = $this->createOrder([
            'search_started_at' => Carbon::now()->subMinutes(20)->format('Y-m-d H:i:s'),
            'search_window_started_at' => Carbon::now()->subSeconds(901)->format('Y-m-d H:i:s'),
            'search_status' => 'searching',
            'search_last_attempt_at' => Carbon::now()->subSeconds(40)->format('Y-m-d H:i:s'),
        ]);

        [$child, $parent] = $this->race('tick', $order, fn () => $this->orchestrator->tick($order, true));

        $this->assertSame('paused', $child);
        $this->assertSame(Tick::Paused, $parent);
        $this->assertSame('paused', $this->row($order)->search_status);
        $this->assertNull($this->row($order)->delivery_man_id);
    }

    public function test_concurrent_continue_and_tick_single_proposal(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->createOrder([
            'search_started_at' => Carbon::now()->subMinutes(40)->format('Y-m-d H:i:s'),
            'search_window_started_at' => Carbon::now()->subMinutes(40)->format('Y-m-d H:i:s'),
            'search_status' => 'paused',
            'search_last_attempt_at' => Carbon::now()->subMinutes(26)->format('Y-m-d H:i:s'),
        ]);

        [$child, $parent] = $this->race('continue', $order, fn () => $this->orchestrator->tick($order));

        $this->assertSame('resumed', $child);
        $this->assertSingleProposal($order, [$a, $b]);
        $this->assertSame('searching', $this->row($order)->search_status);
    }

    public function test_two_concurrent_continues_resume_once(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->createOrder([
            'search_started_at' => Carbon::now()->subMinutes(40)->format('Y-m-d H:i:s'),
            'search_window_started_at' => Carbon::now()->subMinutes(40)->format('Y-m-d H:i:s'),
            'search_status' => 'paused',
            'search_last_attempt_at' => Carbon::now()->subMinutes(26)->format('Y-m-d H:i:s'),
        ]);

        [$child, $parent] = $this->race('continue', $order, fn () => $this->orchestrator->continueSearch($order));

        $this->assertSame('resumed', $child);
        $this->assertSame(Cont::NotPaused, $parent, 'Only one logical resume.');
        $this->assertSingleProposal($order, [$a, $b]);
    }
}
