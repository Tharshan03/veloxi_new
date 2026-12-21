<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Auto-Assign V2 — Phase 3E: POST /api/driver-location.
 *
 * Runs ONLY against the local test database (veloxi_local_test). Every test is wrapped
 * in a transaction that is rolled back: fixtures, tokens and updates never persist.
 */
class DriverLocationEndpointTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = '/api/driver-location';

    private const FINANCIAL_TABLES = ['payments', 'wallets', 'wallet_histories', 'withdraw_requests', 'orders'];

    private Carbon $now;

    /**
     * Always boot on the local test environment, never on .env (production/staging credentials).
     */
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

        $this->now = Carbon::parse('2026-09-28 12:00:00');
        Carbon::setTestNow($this->now);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createUser(array $overrides = []): User
    {
        $suffix = uniqid('locv2_', true);

        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Location V2 test user',
            'email' => $suffix . '@example.test',
            'username' => $suffix,
            'password' => 'not-a-real-hash',
            'user_type' => 'delivery_man',
            'status' => 1,
            'email_verified_at' => '2026-01-01 00:00:00',
            'otp_verify_at' => '2026-01-01 00:00:00',
            'document_verified_at' => '2026-01-01 00:00:00',
            'is_available' => 0,
            'city_id' => 1,
            'vehicle_id' => 1,
            'latitude' => '10.5',
            'longitude' => '20.5',
            'last_location_update_at' => '2026-01-01 00:00:00',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ], $overrides));

        return User::findOrFail($id);
    }

    /**
     * Real Sanctum token (rolled back with the transaction) through the full middleware stack.
     */
    private function authenticate(User $user): void
    {
        $this->withHeader('Authorization', 'Bearer ' . $user->createToken('phase3e-test')->plainTextToken);
    }

    private function row(int $id): array
    {
        return (array) DB::table('users')->where('id', $id)->first();
    }

    /**
     * Every users column except the three this endpoint owns (+ Eloquent's updated_at).
     */
    private function untouchedColumns(int $id): array
    {
        return array_diff_key($this->row($id), array_flip(['latitude', 'longitude', 'last_location_update_at', 'updated_at']));
    }

    private function financialSnapshot(): string
    {
        $snapshot = [];
        foreach (self::FINANCIAL_TABLES as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get();
        }

        return json_encode($snapshot);
    }

    // Authorization

    public function test_unauthenticated_is_rejected(): void
    {
        $this->postJson(self::URL, ['latitude' => 48.85, 'longitude' => 2.35])->assertStatus(401);
    }

    public function test_client_is_forbidden(): void
    {
        $client = $this->createUser(['user_type' => 'client']);
        $before = $this->row($client->id);
        $this->authenticate($client);

        $this->postJson(self::URL, ['latitude' => 48.85, 'longitude' => 2.35])->assertStatus(403);
        $this->assertSame($before, $this->row($client->id));
    }

    public function test_admin_is_forbidden(): void
    {
        $admin = $this->createUser(['user_type' => 'admin']);
        $before = $this->row($admin->id);
        $this->authenticate($admin);

        $this->postJson(self::URL, ['latitude' => 48.85, 'longitude' => 2.35])->assertStatus(403);
        $this->assertSame($before, $this->row($admin->id));
    }

    public function test_inactive_driver_is_forbidden(): void
    {
        $driver = $this->createUser(['status' => 0]);
        $before = $this->row($driver->id);
        $this->authenticate($driver);

        $this->postJson(self::URL, ['latitude' => 48.85, 'longitude' => 2.35])->assertStatus(403);
        $this->assertSame($before, $this->row($driver->id));
    }

    public function test_active_driver_updates_location(): void
    {
        $driver = $this->createUser();
        $this->authenticate($driver);

        $this->postJson(self::URL, ['latitude' => '48.94291577655998', 'longitude' => '2.442384241232523'])
            ->assertStatus(200)
            ->assertExactJson(['location_updated' => true]);

        $row = $this->row($driver->id);
        $this->assertSame('48.94291577655998', $row['latitude']);
        $this->assertSame('2.442384241232523', $row['longitude']);
        $this->assertSame('2026-09-28 12:00:00', $row['last_location_update_at']);
    }

    public function test_real_sanctum_token_through_full_middleware_stack(): void
    {
        $driver = $this->createUser();
        $token = $driver->createToken('phase3e-test')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson(self::URL, ['latitude' => 48.85, 'longitude' => 2.35])
            ->assertStatus(200);

        $this->assertSame('48.85', $this->row($driver->id)['latitude']);
    }

    // Identity

    public function test_driver_a_updates_only_itself(): void
    {
        $a = $this->createUser();
        $b = $this->createUser();
        $bBefore = $this->row($b->id);
        $this->authenticate($a);

        $this->postJson(self::URL, ['latitude' => 45.0, 'longitude' => 5.0])->assertStatus(200);

        $this->assertSame('45', $this->row($a->id)['latitude']);
        $this->assertSame($bBefore, $this->row($b->id));
    }

    public static function identity_fields(): array
    {
        return [['id'], ['user_id'], ['delivery_man_id']];
    }

    /** @dataProvider identity_fields */
    public function test_identity_field_is_rejected_and_nobody_is_updated(string $field): void
    {
        $a = $this->createUser();
        $b = $this->createUser();
        $aBefore = $this->row($a->id);
        $bBefore = $this->row($b->id);
        $this->authenticate($a);

        $this->postJson(self::URL, ['latitude' => 45.0, 'longitude' => 5.0, $field => $b->id])->assertStatus(422);

        $this->assertSame($aBefore, $this->row($a->id));
        $this->assertSame($bBefore, $this->row($b->id));
    }

    public function test_identity_field_in_query_string_is_rejected(): void
    {
        $a = $this->createUser();
        $b = $this->createUser();
        $bBefore = $this->row($b->id);
        $this->authenticate($a);

        $this->postJson(self::URL . '?id=' . $b->id, ['latitude' => 45.0, 'longitude' => 5.0])->assertStatus(422);
        $this->assertSame($bBefore, $this->row($b->id));
    }

    // Coordinates

    public static function valid_coordinates(): array
    {
        return [
            'France strings' => ['48.8566', '2.3522'],
            'France numbers' => [48.8566, 2.3522],
            'latitude 0' => [0, 2.35],
            'longitude 0' => [48.85, 0],
            '0/0' => ['0', '0'],
            'latitude -90' => [-90, 10],
            'latitude 90' => [90, 10],
            'longitude -180' => [10, -180],
            'longitude 180' => [10, 180],
            'negative' => ['-33.8688', '-151.2093'],
        ];
    }

    /** @dataProvider valid_coordinates */
    public function test_valid_coordinates_are_accepted($latitude, $longitude): void
    {
        $driver = $this->createUser();
        $this->authenticate($driver);

        $this->postJson(self::URL, ['latitude' => $latitude, 'longitude' => $longitude])->assertStatus(200);

        $row = $this->row($driver->id);
        $this->assertSame((string) $latitude, $row['latitude']);
        $this->assertSame((string) $longitude, $row['longitude']);
        $this->assertSame('2026-09-28 12:00:00', $row['last_location_update_at']);
    }

    public static function invalid_coordinates(): array
    {
        return [
            'missing latitude' => [['longitude' => 2.35]],
            'missing longitude' => [['latitude' => 48.85]],
            'missing both' => [[]],
            'latitude null' => [['latitude' => null, 'longitude' => 2.35]],
            'longitude null' => [['latitude' => 48.85, 'longitude' => null]],
            'latitude empty' => [['latitude' => '', 'longitude' => 2.35]],
            'longitude empty' => [['latitude' => 48.85, 'longitude' => '']],
            'latitude nonnumeric' => [['latitude' => 'abc', 'longitude' => 2.35]],
            'longitude nonnumeric' => [['latitude' => 48.85, 'longitude' => 'abc']],
            'latitude "null"' => [['latitude' => 'null', 'longitude' => 2.35]],
            'latitude comma' => [['latitude' => '48,85', 'longitude' => 2.35]],
            'latitude > 90' => [['latitude' => 90.0001, 'longitude' => 2.35]],
            'latitude < -90' => [['latitude' => -90.0001, 'longitude' => 2.35]],
            'longitude > 180' => [['latitude' => 48.85, 'longitude' => 180.0001]],
            'longitude < -180' => [['latitude' => 48.85, 'longitude' => -180.0001]],
            'latitude INF' => [['latitude' => 'INF', 'longitude' => 2.35]],
            'latitude NaN' => [['latitude' => 'NaN', 'longitude' => 2.35]],
            'latitude 1e3' => [['latitude' => '1e3', 'longitude' => 2.35]],
            'latitude boolean' => [['latitude' => true, 'longitude' => 2.35]],
            'latitude array' => [['latitude' => [48.85], 'longitude' => 2.35]],
        ];
    }

    /** @dataProvider invalid_coordinates */
    public function test_invalid_coordinates_are_rejected(array $payload): void
    {
        $driver = $this->createUser();
        $before = $this->row($driver->id);
        $this->authenticate($driver);

        $this->postJson(self::URL, $payload)->assertStatus(422);
        $this->assertSame($before, $this->row($driver->id));
    }

    // Timestamp

    public function test_timestamp_is_generated_server_side_on_each_success(): void
    {
        $driver = $this->createUser();
        $this->authenticate($driver);

        $this->postJson(self::URL, ['latitude' => 48.85, 'longitude' => 2.35])->assertStatus(200);
        $this->assertSame('2026-09-28 12:00:00', $this->row($driver->id)['last_location_update_at']);

        Carbon::setTestNow($this->now->copy()->addMinutes(2));
        $this->postJson(self::URL, ['latitude' => 48.85, 'longitude' => 2.35])->assertStatus(200);
        $this->assertSame('2026-09-28 12:02:00', $this->row($driver->id)['last_location_update_at']);
    }

    public static function client_timestamp_fields(): array
    {
        return [['last_location_update_at'], ['timestamp'], ['created_at'], ['updated_at']];
    }

    /** @dataProvider client_timestamp_fields */
    public function test_client_timestamp_is_rejected(string $field): void
    {
        $driver = $this->createUser();
        $before = $this->row($driver->id);
        $this->authenticate($driver);

        $this->postJson(self::URL, ['latitude' => 48.85, 'longitude' => 2.35, $field => '2030-01-01 00:00:00'])
            ->assertStatus(422);
        $this->assertSame($before, $this->row($driver->id));
    }

    public static function other_user_fields(): array
    {
        return [['status'], ['is_available'], ['last_assigned_at'], ['city_id'], ['vehicle_id'], ['fcm_token'], ['name']];
    }

    /** @dataProvider other_user_fields */
    public function test_other_user_fields_are_rejected(string $field): void
    {
        $driver = $this->createUser();
        $before = $this->row($driver->id);
        $this->authenticate($driver);

        $this->postJson(self::URL, ['latitude' => 48.85, 'longitude' => 2.35, $field => 1])->assertStatus(422);
        $this->assertSame($before, $this->row($driver->id));
    }

    // Side effects

    public function test_unavailable_driver_can_update_location_and_stays_unavailable(): void
    {
        $driver = $this->createUser(['is_available' => 0]);
        $this->authenticate($driver);

        $this->postJson(self::URL, ['latitude' => 48.85, 'longitude' => 2.35])->assertStatus(200);

        $row = $this->row($driver->id);
        $this->assertSame('48.85', $row['latitude']);
        $this->assertSame(0, (int) $row['is_available']);
    }

    public function test_available_driver_stays_available(): void
    {
        $driver = $this->createUser(['is_available' => 1]);
        $this->authenticate($driver);

        $this->postJson(self::URL, ['latitude' => 48.85, 'longitude' => 2.35])->assertStatus(200);
        $this->assertSame(1, (int) $this->row($driver->id)['is_available']);
    }

    public function test_only_location_columns_change(): void
    {
        $driver = $this->createUser(['last_assigned_at' => '2026-09-01 10:00:00', 'is_available' => 1]);
        DB::table('orders')->insert([
            ['delivery_man_id' => $driver->id, 'status' => 'courier_assigned', 'created_at' => $this->now, 'updated_at' => $this->now],
            ['delivery_man_id' => $driver->id, 'status' => 'active', 'created_at' => $this->now, 'updated_at' => $this->now],
        ]);
        $untouched = $this->untouchedColumns($driver->id);
        $financial = $this->financialSnapshot();
        $this->authenticate($driver);

        $this->postJson(self::URL, ['latitude' => 48.85, 'longitude' => 2.35])->assertStatus(200);

        // status, is_available, last_assigned_at, verification fields, city_id, vehicle_id, tokens, profile...
        $this->assertSame($untouched, $this->untouchedColumns($driver->id));
        // orders (incl. the Driver's active ones), payments, wallets, wallet histories, withdrawals
        $this->assertSame($financial, $this->financialSnapshot());
        $this->assertSame(2, DB::table('orders')->where('delivery_man_id', $driver->id)->whereIn('status', ['courier_assigned', 'active'])->count());
    }

    public function test_response_exposes_no_user_fields(): void
    {
        $driver = $this->createUser();
        $this->authenticate($driver);

        $response = $this->postJson(self::URL, ['latitude' => 48.85, 'longitude' => 2.35])->assertStatus(200);

        $this->assertSame(['location_updated' => true], $response->json());
    }
}
