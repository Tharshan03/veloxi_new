<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Notifications\CommonNotification;
use App\Services\AutoAssignEngineV2;
use App\Services\AutoAssignV2Runtime;
use App\Services\AutoAssignV2WalletStart;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use NotificationChannels\OneSignal\OneSignalChannel;
use NotificationChannels\OneSignal\OneSignalPayloadFactory;
use RuntimeException;
use Tests\TestCase;

/**
 * Stands in for the OneSignal channel (no network): records the EXACT REST payload the real channel
 * would send (same targeting call + same payload factory as OneSignalChannel::send()).
 */
class RecordingOneSignalChannel
{
    public array $sent = [];

    public bool $fail = false;

    public function send($notifiable, Notification $notification)
    {
        if (!$userIds = $notifiable->routeNotificationFor('OneSignal', $notification)) {
            return;
        }
        if ($this->fail) {
            throw new RuntimeException('simulated OneSignal failure');
        }
        $this->sent[] = [
            'user_id' => $notifiable->id,
            'payload' => json_decode(json_encode(OneSignalPayloadFactory::make($notifiable, $notification, $userIds)), true),
        ];
    }
}

/**
 * Auto-Assign V2 — Phase 3N-B: delivery of a V2 proposal to the Driver (backend side of the push,
 * stale-notification safety). Audit + tests only; no business code changed.
 *
 * Real notifier, real CommonNotification / OrderNotification, real channel routing (via(),
 * routeNotificationForOneSignal) — only the OneSignal HTTP sender is replaced (fail closed: setUp
 * aborts if the channel resolved by Laravel is not the recorder). Mail = array. veloxi_local_test only.
 */
class AutoAssignV2DriverDeliveryTest extends TestCase
{
    private const CITY = 991102;

    private const PICKUP_LAT = 48.9;

    private const PICKUP_LNG = 2.4;

    private const COMMISSION = 7.5;

    private array $userIds = [];

    private array $orderIds = [];

    private ?array $settingsBackup = null;

    private RecordingOneSignalChannel $push;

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

        config([
            'mail.default' => 'array', 'cache.default' => 'file', 'auto_assign_v2.enabled' => true,
            'services.onesignal.app_id' => 'disabled-in-tests', 'services.onesignal.rest_api_key' => 'disabled-in-tests',
        ]);
        $this->push = new RecordingOneSignalChannel();
        $this->app->instance(OneSignalChannel::class, $this->push);
        if (app(ChannelManager::class)->driver(OneSignalChannel::class) !== $this->push) {
            $this->fail('OneSignal channel is not the recorder: refusing to risk a real push.');
        }

        $columns = ['max_active_orders', 'gps_max_age_minutes', 'close_driver_tolerance_meters', 'assignment_response_timeout_seconds',
            'initial_search_radius_km', 'search_radius_step_km', 'max_search_radius_km', 'auto_assign_retry_interval_seconds',
            'max_initial_search_duration_minutes', 'auto_assign', 'distance', 'distance_unit'];
        $this->settingsBackup = (array) DB::table('app_settings')->select(array_merge(['id'], $columns))->first();
        DB::table('app_settings')->update([
            'max_active_orders' => 5, 'gps_max_age_minutes' => 5, 'close_driver_tolerance_meters' => 500,
            'assignment_response_timeout_seconds' => 60, 'initial_search_radius_km' => 2, 'search_radius_step_km' => 1,
            'max_search_radius_km' => 7, 'auto_assign_retry_interval_seconds' => 30, 'max_initial_search_duration_minutes' => 15,
            'auto_assign' => 1, 'distance' => 60, 'distance_unit' => 'km',
        ]);
        // Test city: fixed admin commission 34.5 -> F4.1C payment-save commission on 42.0 = 7.5 (payments row).
        DB::table('cities')->where('id', self::CITY)->delete();
        DB::table('cities')->insert(['id' => self::CITY, 'name' => 'V2 3N-B test city', 'commission_type' => 'fixed',
            'admin_commission' => 34.5, 'status' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        Carbon::setTestNow();

        $orderIds = DB::table('orders')->where('city_id', self::CITY)->pluck('id')->merge($this->orderIds)->unique()->all();
        foreach ($orderIds as $id) {
            // Legacy saveOrderHistory() also notifies the admin (create / active): delete by order id.
            DB::table('notifications')->where('data', 'like', '%"id":' . $id . ',%')->delete();
        }
        if ($orderIds !== []) {
            DB::table('payments')->whereIn('order_id', $orderIds)->delete();
            DB::table('order_histories')->whereIn('order_id', $orderIds)->delete();
            DB::table('order_driver_exclusions')->whereIn('order_id', $orderIds)->delete();
            DB::table('orders')->whereIn('id', $orderIds)->delete();
        }
        if ($this->userIds !== []) {
            DB::table('notifications')->where('notifiable_type', User::class)->whereIn('notifiable_id', $this->userIds)->delete();
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $this->userIds)->delete();
            DB::table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', $this->userIds)->delete();
            DB::table('users')->whereIn('id', $this->userIds)->delete();
        }
        if ($this->settingsBackup !== null) {
            $id = $this->settingsBackup['id'];
            unset($this->settingsBackup['id']);
            DB::table('app_settings')->where('id', $id)->update($this->settingsBackup);
        }
        DB::table('cities')->where('id', self::CITY)->delete();

        parent::tearDown();
    }

    // Fixtures

    private function createUser(string $type, array $overrides = []): User
    {
        $suffix = uniqid('dd_', true);
        $now = Carbon::now();
        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Delivery ' . $type, 'email' => $suffix . '@example.test', 'username' => $suffix,
            'password' => 'not-a-real-hash', 'user_type' => $type, 'status' => 1, 'city_id' => self::CITY,
            'player_id' => 'test-player-' . $suffix, 'created_at' => $now, 'updated_at' => $now,
        ], $overrides));
        $this->userIds[] = $id;

        return User::findOrFail($id);
    }

    private function createDriver(float $km, array $overrides = []): User
    {
        $now = Carbon::now();

        return $this->createUser('delivery_man', array_merge([
            'email_verified_at' => $now, 'otp_verify_at' => $now, 'document_verified_at' => $now, 'is_available' => 1,
            'latitude' => sprintf('%.12F', self::PICKUP_LAT + rad2deg($km / AutoAssignEngineV2::EARTH_RADIUS_KM)),
            'longitude' => sprintf('%.12F', self::PICKUP_LNG), 'last_location_update_at' => $now, 'last_assigned_at' => null,
        ], $overrides));
    }

    /**
     * Wallet order with its server-confirmed wallet payment, then V2 start. The payment row is in its real
     * production (F4.1C) state: commissions already computed and frozen at payment-save (Driver gain 7.5).
     */
    private function startedOrder(User $client): Order
    {
        $pickup = ['latitude' => sprintf('%.12F', self::PICKUP_LAT), 'longitude' => sprintf('%.12F', self::PICKUP_LNG), 'address' => 'Test pickup'];
        $id = DB::table('orders')->insertGetId(['status' => 'create', 'city_id' => self::CITY, 'client_id' => $client->id,
            'pickup_point' => json_encode($pickup), 'total_amount' => 42.0, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        $this->orderIds[] = $id;
        $paymentId = DB::table('payments')->insertGetId(['order_id' => $id, 'client_id' => $client->id, 'payment_type' => 'wallet',
            'payment_status' => 'paid', 'total_amount' => 42.0, 'admin_commission' => 34.5, 'delivery_man_fee' => 7.5,
            'delivery_man_commission' => 7.5, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        DB::table('orders')->where('id', $id)->update(['payment_id' => $paymentId]);

        Auth::setUser($client); // legacy 'create' history helper needs an authenticated user (payment-save context)
        app(AutoAssignV2WalletStart::class)->startAfterWalletPayment(Order::findOrFail($id));
        Auth::forgetGuards();

        return Order::findOrFail($id);
    }

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer ' . $user->createToken('phase3nb-test')->plainTextToken);
    }

    private function row(Order $order): object
    {
        return DB::table('orders')->where('id', $order->id)->first();
    }

    /** OneSignal payloads of the V2 proposal type sent to one user. */
    private function proposalPushes(User $user): array
    {
        return array_values(array_map(fn ($s) => $s['payload'], array_filter($this->push->sent,
            fn ($s) => $s['user_id'] === $user->id && ($s['payload']['data']['type'] ?? null) === 'courier_assigned')));
    }

    private function dbProposalNotifications(User $user): array
    {
        return DB::table('notifications')->where('notifiable_type', User::class)->where('notifiable_id', $user->id)->pluck('data')
            ->map(fn ($d) => json_decode($d, true))->filter(fn ($d) => ($d['type'] ?? null) === 'courier_assigned')->values()->all();
    }

    /** Exact copy of the Flutter click-handler parsing (lib/main/utils/Common.dart, addClickListener). */
    private static function flutterOpenedOrderId(array $data): ?int
    {
        $notId = $data['id'] ?? null;
        if ($notId === null || str_contains((string) $notId, 'CHAT') || !str_contains((string) $notId, 'ORDER_')) {
            return null;
        }

        return (int) preg_replace('/\D/', '', (string) $notId);
    }

    private static function assertNoForbiddenFinancials(array $payload): void
    {
        $json = json_encode($payload);
        foreach (['total_amount', 'admin_commission', 'cash', 'encaisser', 'payment_type', 'client_id', '42.00', '34.5'] as $forbidden) {
            self::assertStringNotContainsStringIgnoringCase($forbidden, $json, "Driver push must not contain '{$forbidden}'.");
        }
    }

    // A — exact payload, B — id format, C — type

    public function test_driver_push_payload_is_exact_and_targets_only_the_proposed_driver(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $other = $this->createDriver(1.0);
        $order = $this->startedOrder($client);
        $this->assertSame($a->id, (int) $this->row($order)->delivery_man_id);

        $pushes = $this->proposalPushes($a);
        $this->assertCount(1, $pushes);
        $expected = [
            'contents' => ['en' => "New Order #{$order->id} has been assigned to you.\n\nVotre gain : 7.50€"],
            'headings' => ['en' => "Order #{$order->id}"],
            'data' => ['id' => 'ORDER_' . $order->id, 'type' => 'courier_assigned', 'delivery_man_commission' => 7.5],
            'include_player_ids' => [$a->player_id],
        ];
        $this->assertEquals($expected, $pushes[0], 'Exact OneSignal REST payload for the Driver.');
        self::assertNoForbiddenFinancials($pushes[0]);
        $this->assertSame([], $this->proposalPushes($other), 'Only the proposed Driver is targeted.');

        // Flutter: contains('ORDER_') -> digits -> OrderDetailScreen(orderId); type matches ORDER_ASSIGNED.
        $this->assertSame($order->id, self::flutterOpenedOrderId($pushes[0]['data']));
        $this->assertStringContainsString('courier_assigned', $pushes[0]['data']['type']);

        // DB notification (OrderNotification) keeps the raw numeric id (order-detail marks it read by data.id).
        $db = $this->dbProposalNotifications($a);
        $this->assertCount(1, $db);
        $this->assertSame($order->id, $db[0]['id']);
        $this->assertSame(7.5, (float) $db[0]['delivery_man_commission']);
        self::assertNoForbiddenFinancials($db[0]);
    }

    public function test_client_push_is_separate_and_carries_no_driver_gain(): void
    {
        $client = $this->createUser('client');
        $this->createDriver(0.5);
        $order = $this->startedOrder($client);

        $pushes = $this->proposalPushes($client);
        $this->assertCount(1, $pushes);
        $this->assertSame([$client->player_id], $pushes[0]['include_player_ids']);
        $this->assertSame('ORDER_' . $order->id, $pushes[0]['data']['id']);
        $this->assertNull($pushes[0]['data']['delivery_man_commission']);
        $this->assertStringNotContainsString('Votre gain', $pushes[0]['contents']['en']);
    }

    public function test_driver_without_player_id_gets_db_notification_only(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5, ['player_id' => null]);
        $this->startedOrder($client);

        $this->assertSame([], $this->proposalPushes($a), 'No OneSignal without player_id (via() is empty).');
        $this->assertCount(1, $this->dbProposalNotifications($a));
    }

    // H — A refuses -> B

    public function test_refusal_a_then_b_each_driver_gets_only_its_own_push(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->startedOrder($client);

        $this->as($a)->post('/api/order-auto-assign', ['id' => $order->id, 'cancelled_delivery_man_ids' => [$a->id]])->assertOk();

        $this->assertSame($b->id, (int) $this->row($order)->delivery_man_id);
        $this->assertCount(1, $this->proposalPushes($a), 'A: only its own (earlier) proposal.');
        $pushB = $this->proposalPushes($b);
        $this->assertCount(1, $pushB);
        $this->assertSame([$b->player_id], $pushB[0]['include_player_ids']);
        $this->assertNotSame($a->player_id, $b->player_id);
        $this->assertSame('ORDER_' . $order->id, $pushB[0]['data']['id']);
        $this->assertSame(7.5, $pushB[0]['data']['delivery_man_commission'], "B's gain = order Driver commission.");
        $this->assertStringContainsString('Votre gain : 7.50€', $pushB[0]['contents']['en']);
        self::assertNoForbiddenFinancials($pushB[0]);
        $this->assertSame($order->id, self::flutterOpenedOrderId($pushB[0]['data']), 'B opens the same order.');
    }

    // G / K — stale notification of A after expiry and re-proposal to B

    private function expireAAndProposeB(Order $order): void
    {
        DB::table('orders')->where('id', $order->id)->update(['assignment_proposed_at' => Carbon::now()->subSeconds(70)->format('Y-m-d H:i:s')]);
        app(AutoAssignV2Runtime::class)->scanOnce(); // 3I/3J expiration + 3K retry, through the container runtime
    }

    public function test_stale_push_a_opens_order_now_proposed_to_b_and_accept_is_refused(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->startedOrder($client);
        $this->expireAAndProposeB($order);
        $current = $this->row($order);
        $this->assertSame($b->id, (int) $current->delivery_man_id);
        $this->assertCount(1, $this->proposalPushes($b));

        // A taps its old notification: OrderDetailScreen -> GET order-detail?id= (no ownership filter today).
        $detail = $this->as($a)->get('/api/order-detail?id=' . $order->id);
        $detail->assertOk();
        $this->assertSame('courier_assigned', $detail->json('data.status'));
        $this->assertSame($b->id, (int) $detail->json('data.delivery_man_id'), 'A sees an order proposed to B (legacy endpoint, no ownership check).');
        $this->assertArrayNotHasKey('assignment_proposed_at', $detail->json('data'), 'The screen cannot know the proposal deadline.');

        // A's assigned list (DeliveryDashBoard, after refresh) no longer contains the order.
        $list = $this->as($a)->get('/api/order-list?status=courier_assigned');
        $list->assertOk();
        $this->assertNotContains($order->id, array_column($list->json('data') ?? [], 'id'));

        // A presses ✓ from a stale in-memory list: 3M refuses, nothing changes.
        $accept = $this->as($a)->post('/api/order-update/' . $order->id, ['status' => 'active']);
        $accept->assertStatus(403);
        $this->assertSame('wrong_driver', $accept->json('result'));
        $this->assertEquals($current, $this->row($order), 'B proposal untouched.');
        $this->assertCount(1, $this->proposalPushes($b), 'No extra push.');
    }

    public function test_stale_refusal_by_a_never_disturbs_b_proposal(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->startedOrder($client);
        $this->expireAAndProposeB($order);
        $current = $this->row($order);
        $exclusions = DB::table('order_driver_exclusions')->where('order_id', $order->id)->orderBy('id')->get()->toArray();
        $pushes = count($this->push->sent);

        $refuse = $this->as($a)->post('/api/order-auto-assign', ['id' => $order->id, 'cancelled_delivery_man_ids' => [$a->id]]);

        $refuse->assertStatus(403);
        $this->assertEquals($current, $this->row($order), 'B keeps the order, same proposed_at.');
        $this->assertEquals($exclusions, DB::table('order_driver_exclusions')->where('order_id', $order->id)->orderBy('id')->get()->toArray());
        $this->assertNull(DB::table('order_driver_exclusions')->where('order_id', $order->id)->where('delivery_man_id', $b->id)->first());
        $this->assertSame($pushes, count($this->push->sent), 'No new proposal, no push.');
    }

    public function test_stale_refusal_by_a_after_b_accepted_changes_nothing(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->startedOrder($client);
        $this->expireAAndProposeB($order);
        $this->as($b)->post('/api/order-update/' . $order->id, ['status' => 'active'])->assertOk();
        $current = $this->row($order);
        $this->assertSame('active', $current->status);

        $this->as($a)->post('/api/order-auto-assign', ['id' => $order->id, 'cancelled_delivery_man_ids' => [$a->id]])->assertOk();
        $this->as($a)->post('/api/order-update/' . $order->id, ['status' => 'active'])->assertStatus(409);

        $this->assertEquals($current, $this->row($order), 'Accepted order of B untouched (not_pending).');
        $this->assertNull(DB::table('order_driver_exclusions')->where('order_id', $order->id)->where('delivery_man_id', $b->id)->first());
    }

    public function test_stale_refusal_while_searching_triggers_no_retry(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $order = $this->startedOrder($client);
        $this->expireAAndProposeB($order); // no B: order back to create/searching
        $current = $this->row($order);
        $this->assertSame('create', $current->status);
        $this->assertNull($current->delivery_man_id);

        $this->as($a)->post('/api/order-auto-assign', ['id' => $order->id, 'cancelled_delivery_man_ids' => [$a->id]])->assertOk();
        $accept = $this->as($a)->post('/api/order-update/' . $order->id, ['status' => 'active']);
        $accept->assertStatus(409);

        $this->assertEquals($current, $this->row($order), 'No release, no immediate retry, no reset.');
    }

    public function test_accept_of_expired_proposal_by_a_is_refused(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $order = $this->startedOrder($client);
        DB::table('orders')->where('id', $order->id)->update(['assignment_proposed_at' => Carbon::now()->subSeconds(70)->format('Y-m-d H:i:s')]);

        // Before any runner pass: still courier_assigned to A in DB, but expired (3I authority).
        $accept = $this->as($a)->post('/api/order-update/' . $order->id, ['status' => 'active']);

        $accept->assertStatus(409);
        $this->assertSame('expired', $accept->json('result'));
        $this->assertNotSame('active', $this->row($order)->status);
    }

    // L — push failure

    public function test_onesignal_failure_keeps_proposal_then_expiry_proposes_b(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $this->push->fail = true;
        $order = $this->startedOrder($client);

        $this->assertSame($a->id, (int) $this->row($order)->delivery_man_id, 'Proposal stays authoritative.');
        $this->assertCount(1, $this->dbProposalNotifications($a), 'DB notification written before the push failed.');
        $this->assertSame(1, DB::table('order_histories')->where('order_id', $order->id)->where('history_type', 'courier_assigned')->count());

        $this->push->fail = false;
        $b = $this->createDriver(1.0);
        $this->expireAAndProposeB($order);

        $this->assertSame($b->id, (int) $this->row($order)->delivery_man_id);
        $this->assertCount(1, $this->proposalPushes($b));
        $this->assertSame([], $this->proposalPushes($a), 'No automatic re-push to A.');
    }

    public function test_common_notification_prefix_does_not_leak_into_db_notification(): void
    {
        $client = $this->createUser('client');
        $order = Order::findOrFail(DB::table('orders')->insertGetId(['status' => 'create', 'city_id' => self::CITY, 'client_id' => $client->id,
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]));
        $this->orderIds[] = $order->id;
        $data = ['id' => $order->id, 'type' => 'courier_assigned', 'subject' => 's', 'message' => 'm'];

        $push = (new CommonNotification($data['type'], $data))->toOneSignal($client)->toArray();

        $this->assertSame('ORDER_' . $order->id, $push['data']['id']);
        $this->assertSame($order->id, $data['id'], 'Caller array unchanged (copied by value).');
    }
}
