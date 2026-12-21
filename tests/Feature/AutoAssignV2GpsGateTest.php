<?php

namespace Tests\Feature;

use App\Exceptions\AutoAssignV2ConfigurationException;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\AutoAssignEngineV2;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Auto-Assign V2 — Phase 3C: GPS validity + freshness gate.
 *
 * Runs ONLY against the local test database (veloxi_local_test). Every test is wrapped
 * in a transaction that is rolled back: fixtures and setting changes never persist.
 * Time is frozen with Carbon::setTestNow() for exact boundaries.
 */
class AutoAssignV2GpsGateTest extends TestCase
{
    use DatabaseTransactions;

    private AutoAssignEngineV2 $engine;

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

        $this->engine = new AutoAssignEngineV2();
        DB::table('app_settings')->update(['max_active_orders' => 5, 'gps_max_age_minutes' => 5]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * In-memory Driver location (raw attributes, as loaded from the DB).
     */
    private function location($latitude, $longitude, ?Carbon $updatedAt = null): User
    {
        return (new User())->setRawAttributes([
            'latitude' => $latitude,
            'longitude' => $longitude,
            'last_location_update_at' => ($updatedAt ?? $this->now)->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Persisted baseline Driver valid for every partial gate; $overrides replaces columns.
     */
    private function createDriver(array $overrides = []): User
    {
        $suffix = uniqid('gpsv2_', true);

        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'GPS V2 test driver',
            'email' => $suffix . '@example.test',
            'username' => $suffix,
            'password' => 'not-a-real-hash',
            'user_type' => 'delivery_man',
            'status' => 1,
            'email_verified_at' => $this->now,
            'otp_verify_at' => $this->now,
            'document_verified_at' => $this->now,
            'is_available' => 1,
            'latitude' => '48.8566',
            'longitude' => '2.3522',
            'last_location_update_at' => $this->now,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ], $overrides));

        return User::findOrFail($id);
    }

    private function createOrders(int $driverId, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::table('orders')->insert([
                'delivery_man_id' => $driverId,
                'status' => 'courier_assigned',
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ]);
        }
    }

    // Valid coordinates

    public static function valid_coordinates(): array
    {
        return [
            'normal' => ['48.94291577655998', '2.442384241232523'],
            'latitude zero' => ['0', '2.35'],
            'longitude zero' => ['48.85', '0'],
            'both zero' => ['0.0', '0.0'],
            'negative' => ['-33.8688', '-151.2093'],
            'latitude -90' => ['-90', '10'],
            'latitude 90' => ['90', '10'],
            'longitude -180' => ['10', '-180'],
            'longitude 180' => ['10', '180'],
            'numeric types' => [48.85, 2.35],
        ];
    }

    /** @dataProvider valid_coordinates */
    public function test_valid_coordinates_pass($latitude, $longitude): void
    {
        $this->assertTrue($this->engine->hasFreshUsableLocation($this->location($latitude, $longitude)));
    }

    // Invalid coordinates

    public static function invalid_coordinates(): array
    {
        return [
            'latitude null' => [null, '2.35'],
            'longitude null' => ['48.85', null],
            'latitude empty' => ['', '2.35'],
            'longitude empty' => ['48.85', ''],
            'latitude blank' => [' ', '2.35'],
            'latitude nonnumeric' => ['abc', '2.35'],
            'longitude nonnumeric' => ['48.85', 'abc'],
            'latitude string null' => ['null', '2.35'],
            'latitude comma decimal' => ['48,85', '2.35'],
            'latitude > 90' => ['90.0001', '2.35'],
            'latitude < -90' => ['-90.0001', '2.35'],
            'longitude > 180' => ['48.85', '180.0001'],
            'longitude < -180' => ['48.85', '-180.0001'],
            'latitude INF' => ['INF', '2.35'],
            'latitude boolean' => [true, '2.35'],
        ];
    }

    /** @dataProvider invalid_coordinates */
    public function test_invalid_coordinates_fail($latitude, $longitude): void
    {
        $this->assertFalse($this->engine->hasFreshUsableLocation($this->location($latitude, $longitude)));
    }

    public function test_coordinates_not_loaded_fail(): void
    {
        $driver = (new User())->setRawAttributes(['last_location_update_at' => $this->now->format('Y-m-d H:i:s')]);

        $this->assertFalse($this->engine->hasFreshUsableLocation($driver));
    }

    // Timestamp freshness (config = 5 minutes)

    public function test_null_timestamp_fails(): void
    {
        $driver = (new User())->setRawAttributes([
            'latitude' => '48.85',
            'longitude' => '2.35',
            'last_location_update_at' => null,
        ]);

        $this->assertFalse($this->engine->hasFreshUsableLocation($driver));
    }

    public static function timestamp_ages(): array
    {
        return [
            'now' => [0, true],
            '4m59s old' => [-299, true],
            'exactly 5m old (boundary inclusive)' => [-300, true],
            '5m01s old' => [-301, false],
            '2h old (clearly stale)' => [-7200, false],
            '3 months old' => [-60 * 60 * 24 * 90, false],
            '1s in the future' => [1, false],
            '10m in the future' => [600, false],
        ];
    }

    /** @dataProvider timestamp_ages */
    public function test_timestamp_freshness(int $offsetSeconds, bool $expected): void
    {
        $driver = $this->location('48.85', '2.35', $this->now->copy()->addSeconds($offsetSeconds));

        $this->assertSame($expected, $this->engine->hasFreshUsableLocation($driver));
    }

    public function test_stale_gps_through_real_database_row(): void
    {
        $fresh = $this->createDriver(['last_location_update_at' => $this->now->copy()->subSeconds(300)]);
        $stale = $this->createDriver(['last_location_update_at' => $this->now->copy()->subSeconds(301)]);

        $this->assertTrue($this->engine->hasFreshUsableLocation($fresh));
        $this->assertFalse($this->engine->hasFreshUsableLocation($stale));
    }

    // Configuration

    public function test_gps_max_age_is_read_from_app_settings(): void
    {
        DB::table('app_settings')->update(['gps_max_age_minutes' => 12]);

        $this->assertSame(12, $this->engine->gpsMaxAgeMinutes());
    }

    public function test_changing_config_changes_result(): void
    {
        $driver = $this->location('48.85', '2.35', $this->now->copy()->subMinutes(7));

        $this->assertFalse($this->engine->hasFreshUsableLocation($driver));

        DB::table('app_settings')->update(['gps_max_age_minutes' => 10]);
        $this->assertTrue($this->engine->hasFreshUsableLocation($driver));

        DB::table('app_settings')->update(['gps_max_age_minutes' => 6]);
        $this->assertFalse($this->engine->hasFreshUsableLocation($driver));
    }

    public function test_missing_app_settings_row_throws(): void
    {
        DB::table('app_settings')->delete();

        $this->expectException(AutoAssignV2ConfigurationException::class);
        $this->engine->hasFreshUsableLocation($this->location('48.85', '2.35'));
    }

    public function test_zero_in_database_throws(): void
    {
        DB::table('app_settings')->update(['gps_max_age_minutes' => 0]);

        $this->expectException(AutoAssignV2ConfigurationException::class);
        $this->engine->hasFreshUsableLocation($this->location('48.85', '2.35'));
    }

    public function test_missing_column_throws(): void
    {
        // Production state before the Phase 1 app_settings migration.
        $this->expectException(AutoAssignV2ConfigurationException::class);
        AutoAssignEngineV2::resolveGpsMaxAgeMinutes((new AppSetting())->setRawAttributes(['id' => 1, 'max_active_orders' => 5]));
    }

    public static function invalid_config_values(): array
    {
        return [
            'null' => [null],
            'zero' => [0],
            'negative' => [-1],
            'decimal' => ['2.5'],
            'text' => ['abc'],
            'empty' => [''],
            'boolean' => [true],
        ];
    }

    /** @dataProvider invalid_config_values */
    public function test_invalid_config_throws($value): void
    {
        $this->expectException(AutoAssignV2ConfigurationException::class);
        AutoAssignEngineV2::resolveGpsMaxAgeMinutes((new AppSetting())->setRawAttributes(['gps_max_age_minutes' => $value]));
    }

    public function test_invalid_config_throws_even_with_unusable_coordinates(): void
    {
        DB::table('app_settings')->update(['gps_max_age_minutes' => 0]);

        // Configuration is read before the coordinates: a broken setting is never masked.
        $this->expectException(AutoAssignV2ConfigurationException::class);
        $this->engine->hasFreshUsableLocation($this->location(null, null));
    }

    public function test_no_hardcoded_fallback_in_service(): void
    {
        $source = file_get_contents(app_path('Services/AutoAssignEngineV2.php'));

        $this->assertDoesNotMatchRegularExpression('/\?\?|\?:/', $source);
        $this->assertDoesNotMatchRegularExpression('/\b5\b/', $source);
    }

    // Combined partial gate

    public function test_available_capacity_fresh_gps_passes(): void
    {
        $driver = $this->createDriver();
        $this->createOrders($driver->id, 4);

        $this->assertTrue($this->engine->passesAvailabilityCapacityAndGpsGate($driver));
    }

    public function test_available_capacity_stale_gps_fails(): void
    {
        $driver = $this->createDriver(['last_location_update_at' => $this->now->copy()->subMinutes(6)]);

        $this->assertTrue($this->engine->passesAvailabilityAndCapacityGate($driver));
        $this->assertFalse($this->engine->passesAvailabilityCapacityAndGpsGate($driver));
    }

    public function test_available_capacity_invalid_coordinates_fails(): void
    {
        $driver = $this->createDriver(['latitude' => null]);

        $this->assertFalse($this->engine->passesAvailabilityCapacityAndGpsGate($driver));
    }

    public function test_unavailable_capacity_fresh_gps_fails(): void
    {
        $driver = $this->createDriver(['is_available' => 0]);

        $this->assertTrue($this->engine->hasFreshUsableLocation($driver));
        $this->assertFalse($this->engine->passesAvailabilityCapacityAndGpsGate($driver));
    }

    public function test_available_full_capacity_fresh_gps_fails(): void
    {
        $driver = $this->createDriver();
        $this->createOrders($driver->id, 5);

        $this->assertTrue($this->engine->hasFreshUsableLocation($driver));
        $this->assertFalse($this->engine->passesAvailabilityCapacityAndGpsGate($driver));
    }

    public function test_inactive_account_fresh_gps_fails(): void
    {
        $driver = $this->createDriver(['status' => 0]);

        $this->assertFalse($this->engine->passesAvailabilityCapacityAndGpsGate($driver));
    }

    public function test_stale_gps_does_not_touch_existing_orders(): void
    {
        $driver = $this->createDriver(['last_location_update_at' => $this->now->copy()->subDay()]);
        $this->createOrders($driver->id, 2);
        $before = DB::table('orders')->where('delivery_man_id', $driver->id)->orderBy('id')->get()->toJson();

        $this->assertFalse($this->engine->passesAvailabilityCapacityAndGpsGate($driver));

        $after = DB::table('orders')->where('delivery_man_id', $driver->id)->orderBy('id')->get()->toJson();
        $this->assertSame($before, $after);
        $this->assertSame(2, $this->engine->activeOrderCount($driver->id));
    }

    // Representative local data (read-only: no fixture, no write; real current time)

    public function test_existing_drivers_read_only(): void
    {
        Carbon::setTestNow();

        foreach ([9, 15] as $id) {
            $driver = User::find($id);

            // Local snapshot: valid coordinates, GPS months old, is_available=0.
            $this->assertTrue(is_numeric($driver->latitude) && is_numeric($driver->longitude));
            $this->assertTrue($driver->last_location_update_at->lessThan(Carbon::now()->subDay()));
            $this->assertFalse($this->engine->hasFreshUsableLocation($driver));
            $this->assertFalse($this->engine->passesAvailabilityCapacityAndGpsGate($driver));
        }
    }
}
