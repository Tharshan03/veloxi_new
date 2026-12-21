<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\AutoAssignEngineV2;
use App\Services\AutoAssignV2Runtime;
use App\Services\AutoAssignV2SearchOrchestrator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Auto-Assign V2 — Phase 3M: V2 acceptance through POST /api/order-update/{id} (status=active).
 *
 * Runs ONLY against veloxi_local_test, without DatabaseTransactions (engine/hook own their
 * transactions; races need committed data). Fixtures in a dedicated city, deleted in tearDown()
 * together with their histories, notifications and Sanctum tokens. Mail is the array mailer in
 * this process (phpunit.xml); child processes only act on orders without client (no e-mail).
 */
class AutoAssignV2AcceptanceHookTest extends TestCase
{
    private const CITY = 991001;

    private const PICKUP_LAT = 48.9;

    private const PICKUP_LNG = 2.4;

    private const T0 = '2026-10-01 12:00:00';

    private const SLOW_TRIGGER = 'v2t_accept_hook_orders_slow';

    private array $userIds = [];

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

        config(['mail.default' => 'array', 'cache.default' => 'file']);
        $columns = ['max_active_orders', 'gps_max_age_minutes', 'close_driver_tolerance_meters', 'assignment_response_timeout_seconds',
            'initial_search_radius_km', 'search_radius_step_km', 'max_search_radius_km', 'auto_assign_retry_interval_seconds',
            'max_initial_search_duration_minutes'];
        $this->settingsBackup = (array) DB::table('app_settings')->select(array_merge(['id'], $columns))->first();
        DB::table('app_settings')->update([
            'max_active_orders' => 5, 'gps_max_age_minutes' => 5, 'close_driver_tolerance_meters' => 500,
            'assignment_response_timeout_seconds' => 60, 'initial_search_radius_km' => 2, 'search_radius_step_km' => 1,
            'max_search_radius_km' => 7, 'auto_assign_retry_interval_seconds' => 30, 'max_initial_search_duration_minutes' => 15,
        ]);
        Cache::lock(AutoAssignV2Runtime::LOCK_NAME)->forceRelease();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        Carbon::setTestNow();
        DB::unprepared('DROP TRIGGER IF EXISTS ' . self::SLOW_TRIGGER);

        $orderIds = DB::table('orders')->where('city_id', self::CITY)->pluck('id')->merge($this->orderIds)->unique()->all();
        foreach ($orderIds as $id) {
            DB::table('notifications')->where('data', 'like', '%"id":' . $id . ',%')->delete();
        }
        if ($orderIds !== []) {
            DB::table('order_histories')->whereIn('order_id', $orderIds)->delete();
            DB::table('orders')->whereIn('id', $orderIds)->delete();
        }
        if ($this->userIds !== []) {
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $this->userIds)->delete();
            DB::table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', $this->userIds)->delete(); // roles auto-assigned by the assign_user_role middleware
            DB::table('orders')->whereIn('delivery_man_id', $this->userIds)->delete();
            DB::table('users')->whereIn('id', $this->userIds)->delete();
        }
        if ($this->settingsBackup !== null) {
            $id = $this->settingsBackup['id'];
            unset($this->settingsBackup['id']);
            DB::table('app_settings')->where('id', $id)->update($this->settingsBackup);
        }
        Cache::lock(AutoAssignV2Runtime::LOCK_NAME)->forceRelease();

        parent::tearDown();
    }

    // Fixtures

    private function at(float $seconds): void
    {
        Carbon::setTestNow(Carbon::parse(self::T0)->addMicroseconds((int) round($seconds * 1000000)));
        if ($this->userIds !== []) {
            DB::table('users')->whereIn('id', $this->userIds)->update(['last_location_update_at' => Carbon::now()->format('Y-m-d H:i:s')]);
        }
    }

    private function createDriver(float $km, array $overrides = []): User
    {
        $suffix = uniqid('acc_', true);
        $now = Carbon::now();

        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Acceptance hook driver', 'email' => $suffix . '@example.test', 'username' => $suffix,
            'password' => 'not-a-real-hash', 'user_type' => 'delivery_man', 'status' => 1, 'city_id' => self::CITY,
            'email_verified_at' => $now, 'otp_verify_at' => $now, 'document_verified_at' => $now, 'is_available' => 1,
            'latitude' => sprintf('%.12F', self::PICKUP_LAT + rad2deg($km / AutoAssignEngineV2::EARTH_RADIUS_KM)),
            'longitude' => sprintf('%.12F', self::PICKUP_LNG), 'last_location_update_at' => $now, 'last_assigned_at' => null,
            'created_at' => $now, 'updated_at' => $now,
        ], $overrides));
        $this->userIds[] = $id;

        return User::findOrFail($id);
    }

    private function createClient(): User
    {
        $suffix = uniqid('accc_', true);
        $id = DB::table('users')->insertGetId([
            'name' => 'Acceptance hook client', 'email' => $suffix . '@example.test', 'username' => $suffix,
            'password' => 'not-a-real-hash', 'user_type' => 'client', 'status' => 1, 'city_id' => self::CITY,
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
        $this->userIds[] = $id;

        return User::findOrFail($id);
    }

    private function createOrder(array $overrides = []): Order
    {
        $id = DB::table('orders')->insertGetId(array_merge([
            'status' => 'create', 'city_id' => self::CITY, 'total_amount' => 25.5,
            'pickup_point' => json_encode(['latitude' => sprintf('%.12F', self::PICKUP_LAT), 'longitude' => sprintf('%.12F', self::PICKUP_LNG)]),
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ], $overrides));
        $this->orderIds[] = $id;

        return Order::findOrFail($id);
    }

    /** V2 order (search started by 3K) proposed by 3K/3H to the nearest Driver. */
    private function proposedV2Order(array $overrides = []): Order
    {
        $order = $this->createOrder($overrides);
        (new AutoAssignV2SearchOrchestrator())->tick($order);

        return $order;
    }

    private function row(Order $order): object
    {
        return DB::table('orders')->where('id', $order->id)->first();
    }

    private function token(User $user): string
    {
        return $user->createToken('phase3m-test')->plainTextToken;
    }

    private function accept(User $driver, Order $order, array $extra = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer ' . $this->token($driver))
            ->post('/api/order-update/' . $order->id, array_merge(['status' => 'active'], $extra));
    }

    private function activeHistories(Order $order): int
    {
        return DB::table('order_histories')->where('order_id', $order->id)->where('history_type', 'active')->count();
    }

    private function activeNotifications(Order $order): int
    {
        return DB::table('notifications')->where('data', 'like', '%"id":' . $order->id . ',%')->where('data', 'like', '%"type":"active"%')->count();
    }

    private function v2Columns(object $row): array
    {
        return array_intersect_key((array) $row, array_flip(['delivery_man_id', 'assignment_proposed_at', 'search_started_at',
            'search_window_started_at', 'search_last_attempt_at', 'search_retry_count', 'search_radius_current', 'search_status',
            'assign_datetime', 'total_amount', 'client_id', 'cancelled_delivery_man_ids', 'auto_assign', 'reason']));
    }

    // Success

    public function test_proposed_driver_accepts_via_order_update(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $client = $this->createClient();
        $order = $this->proposedV2Order(['client_id' => $client->id]);
        $before = $this->row($order);
        $aBefore = DB::table('users')->where('id', $a->id)->first();
        $exclusionsBefore = DB::table('order_driver_exclusions')->where('order_id', $order->id)->count();

        $this->at(20);
        $response = $this->accept($a, $order);

        $response->assertStatus(200);
        $this->assertSame('accepted', $response->json('result'));
        $after = $this->row($order);
        $this->assertSame('active', $after->status);
        $this->assertEquals($this->v2Columns($before), $this->v2Columns($after), 'Only status changed (3I).');
        $this->assertEquals($aBefore->last_assigned_at, DB::table('users')->where('id', $a->id)->value('last_assigned_at'));
        $this->assertSame($exclusionsBefore, DB::table('order_driver_exclusions')->where('order_id', $order->id)->count());
        $this->assertSame(1, $this->activeHistories($order), 'One active history (saveOrderHistory after success).');
        $this->assertSame(0, DB::table('order_histories')->where('order_id', $order->id)->where('history_type', 'courier_assigned')->count());
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $client->id)->where('data', 'like', '%"type":"active"%')->count(), 'Client notified once.');
        $this->assertSame(2, $this->activeNotifications($order), 'Client + admin, once each.');
    }

    public function test_boundary_61_000_is_accepted(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $order = $this->proposedV2Order();

        $this->at(61.0);
        $this->assertSame('accepted', $this->accept($a, $order)->assertStatus(200)->json('result'));
    }

    public function test_parasitic_fields_are_ignored_on_success(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $other = $this->createDriver(3.0);
        $order = $this->proposedV2Order();
        $before = $this->row($order);

        $this->at(10);
        $this->accept($a, $order, [
            'delivery_man_id' => $other->id, 'total_amount' => 1, 'admin_commission' => 99, 'delivery_man_commission' => 99,
            'client_id' => $other->id, 'payment_status' => 'paid', 'reason' => 'injected', 'auto_assign' => 0,
            'cancelled_delivery_man_ids' => [$a->id], 'search_status' => 'paused', 'assignment_proposed_at' => '2020-01-01 00:00:00',
        ])->assertStatus(200);

        $after = $this->row($order);
        $this->assertSame('active', $after->status);
        $this->assertEquals($this->v2Columns($before), $this->v2Columns($after), 'No request field applied.');
    }

    // Failures

    public function test_wrong_driver_is_forbidden_and_nothing_changes(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(3.0);
        $order = $this->proposedV2Order();
        $before = (array) $this->row($order);

        $this->at(10);
        $response = $this->accept($b, $order, ['delivery_man_id' => $b->id, 'reason' => 'injected']);

        $response->assertStatus(403);
        $this->assertSame('wrong_driver', $response->json('result'));
        $this->assertEquals($before, (array) $this->row($order));
        $this->assertSame($a->id, (int) $this->row($order)->delivery_man_id);
        $this->assertSame(0, $this->activeHistories($order));
        $this->assertSame(0, $this->activeNotifications($order));
    }

    public function test_inactive_driver_account_is_refused(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $order = $this->proposedV2Order();
        $token = $this->token($a);
        DB::table('users')->where('id', $a->id)->update(['status' => 0]);
        $before = (array) $this->row($order);

        $this->at(10);
        $this->app['auth']->forgetGuards();
        $response = $this->withHeader('Authorization', 'Bearer ' . $token)->post('/api/order-update/' . $order->id, ['status' => 'active']);

        $this->assertContains($response->status(), [401, 403], 'Refused (middleware or 3I driver_account_invalid).');
        if ($response->status() === 403 && $response->json('result') !== null) {
            $this->assertSame('driver_account_invalid', $response->json('result'));
        }
        $this->assertEquals($before, (array) $this->row($order));
        $this->assertSame(0, $this->activeHistories($order));
    }

    public function test_expired_proposal_is_refused_then_runtime_releases_and_retries(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $order = $this->proposedV2Order();
        $b = $this->createDriver(1.0);

        $this->at(61.001);
        $response = $this->accept($a, $order, ['reason' => 'injected']);

        $response->assertStatus(409);
        $this->assertSame('expired', $response->json('result'));
        $this->assertSame('courier_assigned', $this->row($order)->status, 'The controller never releases by itself.');
        $this->assertNull($this->row($order)->reason);
        $this->assertSame(0, $this->activeHistories($order));

        (new AutoAssignV2Runtime())->scanOnce(); // normal 3L work: 3K expires (3J) then retries
        $this->assertSame($b->id, (int) $this->row($order)->delivery_man_id);
        $this->assertSame('expired', DB::table('order_driver_exclusions')->where('order_id', $order->id)->value('reason'));
    }

    public function test_double_tap_second_request_is_not_pending(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $order = $this->proposedV2Order();

        $this->at(10);
        $this->assertSame('accepted', $this->accept($a, $order)->assertStatus(200)->json('result'));
        $second = $this->accept($a, $order);

        $second->assertStatus(409);
        $this->assertSame('not_pending', $second->json('result'));
        $this->assertSame(1, $this->activeHistories($order));
        $this->assertSame(1, $this->activeNotifications($order), 'Admin notified once (no client on this order).');
    }

    public function test_v2_order_without_proposal_timestamp_is_not_v2_proposal(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $order = $this->createOrder(['status' => 'courier_assigned', 'delivery_man_id' => $a->id,
            'search_started_at' => self::T0, 'search_window_started_at' => self::T0, 'search_status' => 'searching']);
        $before = (array) $this->row($order);

        $this->at(10);
        $response = $this->accept($a, $order);

        $response->assertStatus(409);
        $this->assertSame('not_v2_proposal', $response->json('result'));
        $this->assertEquals($before, (array) $this->row($order));
    }

    public function test_failure_with_parasitic_fields_applies_nothing(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $order = $this->proposedV2Order();
        $before = (array) $this->row($order);

        $this->at(90);
        $this->accept($a, $order, ['total_amount' => 1, 'delivery_man_id' => 1, 'client_id' => 1, 'reason' => 'injected'])->assertStatus(409);

        $this->assertEquals($before, (array) $this->row($order));
    }

    // Legacy (non-V2) path unchanged

    public function test_legacy_courier_assigned_order_keeps_the_old_update_path(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(3.0);
        $legacy = $this->createOrder(['status' => 'courier_assigned', 'delivery_man_id' => $a->id]);

        // Historical behaviour (documented IDOR, NOT fixed in 3M): any authenticated user, fill() of the request.
        $response = $this->accept($b, $legacy, ['reason' => 'legacy-fill']);

        $response->assertStatus(200);
        $this->assertNull($response->json('result'), 'Legacy response shape (message only).');
        $row = $this->row($legacy);
        $this->assertSame('active', $row->status);
        $this->assertSame('legacy-fill', $row->reason, 'Legacy fill() still applied for non-V2 orders.');
        $this->assertNull($row->search_started_at);
        $this->assertSame(1, $this->activeHistories($legacy));
    }

    public function test_other_status_updates_on_a_v2_order_keep_the_old_path(): void
    {
        $this->at(0);
        $a = $this->createDriver(0.5);
        $order = $this->proposedV2Order();
        $this->at(10);
        $this->accept($a, $order)->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $this->token($a))
            ->post('/api/order-update/' . $order->id, ['status' => 'courier_arrived'])->assertStatus(200);

        $this->assertSame('courier_arrived', $this->row($order)->status, 'Only status=active is routed to 3I.');
    }

    // Real concurrency (child process runs the REAL hook/runtime code; orders without client)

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
config(['mail.default' => 'array']);
$args = json_decode(getenv('V2T_ARGS'), true);
fwrite(STDOUT, "STARTING\n");
fflush(STDOUT);
$order = App\Models\Order::findOrFail($args['order']);
switch (getenv('V2T_OP')) {
    case 'accept':
        // As in the real HTTP request: the accepting Driver is the authenticated user (saveOrderHistory reads it).
        $driver = App\Models\User::findOrFail($args['driver']);
        Illuminate\Support\Facades\Auth::setUser($driver);
        $result = (new App\Services\AutoAssignV2AcceptanceHook())->accept($order, $driver)['body']['result'];
        break;
    case 'refuse':
        $result = (new App\Services\AutoAssignV2Runtime())->onDriverRefusal($order, App\Models\User::findOrFail($args['driver']))->value;
        break;
    default:
        $result = json_encode((new App\Services\AutoAssignV2Runtime())->scanOnce());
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

    private function liveProposal(User $driver, int $ageSeconds): Order
    {
        $proposedAt = Carbon::now()->subSeconds($ageSeconds)->format('Y-m-d H:i:s');

        return $this->createOrder(['status' => 'courier_assigned', 'delivery_man_id' => $driver->id, 'assignment_proposed_at' => $proposedAt,
            'search_started_at' => Carbon::now()->subSeconds($ageSeconds + 5)->format('Y-m-d H:i:s'),
            'search_window_started_at' => Carbon::now()->subSeconds($ageSeconds + 5)->format('Y-m-d H:i:s'),
            'search_status' => 'searching', 'search_last_attempt_at' => $proposedAt, 'search_retry_count' => 1]);
    }

    public function test_concurrent_double_accept_single_transition(): void
    {
        $a = $this->createDriver(0.5);
        $order = $this->liveProposal($a, 5);

        [$child, $parent] = $this->race('accept', ['order' => $order->id, 'driver' => $a->id], $order, fn () => $this->accept($a, $order));

        $this->assertSame('accepted', $child);
        $this->assertSame(409, $parent->status());
        $this->assertSame('not_pending', $parent->json('result'));
        $this->assertSame('active', $this->row($order)->status);
        $this->assertSame(1, $this->activeHistories($order));
        $this->assertSame(1, $this->activeNotifications($order));
    }

    public function test_concurrent_accept_and_wrong_driver(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(3.0);
        $order = $this->liveProposal($a, 5);

        [$child, $parent] = $this->race('accept', ['order' => $order->id, 'driver' => $a->id], $order, fn () => $this->accept($b, $order));

        $this->assertSame('accepted', $child);
        $this->assertContains($parent->status(), [403, 409]);
        $this->assertSame($a->id, (int) $this->row($order)->delivery_man_id);
        $this->assertSame(1, $this->activeHistories($order));
    }

    public function test_concurrent_refusal_then_late_accept(): void
    {
        $a = $this->createDriver(0.5);
        $this->createDriver(1.0);
        $order = $this->liveProposal($a, 5);

        [$child, $parent] = $this->race('refuse', ['order' => $order->id, 'driver' => $a->id], $order, fn () => $this->accept($a, $order));

        $this->assertSame('released_refused', $child);
        $this->assertContains($parent->status(), [403, 409], 'A cannot accept after its committed refusal.');
        $this->assertNotSame($a->id, (int) $this->row($order)->delivery_man_id);
        $this->assertSame(0, $this->activeHistories($order));
        $this->assertSame('refused', DB::table('order_driver_exclusions')->where('order_id', $order->id)->where('delivery_man_id', $a->id)->value('reason'));
    }

    public function test_concurrent_accept_then_late_refusal(): void
    {
        $a = $this->createDriver(0.5);
        $order = $this->liveProposal($a, 5);

        [$child, $parent] = $this->race('accept', ['order' => $order->id, 'driver' => $a->id], $order,
            fn () => (new AutoAssignV2Runtime())->onDriverRefusal(Order::findOrFail($order->id), $a));

        $this->assertSame('accepted', $child);
        $this->assertSame('not_pending', $parent->value);
        $this->assertSame('active', $this->row($order)->status);
        $this->assertSame(0, DB::table('order_driver_exclusions')->where('order_id', $order->id)->count());
    }

    public function test_concurrent_runtime_expiration_and_late_accept(): void
    {
        $a = $this->createDriver(0.5);
        $this->createDriver(1.0);
        $order = $this->liveProposal($a, 90); // expired

        [$child, $parent] = $this->race('scan', ['order' => $order->id], $order, fn () => $this->accept($a, $order));

        $this->assertContains($parent->status(), [403, 409], 'Never accepted after expiry.');
        $this->assertNotSame($a->id, (int) $this->row($order)->delivery_man_id);
        $this->assertSame(0, $this->activeHistories($order));
        $this->assertSame('expired', DB::table('order_driver_exclusions')->where('order_id', $order->id)->where('delivery_man_id', $a->id)->value('reason'));
    }
}
