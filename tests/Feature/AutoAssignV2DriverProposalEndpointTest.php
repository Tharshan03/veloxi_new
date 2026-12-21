<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\AutoAssignEngineV2;
use App\Services\AutoAssignV2Runtime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Auto-Assign V2 — Phase 3N-D: 120 s product timeout + READ-ONLY GET /api/driver-proposal/{order}.
 *
 * veloxi_local_test only, no DatabaseTransactions (committed fixtures, real child process for the
 * race). Feature flag OFF and no player_id on fixtures: no proposal effect, no push, no e-mail.
 * The product timeout is NOT overridden here (current app_settings value = 120); other V2 settings
 * are pinned and restored. Fixtures are deleted in tearDown().
 */
class AutoAssignV2DriverProposalEndpointTest extends TestCase
{
    private const CITY = 991104;

    private const PICKUP_LAT = 48.9;

    private const PICKUP_LNG = 2.4;

    private const S = '2026-10-02 10:30:00';

    private const SLOW_TRIGGER = 'v2t_driver_proposal_orders_slow';

    private const PENDING_KEYS = ['state', 'order_id', 'delivery_man_commission', 'pickup_distance_km', 'expires_at', 'server_now', 'remaining_ms', 'timeout_seconds'];

    private array $userIds = [];

    private array $orderIds = [];

    private array $tokens = [];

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

        config(['mail.default' => 'array', 'cache.default' => 'file', 'auto_assign_v2.enabled' => false]);
        $columns = ['max_active_orders', 'gps_max_age_minutes', 'close_driver_tolerance_meters', 'assignment_response_timeout_seconds',
            'initial_search_radius_km', 'search_radius_step_km', 'max_search_radius_km', 'auto_assign_retry_interval_seconds',
            'max_initial_search_duration_minutes', 'auto_assign', 'distance', 'distance_unit'];
        $this->settingsBackup = (array) DB::table('app_settings')->select(array_merge(['id'], $columns))->first();
        DB::table('app_settings')->update([ // product timeout deliberately left untouched (120)
            'max_active_orders' => 5, 'gps_max_age_minutes' => 5, 'close_driver_tolerance_meters' => 500,
            'initial_search_radius_km' => 2, 'search_radius_step_km' => 1, 'max_search_radius_km' => 7,
            'auto_assign_retry_interval_seconds' => 30, 'max_initial_search_duration_minutes' => 15,
            'auto_assign' => 1, 'distance' => 60, 'distance_unit' => 'km',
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
        Cache::lock(AutoAssignV2Runtime::LOCK_NAME)->forceRelease();

        parent::tearDown();
    }

    // Fixtures

    private function createUser(string $type, array $overrides = []): User
    {
        $suffix = uniqid('dp_', true);
        $now = Carbon::now();
        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Proposal ' . $type, 'email' => $suffix . '@example.test', 'username' => $suffix, 'contact_number' => '+33600000000',
            'password' => 'not-a-real-hash', 'user_type' => $type, 'status' => 1, 'city_id' => self::CITY, 'player_id' => null,
            'created_at' => $now, 'updated_at' => $now,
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

    /** V2 order proposed to $driver at the stored instant $proposedAt (wallet payment with frozen commission). */
    private function proposedOrder(User $client, ?User $driver, string $proposedAt, array $overrides = [], bool $withPayment = true): Order
    {
        $pickup = ['latitude' => sprintf('%.12F', self::PICKUP_LAT), 'longitude' => sprintf('%.12F', self::PICKUP_LNG),
            'address' => '12 rue Secrète, Paris', 'contact_number' => '+33611111111'];
        $id = DB::table('orders')->insertGetId(array_merge([
            'status' => $driver === null ? 'create' : 'courier_assigned', 'city_id' => self::CITY, 'client_id' => $client->id,
            'delivery_man_id' => $driver?->id, 'assignment_proposed_at' => $driver === null ? null : $proposedAt,
            'pickup_point' => json_encode($pickup), 'delivery_point' => json_encode(['latitude' => '48.95', 'longitude' => '2.45', 'address' => '1 avenue Livraison']),
            'total_amount' => 42.0, 'search_started_at' => Carbon::parse($proposedAt)->subSeconds(5), 'search_window_started_at' => Carbon::parse($proposedAt)->subSeconds(5),
            'search_last_attempt_at' => $proposedAt, 'search_retry_count' => 1, 'search_radius_current' => 2, 'search_status' => 'searching',
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ], $overrides));
        $this->orderIds[] = $id;
        if ($withPayment) {
            $paymentId = DB::table('payments')->insertGetId(['order_id' => $id, 'client_id' => $client->id, 'payment_type' => 'wallet',
                'payment_status' => 'paid', 'total_amount' => 42.0, 'admin_commission' => 34.5, 'delivery_man_fee' => 7.5,
                'delivery_man_commission' => 7.5, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            DB::table('orders')->where('id', $id)->update(['payment_id' => $paymentId]);
        }

        return Order::findOrFail($id);
    }

    private function token(User $user): string
    {
        return $this->tokens[$user->id] ??= $user->createToken('phase3nd-test')->plainTextToken;
    }

    private function proposal(User $user, int $orderId, string $query = '')
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer ' . $this->token($user))->getJson("/api/driver-proposal/{$orderId}{$query}");
    }

    private function at(string $instant): void
    {
        Carbon::setTestNow(Carbon::parse($instant));
    }

    /** Engine authority, for consistency checks. */
    private function expired(int $orderId, Carbon $now): bool
    {
        return (new AutoAssignEngineV2())->isProposalExpired(Order::findOrFail($orderId), $now);
    }

    private static function assertNoBusinessLeak(string $json): void
    {
        foreach (['total_amount', 'admin_commission', 'cash', 'amount_to_collect', 'payment', 'client', 'address', 'contact', 'phone',
            '+336', '34.5', 'Secrète', 'Livraison', 'delivery_point', 'pickup_point', 'delivery_man_id'] as $forbidden) {
            self::assertStringNotContainsStringIgnoringCase($forbidden, $json, "Response must not contain '{$forbidden}'.");
        }
    }

    // 1. Product timeout = 120 s (single source)

    public function test_product_timeout_default_is_120_in_migration_db_and_engine(): void
    {
        $migration = file_get_contents(database_path('migrations/2026_09_26_194948_add_auto_assign_v2_settings_to_app_settings_table.php'));
        $this->assertStringContainsString("unsignedInteger('assignment_response_timeout_seconds')->default(120)", $migration);
        $this->assertStringNotContainsString("assignment_response_timeout_seconds')->default(60)", $migration);

        $column = DB::selectOne("SELECT COLUMN_DEFAULT AS d FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'app_settings' AND COLUMN_NAME = 'assignment_response_timeout_seconds'");
        $this->assertSame('120', (string) $column->d, 'Real SQL default of the local test DB.');
        $this->assertSame(120, (int) DB::table('app_settings')->value('assignment_response_timeout_seconds'));
        $this->assertSame(120, (new AutoAssignEngineV2())->assignmentResponseTimeoutSeconds());
        $this->assertSame(1, AutoAssignEngineV2::PROPOSED_AT_STORAGE_MARGIN_SECONDS, 'DATETIME(0) compensation unchanged.');
    }

    // 2. PENDING (owner)

    public function test_pending_payload_is_exact_for_the_proposed_driver(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $order = $this->proposedOrder($client, $a, self::S);
        $this->at('2026-10-02 10:30:45');
        DB::table('users')->where('id', $a->id)->update(['last_location_update_at' => Carbon::now()]);

        $response = $this->proposal($a, $order->id);

        $response->assertOk();
        $json = $response->json();
        $this->assertSame(self::PENDING_KEYS, array_keys($json), 'No other field.');
        $driver = User::findOrFail($a->id);
        $this->assertEquals([
            'state' => 'PENDING',
            'order_id' => $order->id,
            'delivery_man_commission' => 7.5,
            'pickup_distance_km' => round(AutoAssignEngineV2::distanceKm((float) $driver->latitude, (float) $driver->longitude, self::PICKUP_LAT, self::PICKUP_LNG), 2),
            'expires_at' => '2026-10-02T10:32:01.000Z',
            'server_now' => '2026-10-02T10:30:45.000Z',
            'remaining_ms' => 76000,
            'timeout_seconds' => 120,
        ], $json);
        $this->assertEqualsWithDelta(0.5, $json['pickup_distance_km'], 0.01);
        self::assertNoBusinessLeak($response->getContent());
    }

    public function test_remaining_time_counts_down_from_the_server_deadline_and_never_resets(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $order = $this->proposedOrder($client, $a, self::S);

        $remaining = [];
        foreach (['2026-10-02 10:30:00', '2026-10-02 10:30:45', '2026-10-02 10:30:46', '2026-10-02 10:31:50', '2026-10-02 10:32:00.500'] as $instant) {
            $this->at($instant);
            $json = $this->proposal($a, $order->id)->json();
            $this->assertSame('PENDING', $json['state']);
            $this->assertSame('2026-10-02T10:32:01.000Z', $json['expires_at'], 'Same deadline on every call.');
            $remaining[] = $json['remaining_ms'];
        }

        $this->assertSame([121000, 76000, 75000, 11000, 500], $remaining, 'T0 ~121 s, T+45 ~76 s, strictly decreasing, never reset to 120.');
    }

    public function test_endpoint_state_matches_3i_at_the_datetime0_boundary(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $order = $this->proposedOrder($client, $a, self::S);

        foreach (['2026-10-02 10:30:00', '2026-10-02 10:31:00', '2026-10-02 10:32:00', '2026-10-02 10:32:00.999999',
            '2026-10-02 10:32:01', '2026-10-02 10:32:01.000001', '2026-10-02 10:32:01.5', '2026-10-02 10:32:05'] as $instant) {
            $this->at($instant);
            $state = $this->proposal($a, $order->id)->json('state');
            $this->assertSame($this->expired($order->id, Carbon::now()) ? 'EXPIRED' : 'PENDING', $state, "Endpoint and 3I disagree at {$instant}.");
        }
        $this->at('2026-10-02 10:32:01');
        $this->assertSame(0, $this->proposal($a, $order->id)->json('remaining_ms'), 'Valid AT the boundary, 0 ms left.');
        $this->at('2026-10-02 10:32:01.000001');
        $this->assertSame(['state' => 'EXPIRED'], $this->proposal($a, $order->id)->json(), 'Expired 1 µs after, no data.');
    }

    public function test_endpoint_uses_the_current_setting_not_a_hardcoded_120(): void
    {
        DB::table('app_settings')->update(['assignment_response_timeout_seconds' => 90]);
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $order = $this->proposedOrder($client, $a, self::S);
        $this->at('2026-10-02 10:30:45');

        $json = $this->proposal($a, $order->id)->json();

        $this->assertSame(90, $json['timeout_seconds']);
        $this->assertSame('2026-10-02T10:31:31.000Z', $json['expires_at']);
        $this->assertSame(46000, $json['remaining_ms']);
    }

    // 3. Distance

    public function test_stale_or_missing_gps_gives_null_distance_without_invalidating_the_proposal(): void
    {
        $client = $this->createUser('client');
        $stale = $this->createDriver(0.5);
        $noGps = $this->createDriver(0.7, ['latitude' => null, 'longitude' => null, 'last_location_update_at' => null]);
        $this->at('2026-10-02 10:30:45');
        DB::table('users')->where('id', $stale->id)->update(['last_location_update_at' => Carbon::now()->subMinutes(6)]); // > gps_max_age_minutes
        $o1 = $this->proposedOrder($client, $stale, self::S);
        $o2 = $this->proposedOrder($client, $noGps, self::S);
        $o3 = $this->proposedOrder($client, $stale, self::S, ['pickup_point' => json_encode(['address' => 'no coordinates'])]);

        foreach ([[$stale, $o1], [$noGps, $o2], [$stale, $o3]] as [$driver, $order]) {
            $json = $this->proposal($driver, $order->id)->json();
            $this->assertSame('PENDING', $json['state']);
            $this->assertNull($json['pickup_distance_km']);
            $this->assertSame(76000, $json['remaining_ms']);
        }
    }

    public function test_missing_payment_gives_null_gain_never_an_invented_one(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $order = $this->proposedOrder($client, $a, self::S, [], false);
        $this->at('2026-10-02 10:30:45');

        $json = $this->proposal($a, $order->id)->json();

        $this->assertSame('PENDING', $json['state']);
        $this->assertNull($json['delivery_man_commission']);
    }

    public function test_gain_is_exactly_the_payment_commission_never_a_formula(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $order = $this->proposedOrder($client, $a, self::S, [], false);
        // Deliberately inconsistent with any formula on total_amount (42.0): only payments.delivery_man_commission counts.
        $paymentId = DB::table('payments')->insertGetId(['order_id' => $order->id, 'client_id' => $client->id, 'payment_type' => 'wallet',
            'payment_status' => 'paid', 'total_amount' => 42.0, 'admin_commission' => 1.0, 'delivery_man_fee' => 2.0,
            'delivery_man_commission' => 2.9953, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        DB::table('orders')->where('id', $order->id)->update(['payment_id' => $paymentId]);
        $this->at('2026-10-02 10:30:45');

        $json = $this->proposal($a, $order->id)->json();
        $this->assertSame('PENDING', $json['state']);
        $this->assertSame(2.9953, $json['delivery_man_commission'], 'payments.delivery_man_commission as stored, never recalculated.');

        DB::table('payments')->where('id', $paymentId)->update(['delivery_man_commission' => 0]);
        // JSON has one number type: PHP 0.0 is emitted as `0`, so assert the wire value, not a PHP float type.
        $zero = $this->proposal($a, $order->id);
        $this->assertStringContainsString('"delivery_man_commission":0,', $zero->getContent(), 'A stored 0 stays 0 (no fallback).');
        $this->assertNotNull($zero->json()['delivery_man_commission']);
        $this->assertEquals(0, $zero->json()['delivery_man_commission']);
    }

    // 4. Non-PENDING states carry no data

    public function test_wrong_driver_gets_state_only_even_with_forged_identity_in_query(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->proposedOrder($client, $b, self::S);
        $this->at('2026-10-02 10:30:45');

        $response = $this->proposal($a, $order->id, '?delivery_man_id=' . $b->id . '&user_id=' . $b->id);

        $response->assertOk();
        $this->assertSame(['state' => 'WRONG_DRIVER'], $response->json());
        $this->assertSame('{"state":"WRONG_DRIVER"}', $response->getContent());
    }

    public function test_terminal_and_non_proposal_states_are_not_pending_without_data(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $this->at('2026-10-02 10:30:45');
        foreach (['active', 'completed', 'cancelled', 'draft', 'create', 'courier_picked_up'] as $status) {
            $order = $this->proposedOrder($client, $a, self::S, ['status' => $status]);
            $this->assertSame('{"state":"NOT_PENDING"}', $this->proposal($a, $order->id)->getContent(), $status);
        }
        $searching = $this->proposedOrder($client, null, self::S); // released, back in search
        $this->assertSame('{"state":"NOT_PENDING"}', $this->proposal($a, $searching->id)->getContent());
        $this->assertSame('{"state":"NOT_PENDING"}', $this->proposal($a, 999999999)->getContent(), 'Unknown order.');
    }

    public function test_legacy_order_is_not_v2_without_data(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $legacy = $this->proposedOrder($client, $a, self::S, ['assignment_proposed_at' => null, 'search_started_at' => null,
            'search_window_started_at' => null, 'search_last_attempt_at' => null, 'search_status' => null, 'search_retry_count' => 0, 'search_radius_current' => null]);

        $this->assertSame('{"state":"NOT_V2"}', $this->proposal($a, $legacy->id)->getContent());
        $this->assertSame('courier_assigned', DB::table('orders')->where('id', $legacy->id)->value('status'), 'Legacy untouched.');
    }

    public function test_non_driver_and_inactive_driver_are_forbidden(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $inactive = $this->createDriver(0.6, ['status' => 0]);
        $order = $this->proposedOrder($client, $a, self::S);
        $this->at('2026-10-02 10:30:45');

        $this->proposal($client, $order->id)->assertStatus(403);
        $this->proposal($inactive, $order->id)->assertStatus(403);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/driver-proposal/' . $order->id)->assertStatus(401);
    }

    // 5. Read-only

    public function test_endpoint_is_strictly_read_only(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $pending = $this->proposedOrder($client, $a, self::S);
        $other = $this->proposedOrder($client, $b, self::S);
        $this->at('2026-10-02 10:32:30'); // pending one is now EXPIRED: still nothing may be released by a read
        foreach ([$a, $b] as $u) {
            $this->token($u);
        }
        $snapshot = function () use ($pending, $other, $a, $b) {
            return [
                DB::table('orders')->whereIn('id', [$pending->id, $other->id])->orderBy('id')->get()->toArray(),
                DB::table('users')->whereIn('id', [$a->id, $b->id])->orderBy('id')->get()->toArray(),
                DB::table('payments')->whereIn('order_id', [$pending->id, $other->id])->orderBy('id')->get()->toArray(),
                DB::table('order_driver_exclusions')->count(), DB::table('order_histories')->count(),
                DB::table('notifications')->count(), DB::table('jobs')->count(), DB::table('wallets')->count(),
            ];
        };
        $before = $snapshot();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->assertSame('EXPIRED', $this->proposal($a, $pending->id)->json('state'));
        $this->assertSame('WRONG_DRIVER', $this->proposal($a, $other->id)->json('state'));
        $this->at('2026-10-02 10:30:45');
        $this->assertSame('PENDING', $this->proposal($b, $other->id)->json('state'));

        $writes = array_values(array_filter(DB::getQueryLog(), fn ($q) => !preg_match('/^\s*select\b/i', $q['query'])));
        DB::disableQueryLog();
        foreach ($writes as $write) {
            // Only framework bookkeeping of the existing middlewares: Sanctum last_used_at, assign_user_role (Spatie role).
            $this->assertMatchesRegularExpression('/^(update `personal_access_tokens`|insert into `model_has_roles`)/i', $write['query'], 'Only auth middleware bookkeeping may write.');
        }
        $this->assertEquals($before, $snapshot(), 'Orders, Drivers, payments, exclusions, histories, notifications unchanged (even when EXPIRED).');
    }

    // 6. Runner and refusal with the 120 s product timeout

    public function test_refusal_at_t_plus_10_proposes_b_immediately(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $this->at('2026-10-02 10:30:10');
        foreach ([$a, $b] as $d) {
            DB::table('users')->where('id', $d->id)->update(['last_location_update_at' => Carbon::now()]);
        }
        $order = $this->proposedOrder($client, $a, self::S);
        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer ' . $this->token($a))
            ->postJson('/api/order-auto-assign', ['id' => $order->id, 'cancelled_delivery_man_ids' => [$a->id]])->assertOk();

        $row = DB::table('orders')->where('id', $order->id)->first();
        $this->assertSame($b->id, (int) $row->delivery_man_id, 'B proposed immediately, 110 s before A would have expired.');
        $this->assertSame('2026-10-02 10:30:10', $row->assignment_proposed_at);
        $this->assertSame('refused', DB::table('order_driver_exclusions')->where('order_id', $order->id)->where('delivery_man_id', $a->id)->value('reason'));
        $this->assertSame('{"state":"WRONG_DRIVER"}', $this->proposal($a, $order->id)->getContent());
        $jsonB = $this->proposal($b, $order->id)->json();
        $this->assertSame('PENDING', $jsonB['state']);
        $this->assertSame('2026-10-02T10:32:11.000Z', $jsonB['expires_at'], "B's own 120 s window.");
        $this->assertSame(121000, $jsonB['remaining_ms']);
    }

    public function test_runner_keeps_a_before_120s_and_moves_to_b_after_expiry(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $order = $this->proposedOrder($client, $a, self::S);
        $refresh = function () use ($a, $b) {
            foreach ([$a, $b] as $d) {
                DB::table('users')->where('id', $d->id)->update(['last_location_update_at' => Carbon::now()]);
            }
        };

        // T+100 s: a 60 s rule would have released A; the 120 s product rule keeps it.
        $this->at('2026-10-02 10:31:40');
        $refresh();
        app(AutoAssignV2Runtime::class)->scanOnce();
        $this->assertSame($a->id, (int) DB::table('orders')->where('id', $order->id)->value('delivery_man_id'));
        $this->assertSame(21000, $this->proposal($a, $order->id)->json('remaining_ms'));

        // Just past the 3I boundary, before any runner pass: DB still says A, endpoint already says EXPIRED.
        $this->at('2026-10-02 10:32:01.5');
        $this->assertSame('{"state":"EXPIRED"}', $this->proposal($a, $order->id)->getContent());
        $this->assertSame($a->id, (int) DB::table('orders')->where('id', $order->id)->value('delivery_man_id'));

        // Runner pass: 3J release + exclusion of A, 3K immediate retry -> B.
        $this->at('2026-10-02 10:32:02');
        $refresh();
        app(AutoAssignV2Runtime::class)->scanOnce();
        $this->assertSame($b->id, (int) DB::table('orders')->where('id', $order->id)->value('delivery_man_id'));
        $this->assertSame('expired', DB::table('order_driver_exclusions')->where('order_id', $order->id)->where('delivery_man_id', $a->id)->value('reason'));
        $this->assertSame('{"state":"WRONG_DRIVER"}', $this->proposal($a, $order->id)->getContent());
        $this->assertSame('2026-10-02T10:34:03.000Z', $this->proposal($b, $order->id)->json('expires_at'));
    }

    // 7. Real concurrency: A refuses (child) while A and B poll the endpoint (parent)

    public function test_polling_during_refusal_and_reproposal_never_mixes_proposals(): void
    {
        $client = $this->createUser('client');
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $proposedA = Carbon::now()->subSeconds(10)->format('Y-m-d H:i:s');
        $order = $this->proposedOrder($client, $a, $proposedA);
        $deadlineA = Carbon::parse($proposedA, 'UTC')->addSeconds(121)->format('Y-m-d\TH:i:s.v\Z');
        $this->token($a);
        $this->token($b);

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
config(['mail.default' => 'array', 'auto_assign_v2.enabled' => false, 'cache.default' => 'file']);
fwrite(STDOUT, "STARTING\n");
fflush(STDOUT);
$order = App\Models\Order::findOrFail((int) getenv('V2T_ORDER'));
$driver = App\Models\User::findOrFail((int) getenv('V2T_DRIVER'));
$result = app(App\Services\AutoAssignV2Runtime::class)->onDriverRefusal($order, $driver)->value;
fwrite(STDOUT, 'RESULT:' . $result . "\nDONE_AT:" . sprintf('%.6F', microtime(true)) . "\n");
PHP;
        $env = array_merge(getenv(), ['V2T_BASE' => $base, 'V2T_ORDER' => (string) $order->id, 'V2T_DRIVER' => (string) $a->id]);
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $base, $env);
        $this->assertIsResource($process);
        $line = fgets($pipes[1]);
        if (trim((string) $line) !== 'STARTING') {
            $this->fail('Child did not start: ' . $line . stream_get_contents($pipes[2]));
        }
        stream_set_blocking($pipes[1], false);

        $started = microtime(true);
        $seen = ['A' => [], 'B' => []];
        $slowest = 0.0;
        $out = '';
        while (microtime(true) - $started < 4.0) {
            foreach (['A' => $a, 'B' => $b] as $who => $user) {
                $t = microtime(true);
                $json = $this->proposal($user, $order->id)->json();
                $slowest = max($slowest, microtime(true) - $t);
                $seen[$who][] = $json;
            }
            $out .= (string) stream_get_contents($pipes[1]);
            if (str_contains($out, 'DONE_AT') && count($seen['A']) > 3) {
                break;
            }
            usleep(50_000);
        }
        stream_set_blocking($pipes[1], true);
        $out .= stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), 'Child failed: ' . $errors . $out);
        DB::unprepared('DROP TRIGGER IF EXISTS ' . self::SLOW_TRIGGER);
        $this->assertSame(1, preg_match('/RESULT:(\S+)\s+DONE_AT:([0-9.]+)/', $out, $m), $out);
        $this->assertSame('released_refused', $m[1]);
        $this->assertGreaterThan($started, (float) $m[2], 'Real overlap.');

        $row = DB::table('orders')->where('id', $order->id)->first();
        $this->assertSame($b->id, (int) $row->delivery_man_id);
        $deadlineB = Carbon::parse($row->assignment_proposed_at, 'UTC')->addSeconds(121)->format('Y-m-d\TH:i:s.v\Z');

        // A: own PENDING (A's deadline) until the release commits, then never again; never any B data.
        $sawNonPending = false;
        foreach ($seen['A'] as $json) {
            if ($json['state'] === 'PENDING') {
                $this->assertFalse($sawNonPending, 'A went back to PENDING after losing the proposal.');
                $this->assertSame($deadlineA, $json['expires_at']);
                $this->assertSame(self::PENDING_KEYS, array_keys($json));
            } else {
                $sawNonPending = true;
                $this->assertContains($json, [['state' => 'WRONG_DRIVER'], ['state' => 'NOT_PENDING']]);
            }
        }
        $this->assertSame('PENDING', $seen['A'][0]['state'], 'Reads are not blocked by the release lock (committed snapshot).');
        // Final state read AFTER the child finished (the last loop sample may fall between the release commit
        // and B's proposal commit, where NOT_PENDING is legitimate).
        $this->assertSame(['state' => 'WRONG_DRIVER'], $this->proposal($a, $order->id)->json());

        // B: WRONG_DRIVER / NOT_PENDING before its own proposal, then PENDING with B's deadline only.
        foreach ($seen['B'] as $json) {
            if ($json['state'] === 'PENDING') {
                $this->assertSame($deadlineB, $json['expires_at'], "B never sees A's deadline.");
            } else {
                $this->assertContains($json, [['state' => 'WRONG_DRIVER'], ['state' => 'NOT_PENDING']]);
            }
        }
        $finalB = $this->proposal($b, $order->id)->json();
        $this->assertSame('PENDING', $finalB['state']);
        $this->assertSame($deadlineB, $finalB['expires_at']);
        $this->assertLessThan(0.9, $slowest, 'Endpoint never waits for the order lock (SLEEP 1 s).');
    }
}
