<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\AutoAssignEngineV2;
use App\Services\AutoAssignV2EffectsOrchestrator;
use App\Services\AutoAssignV2ProposalEffects;
use App\Services\AutoAssignV2ProposalNotifier;
use App\Services\AutoAssignV2Runtime;
use App\Services\AutoAssignV2SearchOrchestrator;
use App\Services\AutoAssignV2WalletStart;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

/** Records proposal notifications instead of sending them (no OneSignal, no network). */
class RecordingProposalNotifier extends AutoAssignV2ProposalNotifier
{
    public array $sent = [];

    public bool $fail = false;

    public ?\Closure $onSend = null;

    public function send(User $recipient, array $data): void
    {
        if ($this->onSend !== null) {
            ($this->onSend)();
        }
        if ($this->fail) {
            throw new RuntimeException('simulated push failure');
        }
        $this->sent[] = ['user_id' => $recipient->id, 'data' => $data];
    }
}

/**
 * Auto-Assign V2 — Phase 3N-A: feature flag, wallet-only V2 start, isolated proposal effects.
 *
 * Runs ONLY against veloxi_local_test, without DatabaseTransactions (engine, hooks and controllers own
 * their transactions; races need committed data). Mail = array in every process; notifications go to a
 * recording fake in this process and to the DB channel only in child processes (fixtures have no
 * OneSignal player_id). Fixtures (users, wallets, orders, payments, histories, notifications, wallet
 * histories, tokens, roles) are deleted in tearDown(); the REAL admin wallet balance is captured and
 * restored exactly.
 */
class AutoAssignV2WalletStartTest extends TestCase
{
    private const CITY = 991101;

    private const PICKUP_LAT = 48.9;

    private const PICKUP_LNG = 2.4;

    private const SLOW_TRIGGER = 'v2t_wallet_start_orders_slow';

    private array $userIds = [];

    private array $orderIds = [];

    private ?array $settingsBackup = null;

    private ?array $adminWalletBackup = null;

    private RecordingProposalNotifier $notifier;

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

        config(['mail.default' => 'array', 'cache.default' => 'file', 'auto_assign_v2.enabled' => false]);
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
        $adminId = (int) DB::table('users')->where('user_type', 'admin')->value('id');
        $this->adminWalletBackup = (array) DB::table('wallets')->where('user_id', $adminId)->first();

        $this->notifier = new RecordingProposalNotifier();
        $this->app->instance(AutoAssignV2ProposalNotifier::class, $this->notifier);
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
            DB::table('notifications')->where('data', 'like', '%"id":"ORDER_' . $id . '"%')->delete();
        }
        if ($orderIds !== []) {
            DB::table('wallet_histories')->whereIn('order_id', $orderIds)->delete();
            DB::table('payments')->whereIn('order_id', $orderIds)->delete();
            DB::table('order_histories')->whereIn('order_id', $orderIds)->delete();
            DB::table('orders')->whereIn('id', $orderIds)->delete();
        }
        if ($this->userIds !== []) {
            DB::table('notifications')->where('notifiable_type', User::class)->whereIn('notifiable_id', $this->userIds)->delete();
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $this->userIds)->delete();
            DB::table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', $this->userIds)->delete();
            DB::table('wallets')->whereIn('user_id', $this->userIds)->delete();
            DB::table('orders')->whereIn('delivery_man_id', $this->userIds)->delete();
            DB::table('users')->whereIn('id', $this->userIds)->delete();
        }
        DB::table('cities')->where('id', self::CITY)->delete();
        if ($this->adminWalletBackup !== null && isset($this->adminWalletBackup['id'])) {
            DB::table('wallets')->where('id', $this->adminWalletBackup['id'])->update($this->adminWalletBackup);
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

    private function flag(bool $on): void
    {
        config(['auto_assign_v2.enabled' => $on]);
    }

    private function createDriver(float $km, array $overrides = []): User
    {
        $suffix = uniqid('ws_', true);
        $now = Carbon::now();
        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Wallet start driver', 'email' => $suffix . '@example.test', 'username' => $suffix,
            'password' => 'not-a-real-hash', 'user_type' => 'delivery_man', 'status' => 1, 'city_id' => self::CITY,
            'email_verified_at' => $now, 'otp_verify_at' => $now, 'document_verified_at' => $now, 'is_available' => 1,
            'latitude' => sprintf('%.12F', self::PICKUP_LAT + rad2deg($km / AutoAssignEngineV2::EARTH_RADIUS_KM)),
            'longitude' => sprintf('%.12F', self::PICKUP_LNG), 'last_location_update_at' => $now, 'last_assigned_at' => null,
            'created_at' => $now, 'updated_at' => $now,
        ], $overrides));
        $this->userIds[] = $id;

        return User::findOrFail($id);
    }

    private function createClient(float $balance = 1000.0): User
    {
        $suffix = uniqid('wsc_', true);
        $id = DB::table('users')->insertGetId([
            'name' => 'Wallet start client', 'email' => $suffix . '@example.test', 'username' => $suffix,
            'password' => 'not-a-real-hash', 'user_type' => 'client', 'status' => 1, 'city_id' => self::CITY,
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
        $this->userIds[] = $id;
        DB::table('wallets')->insert(['user_id' => $id, 'total_amount' => $balance, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

        return User::findOrFail($id);
    }

    private function token(User $user): string
    {
        return $user->createToken('phase3na-test')->plainTextToken;
    }

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer ' . $this->token($user));
    }

    private function pickup(): array
    {
        return ['latitude' => sprintf('%.12F', self::PICKUP_LAT), 'longitude' => sprintf('%.12F', self::PICKUP_LNG), 'address' => 'Test pickup'];
    }

    /** POST /api/order-save as the current client app does for a wallet order (status create, empty payment_type). */
    private function orderSave(User $client, array $extra = []): Order
    {
        $response = $this->as($client)->post('/api/order-save', array_merge([
            'client_id' => $client->id, 'city_id' => self::CITY, 'status' => 'create', 'payment_type' => '', 'payment_status' => '',
            'pickup_point' => $this->pickup(), 'delivery_point' => $this->pickup(), 'total_amount' => 10, 'total_distance' => 1,
        ], $extra));
        $response->assertStatus(200);
        $id = (int) $response->json('order_id');
        $this->orderIds[] = $id;

        return Order::findOrFail($id);
    }

    private function paymentSave(User $client, Order $order, array $extra = [])
    {
        return $this->as($client)->post('/api/payment-save', array_merge([
            'order_id' => $order->id, 'client_id' => $client->id, 'payment_type' => 'wallet', 'total_amount' => 10,
        ], $extra));
    }

    private function row(Order $order): object
    {
        return DB::table('orders')->where('id', $order->id)->first();
    }

    private function proposalHistories(Order $order): int
    {
        return DB::table('order_histories')->where('order_id', $order->id)->where('history_type', 'courier_assigned')->count();
    }

    private function sentTo(int $userId): array
    {
        return array_values(array_filter($this->notifier->sent, fn ($n) => $n['user_id'] === $userId));
    }

    // Flag OFF: legacy strict

    public function test_flag_off_order_save_wallet_keeps_legacy_v1_assignment(): void
    {
        $this->flag(false);
        $client = $this->createClient();
        $legacy = $this->createDriver(0.5);
        $order = $this->orderSave($client);

        $row = $this->row($order);
        $this->assertSame('courier_assigned', $row->status, 'Legacy V1 still assigns at order-save (unchanged).');
        $this->assertSame($legacy->id, (int) $row->delivery_man_id);
        $this->assertNull($row->search_started_at);
        $this->assertSame([], $this->notifier->sent);
    }

    public function test_flag_off_payment_save_wallet_keeps_legacy_path(): void
    {
        $this->flag(false);
        DB::table('app_settings')->update(['auto_assign' => 0]); // isolate the payment step
        $client = $this->createClient();
        $this->createDriver(0.5);
        $order = $this->orderSave($client);
        DB::table('app_settings')->update(['auto_assign' => 1]);

        $this->paymentSave($client, $order)->assertStatus(200);

        // Production F4.1F: a confirmed wallet payment-save sets 'create' and re-runs autoAssignOrder() (V1).
        $row = $this->row($order);
        $this->assertNull($row->search_started_at, 'No V2 search with flag OFF.');
        $this->assertSame('courier_assigned', $row->status, 'Legacy autoAssignOrder() after payment.');
        $this->assertSame([], $this->notifier->sent);
    }

    /** Test city with a percentage admin commission (production order #129: 23 %, total 3.89 -> 2.9953). */
    private function createCommissionCity(float $percent): void
    {
        DB::table('cities')->where('id', self::CITY)->delete();
        DB::table('cities')->insert(['id' => self::CITY, 'name' => 'V2 3N-A test city', 'commission_type' => 'percentage',
            'admin_commission' => $percent, 'status' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    }

    /** Production F4.1F: an API order sent with payment_type 'wallet' is stored 'pending' (no V1 at order-save). */
    public function test_flag_off_wallet_typed_order_pending_then_v1_after_payment(): void
    {
        $this->flag(false);
        $client = $this->createClient();
        $legacy = $this->createDriver(0.5);
        $order = $this->orderSave($client, ['payment_type' => 'wallet']);

        $this->assertSame('pending', $this->row($order)->status, 'F4.1F: wallet -> pending at order-save.');
        $this->assertNull($this->row($order)->delivery_man_id);

        $this->paymentSave($client, $order)->assertStatus(200);

        $row = $this->row($order);
        $this->assertSame('courier_assigned', $row->status, 'F4.1F: V1 after the wallet payment.');
        $this->assertSame($legacy->id, (int) $row->delivery_man_id);
        $this->assertNull($row->search_started_at, 'No V2 with flag OFF.');
        $this->assertSame([], $this->notifier->sent);
    }

    public function test_flag_off_payment_save_computes_commission_f41c(): void
    {
        $this->flag(false);
        $this->createCommissionCity(23);
        $client = $this->createClient();
        $order = $this->orderSave($client, ['payment_type' => 'wallet', 'total_amount' => 3.89]);

        $this->paymentSave($client, $order, ['total_amount' => 3.89])->assertStatus(200);

        $payment = DB::table('payments')->where('order_id', $order->id)->first();
        $this->assertSame('paid', $payment->payment_status);
        $this->assertEqualsWithDelta(0.8947, (float) $payment->admin_commission, 1e-9);
        $this->assertEqualsWithDelta(2.9953, (float) $payment->delivery_man_commission, 1e-9, 'F4.1C: computed at payment-save.');
        $this->assertSame((int) $payment->id, (int) $this->row($order)->payment_id);
    }

    public function test_flag_off_container_runtime_has_no_effects(): void
    {
        $this->flag(false);
        $orchestrator = (new ReflectionProperty(AutoAssignV2Runtime::class, 'orchestrator'));
        $this->assertSame(AutoAssignV2SearchOrchestrator::class, get_class($orchestrator->getValue(app(AutoAssignV2Runtime::class))));
        $this->flag(true);
        $this->assertSame(AutoAssignV2EffectsOrchestrator::class, get_class($orchestrator->getValue(app(AutoAssignV2Runtime::class))));
    }

    // Flag ON: wallet start

    public function test_flag_on_order_save_wallet_neither_v1_nor_v2(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $this->createDriver(0.5);
        $order = $this->orderSave($client);

        $row = $this->row($order);
        $this->assertSame('create', $row->status);
        $this->assertNull($row->delivery_man_id, 'V1 not called before the wallet payment.');
        $this->assertNull($row->search_started_at, 'V2 not started before the wallet payment.');
    }

    public function test_flag_on_wallet_payment_starts_v2_and_emits_effects_once(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $a = $this->createDriver(0.5);
        $order = $this->orderSave($client);

        $this->paymentSave($client, $order)->assertStatus(200);

        $row = $this->row($order);
        $this->assertNotNull($row->search_started_at);
        $this->assertSame('courier_assigned', $row->status);
        $this->assertSame($a->id, (int) $row->delivery_man_id);
        $this->assertNotNull($row->assignment_proposed_at);
        $this->assertNotNull($row->assign_datetime, 'assign_datetime kept (admin "Assign date").');
        $this->assertSame(1, $this->proposalHistories($order));
        $key = json_decode(DB::table('order_histories')->where('order_id', $order->id)->where('history_type', 'courier_assigned')->value('history_data'), true)['v2_proposal_key'];
        $this->assertSame(sprintf('%d|%s|%d', $order->id, $row->assignment_proposed_at, $a->id), $key);

        $driverEvents = $this->sentTo($a->id);
        $this->assertCount(1, $driverEvents);
        $payload = $driverEvents[0]['data'];
        $this->assertSame($order->id, $payload['id']);
        $this->assertSame('courier_assigned', $payload['type']);
        $this->assertArrayHasKey('delivery_man_commission', $payload);
        $this->assertArrayNotHasKey('total_amount', $payload);
        $this->assertStringNotContainsStringIgnoringCase('cash', json_encode($payload));
        $this->assertStringNotContainsStringIgnoringCase('encaisser', json_encode($payload));
        $this->assertCount(1, $this->sentTo($client->id), 'Client informed once.');
    }

    /**
     * Production order #129 replica: payments.delivery_man_commission is computed (F4.1C) by payment-save BEFORE
     * the V2 start; the 3N-A push carries exactly that stored value.
     */
    public function test_flag_on_wallet_paid_commission_exists_before_v2_and_push_uses_it(): void
    {
        $this->flag(true);
        $this->createCommissionCity(23);
        $client = $this->createClient();
        $a = $this->createDriver(0.5);
        $order = $this->orderSave($client, ['total_amount' => 3.89]);
        $seenAtStart = null;
        $this->notifier->onSend = function () use ($order, &$seenAtStart) {
            $seenAtStart ??= DB::table('payments')->where('order_id', $order->id)->value('delivery_man_commission');
        };

        $this->paymentSave($client, $order, ['total_amount' => 3.89])->assertStatus(200);

        $stored = (float) DB::table('payments')->where('order_id', $order->id)->value('delivery_man_commission');
        $this->assertEqualsWithDelta(2.9953, $stored, 1e-9);
        $this->assertNotNull($seenAtStart, 'Commission already stored when the V2 proposal was notified.');
        $this->assertEqualsWithDelta(2.9953, (float) $seenAtStart, 1e-9);
        $row = $this->row($order);
        $this->assertNotNull($row->search_started_at, 'V2 started after the wallet payment.');
        $this->assertSame($a->id, (int) $row->delivery_man_id);
        $push = $this->sentTo($a->id);
        $this->assertCount(1, $push);
        $this->assertSame($stored, (float) $push[0]['data']['delivery_man_commission'], 'Push gain = payments.delivery_man_commission.');
    }

    /** No formula, no fallback: the push carries the stored column even when a formula would differ. */
    public function test_push_gain_is_payment_column_never_a_formula(): void
    {
        $this->flag(true);
        $this->createCommissionCity(23); // formula on total 10 would give 7.7
        $client = $this->createClient();
        $a = $this->createDriver(0.5);
        $order = $this->paidWalletOrder($client); // payments.delivery_man_commission = 7.5
        \Illuminate\Support\Facades\Auth::setUser($client);
        app(AutoAssignV2WalletStart::class)->startAfterWalletPayment($order);

        $push = $this->sentTo($a->id);
        $this->assertCount(1, $push);
        $this->assertSame(7.5, (float) $push[0]['data']['delivery_man_commission']);

        $noPayment = Order::findOrFail(DB::table('orders')->insertGetId(['status' => 'create', 'city_id' => self::CITY, 'client_id' => $client->id,
            'pickup_point' => json_encode($this->pickup()), 'total_amount' => 10, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]));
        $this->orderIds[] = $noPayment->id;
        app(AutoAssignV2WalletStart::class)->startAfterWalletPayment($noPayment);

        $events = array_values(array_filter($this->notifier->sent, fn ($n) => $n['data']['id'] === $noPayment->id && $n['user_id'] !== $client->id));
        $this->assertCount(1, $events, 'Proposal notified to the Driver.');
        $this->assertArrayNotHasKey('delivery_man_commission', $events[0]['data'], 'No payment row: no gain invented, no formula.');
    }

    /** Flag ON + F4.1F 'pending' wallet order: V1 never runs (order-save nor payment-save); V2 starts after payment. */
    public function test_flag_on_wallet_typed_pending_order_only_v2_after_payment(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $a = $this->createDriver(0.5);
        $order = $this->orderSave($client, ['payment_type' => 'wallet']);
        $this->assertSame('pending', $this->row($order)->status);
        $this->assertNull($this->row($order)->delivery_man_id, 'No V1 at order-save.');

        $this->paymentSave($client, $order)->assertStatus(200);

        $row = $this->row($order);
        $this->assertNotNull($row->search_started_at, 'V2 started.');
        $this->assertSame('courier_assigned', $row->status);
        $this->assertSame($a->id, (int) $row->delivery_man_id);
        $histories = DB::table('order_histories')->where('order_id', $order->id)->where('history_type', 'courier_assigned')->pluck('history_data');
        $this->assertCount(1, $histories, 'Single assignment: V1 did not compete.');
        $this->assertArrayHasKey('v2_proposal_key', json_decode($histories[0], true), 'The assignment is the V2 proposal.');
        $this->assertCount(1, $this->sentTo($a->id));
    }

    public function test_insufficient_wallet_never_starts_v2(): void
    {
        $this->flag(true);
        $client = $this->createClient(1.0);
        $this->createDriver(0.5);
        $order = $this->orderSave($client);

        $this->paymentSave($client, $order)->assertStatus(400);

        $this->assertNull($this->row($order)->search_started_at);
        $this->assertNull($this->row($order)->delivery_man_id);
        $this->assertSame([], $this->notifier->sent);
    }

    public function test_repeated_wallet_confirmation_is_idempotent_for_v2(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $a = $this->createDriver(0.5);
        $this->createDriver(1.0);
        $order = $this->orderSave($client);
        $this->paymentSave($client, $order)->assertStatus(200);
        $before = $this->row($order);

        $this->paymentSave($client, $order)->assertStatus(200); // HTTP retry

        $after = $this->row($order);
        $this->assertSame($before->search_started_at, $after->search_started_at, 'Never reset.');
        $this->assertSame('courier_assigned', $after->status, 'Status not reset to create.');
        $this->assertSame($a->id, (int) $after->delivery_man_id);
        $this->assertSame($before->assignment_proposed_at, $after->assignment_proposed_at);
        $this->assertSame(1, $this->proposalHistories($order));
        $this->assertCount(1, $this->sentTo($a->id));
        // Known payment debt (P8B B4, not fixed here): the wallet is debited by each payment-save call.
        $this->assertSame(2, DB::table('payments')->where('order_id', $order->id)->count());
    }

    public function test_repeated_wallet_confirmation_without_driver_never_restarts(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $order = $this->orderSave($client);
        $this->paymentSave($client, $order)->assertStatus(200);
        $before = $this->row($order);
        $createHistories = DB::table('order_histories')->where('order_id', $order->id)->where('history_type', 'create')->count();
        $this->assertSame('create', $before->status);
        $this->assertNotNull($before->search_started_at);

        $this->paymentSave($client, $order)->assertStatus(200); // retry while still searching

        $after = $this->row($order);
        $this->assertSame($before->search_started_at, $after->search_started_at);
        $this->assertSame($before->search_window_started_at, $after->search_window_started_at);
        $this->assertSame($createHistories, DB::table('order_histories')->where('order_id', $order->id)->where('history_type', 'create')->count(), 'No second start (no duplicate create history).');
    }

    public function test_no_driver_at_start_then_driver_on_proposes_with_effects_once(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $order = $this->orderSave($client);
        $this->paymentSave($client, $order)->assertStatus(200);
        $this->assertSame('create', $this->row($order)->status);
        $this->assertNotNull($this->row($order)->search_started_at);

        $b = $this->createDriver(0.5, ['is_available' => 0]);
        $this->as($b)->postJson('/api/driver-availability', ['is_available' => true])->assertOk();

        $this->assertSame($b->id, (int) $this->row($order)->delivery_man_id);
        $this->assertSame(1, $this->proposalHistories($order));
        $this->assertCount(1, $this->sentTo($b->id));
    }

    public function test_refusal_a_then_b_gets_its_own_effects_once(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->orderSave($client);
        $this->paymentSave($client, $order)->assertStatus(200);
        $this->assertSame($a->id, (int) $this->row($order)->delivery_man_id);

        $this->as($a)->post('/api/order-auto-assign', ['id' => $order->id, 'cancelled_delivery_man_ids' => [$a->id]])->assertOk();

        $this->assertSame($b->id, (int) $this->row($order)->delivery_man_id);
        $this->assertSame(2, $this->proposalHistories($order), 'Two distinct proposals, one history each.');
        $keys = DB::table('order_histories')->where('order_id', $order->id)->where('history_type', 'courier_assigned')->pluck('history_data')
            ->map(fn ($d) => json_decode($d, true)['v2_proposal_key'])->all();
        $this->assertCount(2, array_unique($keys));
        $this->assertCount(1, $this->sentTo($a->id), 'A only got its own proposal.');
        $this->assertCount(1, $this->sentTo($b->id), 'B got its own proposal once.');
        $this->assertSame('refused', DB::table('order_driver_exclusions')->where('order_id', $order->id)->where('delivery_man_id', $a->id)->value('reason'));
    }

    public function test_same_proposal_reprocessed_has_no_duplicate(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $a = $this->createDriver(0.5);
        $order = $this->orderSave($client);
        $this->paymentSave($client, $order)->assertStatus(200);

        $effects = new AutoAssignV2ProposalEffects();
        $this->assertFalse($effects->emitForCurrentProposal($order->id));
        $this->assertFalse($effects->emitForCurrentProposal($order->id));
        app(AutoAssignV2Runtime::class)->scanOnce(); // runner pass on the pending proposal

        $this->assertSame(1, $this->proposalHistories($order));
        $this->assertCount(1, $this->sentTo($a->id));
    }

    public function test_effect_failure_keeps_proposal_then_expiry_and_retry(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $a = $this->createDriver(0.5);
        $order = $this->orderSave($client);
        $this->notifier->fail = true;

        $this->paymentSave($client, $order)->assertStatus(200);

        $row = $this->row($order);
        $this->assertSame('courier_assigned', $row->status, 'Push failure never undoes the authoritative proposal.');
        $this->assertSame($a->id, (int) $row->delivery_man_id);
        $this->assertSame(1, $this->proposalHistories($order), 'Effect claimed (no retry storm), failure logged.');
        $this->assertStringContainsString('Auto-Assign V2 proposal notification failed', file_get_contents(storage_path('logs/laravel-' . date('Y-m-d') . '.log')));

        // Expiration (3I/3J) then retry (3K/3L) through the container runtime -> B with its own effects.
        $this->notifier->fail = false;
        $b = $this->createDriver(1.0);
        DB::table('orders')->where('id', $order->id)->update(['assignment_proposed_at' => Carbon::now()->subSeconds(90)->format('Y-m-d H:i:s')]);
        app(AutoAssignV2Runtime::class)->scanOnce();

        $this->assertSame($b->id, (int) $this->row($order)->delivery_man_id);
        $this->assertSame('expired', DB::table('order_driver_exclusions')->where('order_id', $order->id)->where('delivery_man_id', $a->id)->value('reason'));
        $this->assertCount(1, $this->sentTo($b->id));
    }

    // Not connected: online / PayTR / returns

    public function test_online_payment_never_starts_v2(): void
    {
        $this->flag(true);
        DB::table('app_settings')->update(['auto_assign' => 0]);
        $client = $this->createClient();
        $order = $this->orderSave($client, ['payment_type' => 'online']);
        $this->assertSame('pending', $this->row($order)->status);

        $this->paymentSave($client, $order, ['payment_type' => 'online', 'payment_status' => 'paid', 'is_online' => true])->assertStatus(200);

        $row = $this->row($order);
        $this->assertSame('create', $row->status, 'Legacy online path (create).');
        $this->assertNull($row->search_started_at, 'Client-declared online payment never starts V2.');
        $this->assertFalse(app(AutoAssignV2WalletStart::class)->handlesWalletPayment(Order::findOrFail($order->id)), 'Online paid is never a V2 start signal.');
        $this->assertSame([], $this->notifier->sent);
    }

    public function test_paytr_callback_never_starts_v2(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $order = $this->orderSave($client, ['payment_type' => 'online']);
        $oid = 990000000 + $order->id; // merchant_oid is an integer column
        DB::table('payments')->insert(['order_id' => $order->id, 'client_id' => $client->id, 'payment_type' => 'online',
            'payment_status' => 'pending', 'total_amount' => 10, 'merchant_oid' => $oid, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

        $this->post('/api/paytr-callback', ['status' => 'success', 'merchant_oid' => $oid])->assertStatus(200);

        $this->assertNull($this->row($order)->search_started_at, 'PayTR callback stays on the legacy path.');
        $this->assertSame([], $this->notifier->sent);
    }

    public function test_return_orders_are_not_held_by_v2(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $legacy = $this->createDriver(0.5);
        $original = $this->orderSave($client, ['status' => 'completed']);

        $return = $this->orderSave($client, ['cancelorderreturn' => 1, 'parent_order_id' => $original->id]);

        $this->assertSame($legacy->id, (int) $this->row($return)->delivery_man_id, 'Returns keep the legacy flow.');
        $this->assertNull($this->row($return)->search_started_at);
    }

    // Coverage of runtime call sites

    public function test_runtime_call_sites_resolve_the_runtime_through_the_container(): void
    {
        $family = array_map('realpath', array_merge(glob(app_path('Services/AutoAssignV2*.php')), [app_path('Services/AutoAssignEngineV2.php')]));
        $direct = [];
        foreach ([app_path(), base_path('routes')] as $root) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php' || in_array($file->getRealPath(), $family, true)) {
                    continue;
                }
                $content = file_get_contents($file->getPathname());
                if (preg_match('/new\s+(\\\\?App\\\\Services\\\\)?AutoAssignV2(Runtime|SearchOrchestrator|EffectsOrchestrator)\b/', $content)) {
                    $direct[] = $file->getPathname();
                }
            }
        }
        $this->assertSame([], $direct, 'No runtime path builds the runtime/orchestrator itself (container binding applies).');

        $this->assertMatchesRegularExpression('/app\(AutoAssignV2Runtime::class\)->onDriverRefusal/', file_get_contents(app_path('Http/Controllers/OrderController.php')));
        $this->assertMatchesRegularExpression('/app\(AutoAssignV2Runtime::class\)->onDriverBecameAvailable/', file_get_contents(app_path('Http/Controllers/API/DriverAvailabilityController.php')));
        $this->assertMatchesRegularExpression('/handle\(AutoAssignV2Runtime \$runtime\)/', file_get_contents(app_path('Console/Commands/AutoAssignV2RunCommand.php')));
        $this->assertMatchesRegularExpression('/app\(AutoAssignV2EffectsOrchestrator::class\)->tick/', file_get_contents(app_path('Services/AutoAssignV2WalletStart.php')));
    }

    // Real concurrency (child processes run the REAL code; DB notifications as evidence)

    private function race(string $op, array $args, Order $order, callable $parentCall): array
    {
        DB::unprepared('DROP TRIGGER IF EXISTS ' . self::SLOW_TRIGGER);
        DB::unprepared('CREATE TRIGGER ' . self::SLOW_TRIGGER . ' BEFORE UPDATE ON orders FOR EACH ROW BEGIN '
            . sprintf('IF NEW.id = %d THEN DO SLEEP(1.0); END IF;', $order->id) . ' END');

        $base = base_path();
        $code = <<<'PHP'
require getenv('V2T_BASE') . '/vendor/autoload.php';
$app = require getenv('V2T_BASE') . '/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.localtest');
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'veloxi_local_test') { exit(3); }
config(['mail.default' => 'array', 'auto_assign_v2.enabled' => true, 'cache.default' => 'file']);
$args = json_decode(getenv('V2T_ARGS'), true);
if (isset($args['auth'])) { Illuminate\Support\Facades\Auth::setUser(App\Models\User::findOrFail($args['auth'])); }
fwrite(STDOUT, "STARTING\n");
fflush(STDOUT);
$order = App\Models\Order::findOrFail($args['order']);
switch (getenv('V2T_OP')) {
    case 'start':
        $r = app(App\Services\AutoAssignV2WalletStart::class)->startAfterWalletPayment($order);
        $result = $r === null ? 'none' : $r->value;
        break;
    case 'effects':
        $result = (new App\Services\AutoAssignV2ProposalEffects())->emitForCurrentProposal($order->id) ? 'emitted' : 'skipped';
        break;
    case 'refuse':
        $result = app(App\Services\AutoAssignV2Runtime::class)->onDriverRefusal($order, App\Models\User::findOrFail($args['driver']))->value;
        break;
    default:
        $result = json_encode(app(App\Services\AutoAssignV2Runtime::class)->scanOnce());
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
        usleep(350_000);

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

    /** Wallet-paid V2-ready order (payment row server-confirmed), created directly (no HTTP). */
    private function paidWalletOrder(User $client): Order
    {
        $id = DB::table('orders')->insertGetId(['status' => 'create', 'city_id' => self::CITY, 'client_id' => $client->id,
            'pickup_point' => json_encode($this->pickup()), 'total_amount' => 10, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        $this->orderIds[] = $id;
        $paymentId = DB::table('payments')->insertGetId(['order_id' => $id, 'client_id' => $client->id, 'payment_type' => 'wallet',
            'payment_status' => 'paid', 'total_amount' => 10, 'delivery_man_commission' => 7.5, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        DB::table('orders')->where('id', $id)->update(['payment_id' => $paymentId]);

        return Order::findOrFail($id);
    }

    /** Driver DB notifications of type courier_assigned for this order (OrderNotification channel). */
    private function dbProposalNotifications(User $driver, Order $order): int
    {
        return DB::table('notifications')->where('notifiable_id', $driver->id)->where('data', 'like', '%"id":' . $order->id . ',%')
            ->where('data', 'like', '%"type":"courier_assigned"%')->count();
    }

    public function test_concurrent_wallet_confirmations_single_start_single_effect(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $a = $this->createDriver(0.5);
        $order = $this->paidWalletOrder($client);
        $this->app->forgetInstance(AutoAssignV2ProposalNotifier::class); // real notifier (DB channel) in both processes
        \Illuminate\Support\Facades\Auth::setUser($client);

        [$child, $parent] = $this->race('start', ['order' => $order->id, 'auth' => $client->id], $order,
            fn () => app(AutoAssignV2WalletStart::class)->startAfterWalletPayment(Order::findOrFail($order->id)));

        $this->assertSame('courier_assigned', $this->row($order)->status);
        $this->assertSame(1, $this->proposalHistories($order));
        $this->assertSame(1, $this->dbProposalNotifications($a, $order));
        $this->assertSame(1, (int) $this->row($order)->search_retry_count, 'Single start, single attempt.');
    }

    public function test_concurrent_effect_handlers_emit_once(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $a = $this->createDriver(0.5);
        $order = $this->paidWalletOrder($client);
        (new AutoAssignV2SearchOrchestrator())->tick($order); // proposal without effects (plain orchestrator)
        $this->assertSame(0, $this->proposalHistories($order));
        $this->app->forgetInstance(AutoAssignV2ProposalNotifier::class);

        [$child, $parent] = $this->race('effects', ['order' => $order->id], $order,
            fn () => (new AutoAssignV2ProposalEffects())->emitForCurrentProposal($order->id));

        $this->assertSame(1, (int) ($child === 'emitted') + (int) $parent, 'Exactly one handler claimed the proposal.');
        $this->assertSame(1, $this->proposalHistories($order));
        $this->assertSame(1, $this->dbProposalNotifications($a, $order));
    }

    public function test_concurrent_start_and_driver_on_single_proposal(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $b = $this->createDriver(0.5, ['is_available' => 0]);
        $order = $this->paidWalletOrder($client);
        $this->app->forgetInstance(AutoAssignV2ProposalNotifier::class);
        \Illuminate\Support\Facades\Auth::setUser($client);

        [$child, $parent] = $this->race('start', ['order' => $order->id, 'auth' => $client->id], $order, function () use ($b) {
            DB::table('users')->where('id', $b->id)->update(['is_available' => 1]);

            return app(AutoAssignV2Runtime::class)->onDriverBecameAvailable(User::findOrFail($b->id));
        });

        $this->assertSame('courier_assigned', $this->row($order)->status);
        $this->assertSame($b->id, (int) $this->row($order)->delivery_man_id);
        $this->assertSame(1, $this->proposalHistories($order));
        $this->assertSame(1, $this->dbProposalNotifications($b, $order));
    }

    public function test_concurrent_start_and_runner_single_proposal(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $a = $this->createDriver(0.5);
        $order = $this->paidWalletOrder($client);
        $this->app->forgetInstance(AutoAssignV2ProposalNotifier::class);
        \Illuminate\Support\Facades\Auth::setUser($client);

        [$child, $parent] = $this->race('start', ['order' => $order->id, 'auth' => $client->id], $order,
            fn () => app(AutoAssignV2Runtime::class)->scanOnce());

        $this->assertSame('courier_assigned', $this->row($order)->status);
        $this->assertSame(1, $this->proposalHistories($order));
        $this->assertSame(1, $this->dbProposalNotifications($a, $order));
    }

    public function test_concurrent_refusal_retry_and_effect_handler(): void
    {
        $this->flag(true);
        $client = $this->createClient();
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->paidWalletOrder($client);
        $this->app->forgetInstance(AutoAssignV2ProposalNotifier::class);
        \Illuminate\Support\Facades\Auth::setUser($client);
        app(AutoAssignV2WalletStart::class)->startAfterWalletPayment($order);
        $this->assertSame($a->id, (int) $this->row($order)->delivery_man_id);

        [$child, $parent] = $this->race('refuse', ['order' => $order->id, 'driver' => $a->id], $order,
            fn () => (new AutoAssignV2ProposalEffects())->emitForCurrentProposal($order->id));

        $this->assertSame($b->id, (int) $this->row($order)->delivery_man_id);
        $this->assertSame(2, $this->proposalHistories($order), 'A and B: one history per proposal.');
        $this->assertSame(1, $this->dbProposalNotifications($a, $order), 'A notified only for its own proposal.');
        $this->assertSame(1, $this->dbProposalNotifications($b, $order), 'B notified once.');
    }
}
