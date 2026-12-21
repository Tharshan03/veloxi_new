<?php

namespace Tests\Feature;

use App\Exceptions\AutoAssignV2ConfigurationException;
use App\Models\AppSetting;
use App\Models\Order;
use App\Models\User;
use App\Services\AutoAssignEngineV2;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Auto-Assign V2 — Phase 3G: order-specific eligibility + best Driver selection (read-only).
 *
 * Runs ONLY against the local test database (veloxi_local_test). Every test is wrapped
 * in a transaction that is rolled back: fixtures and setting changes never persist.
 * Time is frozen with Carbon::setTestNow(). Fixtures live in a dedicated city id so that
 * real local Drivers (#9, #15, city 1) never interfere.
 *
 * Geometry: pickup at (48.9, 2.4); Drivers are placed due north on the same meridian,
 * so their distance to the pickup is the requested number of kilometres.
 */
class AutoAssignV2SelectionTest extends TestCase
{
    use DatabaseTransactions;

    private const CITY = 990001;

    private const OTHER_CITY = 990002;

    private const PICKUP_LAT = 48.9;

    private const PICKUP_LNG = 2.4;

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

        $this->now = Carbon::parse('2026-10-01 12:00:00');
        Carbon::setTestNow($this->now);

        $this->engine = new AutoAssignEngineV2();
        DB::table('app_settings')->update([
            'max_active_orders' => 5,
            'gps_max_age_minutes' => 5,
            'close_driver_tolerance_meters' => 500,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // Fixtures

    /**
     * Latitude string of a point $km kilometres due north of the pickup.
     */
    private static function latNorth(float $km): string
    {
        return sprintf('%.12F', self::PICKUP_LAT + rad2deg($km / AutoAssignEngineV2::EARTH_RADIUS_KM));
    }

    /**
     * Persisted Driver valid for every Phase 3B/3C gate, $km north of the pickup.
     */
    private function createDriver(float $km, array $overrides = []): User
    {
        $suffix = uniqid('selv2_', true);

        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Selection V2 test driver',
            'email' => $suffix . '@example.test',
            'username' => $suffix,
            'password' => 'not-a-real-hash',
            'user_type' => 'delivery_man',
            'status' => 1,
            'city_id' => self::CITY,
            'vehicle_id' => null,
            'email_verified_at' => $this->now,
            'otp_verify_at' => $this->now,
            'document_verified_at' => $this->now,
            'is_available' => 1,
            'latitude' => self::latNorth($km),
            'longitude' => sprintf('%.12F', self::PICKUP_LNG),
            'last_location_update_at' => $this->now,
            'last_assigned_at' => null,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ], $overrides));

        return User::withTrashed()->findOrFail($id);
    }

    /**
     * Order to dispatch; pickup_point stored as the app stores it (JSON text, string coordinates).
     */
    private function createOrder(array $overrides = [], $pickup = 'default'): Order
    {
        if ($pickup === 'default') {
            $pickup = [
                'address' => 'Test pickup',
                'latitude' => sprintf('%.12F', self::PICKUP_LAT),
                'longitude' => sprintf('%.12F', self::PICKUP_LNG),
            ];
        }

        $id = DB::table('orders')->insertGetId(array_merge([
            'status' => 'create',
            'city_id' => self::CITY,
            'pickup_point' => is_array($pickup) ? json_encode($pickup) : $pickup,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ], $overrides));

        return Order::findOrFail($id);
    }

    private function giveActiveOrders(int $driverId, int $count, string $status = 'active'): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::table('orders')->insert([
                'delivery_man_id' => $driverId,
                'status' => $status,
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ]);
        }
    }

    private function candidateIds(Order $order, float $radiusKm = 7.0, array $excluded = []): array
    {
        return array_map(
            fn (array $candidate) => $candidate['driver']->id,
            $this->engine->eligibleCandidates($order, $radiusKm, $excluded)
        );
    }

    private function selectedId(Order $order, float $radiusKm = 7.0, array $excluded = []): ?int
    {
        $driver = $this->engine->selectCandidate($order, $radiusKm, $excluded);

        return $driver === null ? null : $driver->id;
    }

    // A — Order / zone

    public function test_same_city_driver_is_candidate(): void
    {
        $driver = $this->createDriver(1.0);

        $this->assertSame([$driver->id], $this->candidateIds($this->createOrder()));
        $this->assertSame($driver->id, $this->selectedId($this->createOrder()));
    }

    public function test_other_city_driver_is_excluded(): void
    {
        $this->createDriver(1.0, ['city_id' => self::OTHER_CITY]);
        $this->createDriver(1.0, ['city_id' => null]);

        $this->assertSame([], $this->candidateIds($this->createOrder()));
        $this->assertNull($this->selectedId($this->createOrder()));
    }

    public function test_order_without_city_has_no_candidate(): void
    {
        $this->createDriver(1.0);

        $this->assertNull($this->selectedId($this->createOrder(['city_id' => null])));
    }

    public static function invalid_pickups(): array
    {
        return [
            'pickup_point NULL' => [null],
            'empty object' => [[]],
            'latitude missing' => [['longitude' => '2.4']],
            'longitude missing' => [['latitude' => '48.9']],
            'latitude null' => [['latitude' => null, 'longitude' => '2.4']],
            'longitude null' => [['latitude' => '48.9', 'longitude' => null]],
            'latitude empty' => [['latitude' => '', 'longitude' => '2.4']],
            'latitude text' => [['latitude' => 'abc', 'longitude' => '2.4']],
            'comma decimal' => [['latitude' => '48,9', 'longitude' => '2.4']],
            'latitude out of range' => [['latitude' => '90.0001', 'longitude' => '2.4']],
            'longitude out of range' => [['latitude' => '48.9', 'longitude' => '-180.0001']],
            'boolean' => [['latitude' => true, 'longitude' => '2.4']],
            'json scalar' => ['"48.9,2.4"'],
            'json list' => [[48.9, 2.4]],
        ];
    }

    /** @dataProvider invalid_pickups */
    public function test_invalid_pickup_has_no_candidate($pickup): void
    {
        $this->createDriver(0.1);

        $order = $this->createOrder([], $pickup);

        $this->assertSame([], $this->candidateIds($order));
        $this->assertNull($this->selectedId($order));
    }

    public function test_pickup_at_zero_coordinates_is_valid(): void
    {
        $driver = $this->createDriver(0.0, ['latitude' => '0', 'longitude' => '0.001']);
        $order = $this->createOrder([], ['latitude' => '0', 'longitude' => '0']);

        $this->assertSame($driver->id, $this->selectedId($order));
    }

    // B — Vehicle: no Order ↔ Driver vehicle matching in V2

    public function test_order_vehicle_different_from_driver_vehicle_does_not_exclude(): void
    {
        $driver = $this->createDriver(1.0, ['vehicle_id' => 990777]);
        $order = $this->createOrder(['vehicle_id' => 1]);

        $this->assertSame($driver->id, $this->selectedId($order));
    }

    public function test_order_vehicle_set_and_driver_without_vehicle_does_not_exclude(): void
    {
        $driver = $this->createDriver(1.0, ['vehicle_id' => null]);
        $order = $this->createOrder(['vehicle_id' => 1]);

        $this->assertSame($driver->id, $this->selectedId($order));
    }

    public function test_order_without_vehicle_accepts_any_driver_vehicle(): void
    {
        $withVehicle = $this->createDriver(1.0, ['vehicle_id' => 1]);
        $withoutVehicle = $this->createDriver(2.0, ['vehicle_id' => null]);

        $this->assertSame(
            [$withVehicle->id, $withoutVehicle->id],
            $this->candidateIds($this->createOrder(['vehicle_id' => null]))
        );
    }

    // C — Exclusions

    public function test_excluded_driver_is_never_candidate(): void
    {
        $nearest = $this->createDriver(0.5);
        $other = $this->createDriver(3.0);
        $order = $this->createOrder();

        $this->assertSame($nearest->id, $this->selectedId($order));
        $this->assertSame([$other->id], $this->candidateIds($order, 7.0, [$nearest->id]));
        $this->assertSame($other->id, $this->selectedId($order, 7.0, [$nearest->id]));
    }

    public function test_all_drivers_excluded_returns_null(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);

        $this->assertNull($this->selectedId($this->createOrder(), 7.0, [$a->id, $b->id]));
    }

    public function test_exclusion_list_with_strings_duplicates_and_garbage(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $c = $this->createDriver(1.5);

        $excluded = [(string) $a->id, $a->id, ' ' . $b->id . ' ', 'abc', '', null, true, false, 0, -3, 2.5, '1e3', [], $b->id];

        $this->assertSame([$c->id], $this->candidateIds($this->createOrder(), 7.0, $excluded));
    }

    public function test_normalize_excluded_driver_ids(): void
    {
        $this->assertSame(
            [12, 7, 40],
            AutoAssignEngineV2::normalizeExcludedDriverIds(['12', 12, ' 7 ', 'abc', null, true, 0, -1, 2.5, '3.0', [], 40, '7'])
        );
        $this->assertSame([], AutoAssignEngineV2::normalizeExcludedDriverIds([]));
    }

    // D — Radius

    public function test_driver_inside_radius_is_candidate(): void
    {
        $driver = $this->createDriver(1.5);

        $this->assertSame([$driver->id], $this->candidateIds($this->createOrder(), 2.0));
    }

    public function test_driver_exactly_at_radius_is_candidate(): void
    {
        $driver = $this->createDriver(2.0);
        $order = $this->createOrder();

        // Exactly the engine's own computed distance.
        $exact = AutoAssignEngineV2::distanceKm(
            self::PICKUP_LAT,
            self::PICKUP_LNG,
            (float) $driver->getAttributes()['latitude'],
            (float) $driver->getAttributes()['longitude']
        );
        $this->assertSame([$driver->id], $this->candidateIds($order, $exact));

        // Nominal product boundary (2 km driver, 2 km radius).
        $this->assertSame([$driver->id], $this->candidateIds($order, 2.0));
    }

    public function test_driver_just_beyond_radius_is_excluded(): void
    {
        $this->createDriver(2.001);
        $order = $this->createOrder();

        $this->assertSame([], $this->candidateIds($order, 2.0));
        $this->assertNull($this->selectedId($order, 2.0));
    }

    public function test_distance_is_reported_in_kilometres(): void
    {
        $this->createDriver(3.0);

        $candidates = $this->engine->eligibleCandidates($this->createOrder(), 7.0);

        $this->assertEqualsWithDelta(3.0, $candidates[0]['distance_km'], 1e-6);
    }

    public function test_haversine_reference_distance(): void
    {
        // 1 degree along a meridian = R * pi / 180 = 111.194927 km (R = 6371 km).
        $this->assertEqualsWithDelta(6371.0 * M_PI / 180, AutoAssignEngineV2::distanceKm(0.0, 0.0, 1.0, 0.0), 1e-9);
        // Paris ↔ London (great-circle, mean Earth radius): ~343.5 km.
        $this->assertEqualsWithDelta(343.5, AutoAssignEngineV2::distanceKm(48.8566, 2.3522, 51.5074, -0.1278), 0.5);
        $this->assertSame(0.0, AutoAssignEngineV2::distanceKm(48.9, 2.4, 48.9, 2.4));
        // Symmetric.
        $this->assertSame(
            AutoAssignEngineV2::distanceKm(48.9, 2.4, 48.95, 2.45),
            AutoAssignEngineV2::distanceKm(48.95, 2.45, 48.9, 2.4)
        );
    }

    public static function invalid_radii(): array
    {
        return ['zero' => [0.0], 'negative' => [-1.0], 'NAN' => [NAN], 'INF' => [INF]];
    }

    /** @dataProvider invalid_radii */
    public function test_invalid_radius_throws(float $radius): void
    {
        $this->createDriver(1.0);

        $this->expectException(InvalidArgumentException::class);
        $this->engine->selectCandidate($this->createOrder(), $radius);
    }

    // E — Existing Phase 3B/3C gates are applied

    public static function gate_failures(): array
    {
        return [
            'is_available false' => [['is_available' => 0]],
            'inactive account' => [['status' => 0]],
            'not a driver' => [['user_type' => 'client']],
            'email not verified' => [['email_verified_at' => null]],
            'otp not verified' => [['otp_verify_at' => null]],
            'documents not verified' => [['document_verified_at' => null]],
            'gps stale (5:01)' => [['last_location_update_at' => '2026-10-01 11:54:59']],
            'gps missing timestamp' => [['last_location_update_at' => null]],
            'gps future' => [['last_location_update_at' => '2026-10-01 12:00:01']],
            'gps latitude null' => [['latitude' => null]],
            'soft deleted' => [['deleted_at' => '2026-10-01 11:00:00']],
        ];
    }

    /** @dataProvider gate_failures */
    public function test_gate_failure_excludes_driver(array $override): void
    {
        $this->createDriver(0.5, $override);
        $fallback = $this->createDriver(4.0);

        $this->assertSame([$fallback->id], $this->candidateIds($this->createOrder()));
        $this->assertSame($fallback->id, $this->selectedId($this->createOrder()));
    }

    public function test_full_capacity_excludes_driver(): void
    {
        $full = $this->createDriver(0.5);
        $this->giveActiveOrders($full->id, 5);
        $fallback = $this->createDriver(4.0);

        $this->assertSame([$fallback->id], $this->candidateIds($this->createOrder()));
    }

    public function test_gps_exactly_at_max_age_is_candidate(): void
    {
        $driver = $this->createDriver(0.5, ['last_location_update_at' => '2026-10-01 11:55:00']);

        $this->assertSame($driver->id, $this->selectedId($this->createOrder()));
    }

    public function test_selection_matches_existing_gate_for_every_candidate(): void
    {
        $drivers = [
            $this->createDriver(0.5),
            $this->createDriver(1.0, ['is_available' => 0]),
            $this->createDriver(1.5, ['last_location_update_at' => '2026-10-01 11:50:00']),
            $this->createDriver(2.0),
        ];
        $this->giveActiveOrders($drivers[3]->id, 5);

        $expected = [];
        foreach ($drivers as $driver) {
            if ($this->engine->passesAvailabilityCapacityAndGpsGate($driver)) {
                $expected[] = $driver->id;
            }
        }

        $this->assertSame([$drivers[0]->id], $expected);
        $this->assertSame($expected, $this->candidateIds($this->createOrder()));
    }

    // F — Minimal load first

    public function test_minimal_load_beats_proximity(): void
    {
        $a = $this->createDriver(3.0);
        $this->giveActiveOrders($a->id, 1);
        $b = $this->createDriver(0.5);
        $this->giveActiveOrders($b->id, 2);

        $this->assertSame($a->id, $this->selectedId($this->createOrder()));
    }

    public function test_load_counts_only_capacity_statuses(): void
    {
        $a = $this->createDriver(0.5);
        foreach (['create', 'draft', 'pending', 'delayed', 'reschedule', 'failed', 'completed', 'cancelled'] as $status) {
            $this->giveActiveOrders($a->id, 1, $status);
        }
        $b = $this->createDriver(3.0);
        $this->giveActiveOrders($b->id, 1, 'courier_picked_up');

        $candidates = $this->engine->eligibleCandidates($this->createOrder(), 7.0);
        $loads = array_column(array_map(fn ($c) => [$c['driver']->id, $c['active_count']], $candidates), 1, 0);

        $this->assertSame([$a->id => 0, $b->id => 1], $loads);
        $this->assertSame($a->id, $this->selectedId($this->createOrder()));
    }

    public function test_grouped_counts_equal_single_counts(): void
    {
        $a = $this->createDriver(0.5);
        $b = $this->createDriver(1.0);
        $c = $this->createDriver(1.5);
        $this->giveActiveOrders($a->id, 3, 'courier_assigned');
        $this->giveActiveOrders($b->id, 1, 'courier_arrived');
        $this->giveActiveOrders($b->id, 2, 'completed');

        $grouped = $this->engine->activeOrderCounts([$a->id, $b->id, $c->id]);

        foreach ([$a, $b, $c] as $driver) {
            $this->assertSame($this->engine->activeOrderCount($driver->id), $grouped[$driver->id]);
        }
        $this->assertSame([], $this->engine->activeOrderCounts([]));
    }

    // G — Proximity

    public function test_nearest_wins_with_same_load_and_no_fairness_difference(): void
    {
        $this->createDriver(3.0);
        $nearest = $this->createDriver(1.0);
        $this->createDriver(1.2);

        $this->assertSame($nearest->id, $this->selectedId($this->createOrder()));
    }

    public function test_proximity_applies_only_inside_minimal_load_group(): void
    {
        $farLowLoad = $this->createDriver(4.0);
        $nearLowLoad = $this->createDriver(2.0);
        $nearest = $this->createDriver(0.2);
        $this->giveActiveOrders($nearest->id, 1);

        $this->assertSame($nearLowLoad->id, $this->selectedId($this->createOrder()));
        $this->assertNotSame($farLowLoad->id, $this->selectedId($this->createOrder()));
    }

    // H — Fairness within d0 + tolerance

    public function test_product_example_b_wins(): void
    {
        $a = $this->createDriver(1.0, ['last_assigned_at' => '2026-10-01 11:59:00']);
        $b = $this->createDriver(1.4, ['last_assigned_at' => '2026-09-30 08:00:00']);
        $c = $this->createDriver(1.7, ['last_assigned_at' => null]);

        $this->assertSame($b->id, $this->selectedId($this->createOrder()));
    }

    public function test_older_assignment_400m_further_wins(): void
    {
        $this->createDriver(1.0, ['last_assigned_at' => '2026-10-01 11:00:00']);
        $older = $this->createDriver(1.4, ['last_assigned_at' => '2026-10-01 09:00:00']);

        $this->assertSame($older->id, $this->selectedId($this->createOrder()));
    }

    public function test_exactly_500m_further_is_in_fairness_group(): void
    {
        $this->createDriver(1.0, ['last_assigned_at' => '2026-10-01 11:00:00']);
        $older = $this->createDriver(1.5, ['last_assigned_at' => '2026-10-01 09:00:00']);

        $this->assertSame($older->id, $this->selectedId($this->createOrder()));
    }

    public function test_501m_further_is_out_of_fairness_group(): void
    {
        $nearest = $this->createDriver(1.0, ['last_assigned_at' => '2026-10-01 11:00:00']);
        $this->createDriver(1.501, ['last_assigned_at' => '2026-10-01 09:00:00']);

        $this->assertSame($nearest->id, $this->selectedId($this->createOrder()));
    }

    public function test_null_last_assigned_has_priority_in_group(): void
    {
        $this->createDriver(1.0, ['last_assigned_at' => '2020-01-01 00:00:00']);
        $never = $this->createDriver(1.3, ['last_assigned_at' => null]);

        $this->assertSame($never->id, $this->selectedId($this->createOrder()));
    }

    public function test_several_null_last_assigned_nearest_wins(): void
    {
        $this->createDriver(1.0, ['last_assigned_at' => '2020-01-01 00:00:00']);
        $this->createDriver(1.4, ['last_assigned_at' => null]);
        $nearestNever = $this->createDriver(1.2, ['last_assigned_at' => null]);

        $this->assertSame($nearestNever->id, $this->selectedId($this->createOrder()));
    }

    public function test_same_last_assigned_nearest_wins(): void
    {
        $this->createDriver(1.4, ['last_assigned_at' => '2026-10-01 09:00:00']);
        $nearest = $this->createDriver(1.1, ['last_assigned_at' => '2026-10-01 09:00:00']);

        $this->assertSame($nearest->id, $this->selectedId($this->createOrder()));
    }

    public function test_full_tie_null_smallest_id_wins(): void
    {
        $first = $this->createDriver(1.0, ['last_assigned_at' => null]);
        $this->createDriver(1.0, ['last_assigned_at' => null]);
        $this->createDriver(1.0, ['last_assigned_at' => null]);

        $this->assertSame($first->id, $this->selectedId($this->createOrder()));
    }

    public function test_full_tie_dated_smallest_id_wins(): void
    {
        $first = $this->createDriver(1.0, ['last_assigned_at' => '2026-10-01 09:00:00']);
        $this->createDriver(1.0, ['last_assigned_at' => '2026-10-01 09:00:00']);

        $this->assertSame($first->id, $this->selectedId($this->createOrder()));
    }

    public function test_fairness_never_overrides_minimal_load(): void
    {
        $loaded = $this->createDriver(1.0, ['last_assigned_at' => null]);
        $this->giveActiveOrders($loaded->id, 1);
        $recent = $this->createDriver(1.2, ['last_assigned_at' => '2026-10-01 11:59:00']);

        $this->assertSame($recent->id, $this->selectedId($this->createOrder()));
    }

    public function test_tolerance_zero_means_nearest_only(): void
    {
        DB::table('app_settings')->update(['close_driver_tolerance_meters' => 0]);
        $nearest = $this->createDriver(1.0, ['last_assigned_at' => '2026-10-01 11:59:00']);
        $this->createDriver(1.01, ['last_assigned_at' => null]);

        $this->assertSame($nearest->id, $this->selectedId($this->createOrder()));
    }

    public function test_tolerance_is_read_from_settings(): void
    {
        $this->createDriver(1.0, ['last_assigned_at' => '2026-10-01 11:59:00']);
        $never = $this->createDriver(1.8, ['last_assigned_at' => null]);

        $this->assertNotSame($never->id, $this->selectedId($this->createOrder()));

        DB::table('app_settings')->update(['close_driver_tolerance_meters' => 900]);
        $this->assertSame($never->id, $this->selectedId($this->createOrder()));
    }

    // I — Configuration

    public function test_valid_tolerance_is_read(): void
    {
        $this->assertSame(500, $this->engine->closeDriverToleranceMeters());

        DB::table('app_settings')->update(['close_driver_tolerance_meters' => 750]);
        $this->assertSame(750, $this->engine->closeDriverToleranceMeters());
    }

    public static function invalid_tolerances(): array
    {
        return [
            'NULL' => [null],
            'negative' => [-1],
            'empty' => [''],
            'text' => ['abc'],
            'decimal' => ['2.5'],
            'boolean' => [true],
        ];
    }

    /** @dataProvider invalid_tolerances */
    public function test_invalid_tolerance_throws($value): void
    {
        $this->expectException(AutoAssignV2ConfigurationException::class);
        AutoAssignEngineV2::resolveCloseDriverToleranceMeters((new AppSetting())->setRawAttributes([
            'close_driver_tolerance_meters' => $value,
        ]));
    }

    public function test_missing_tolerance_column_throws(): void
    {
        $this->expectException(AutoAssignV2ConfigurationException::class);
        AutoAssignEngineV2::resolveCloseDriverToleranceMeters((new AppSetting())->setRawAttributes(['id' => 1]));
    }

    public function test_missing_settings_row_throws_on_selection(): void
    {
        $this->createDriver(1.0);
        DB::table('app_settings')->delete();

        $this->expectException(AutoAssignV2ConfigurationException::class);
        $this->engine->selectCandidate($this->createOrder(), 7.0);
    }

    public function test_tolerance_zero_in_db_is_valid(): void
    {
        DB::table('app_settings')->update(['close_driver_tolerance_meters' => 0]);

        $this->assertSame(0, $this->engine->closeDriverToleranceMeters());
    }

    public function test_no_hardcoded_fallback_in_service(): void
    {
        $source = file_get_contents(app_path('Services/AutoAssignEngineV2.php'));

        $this->assertDoesNotMatchRegularExpression('/\?\?|\?:/', $source);
        $this->assertDoesNotMatchRegularExpression('/\b500\b/', $source, 'Tolerance must come from app_settings.');
        $this->assertDoesNotMatchRegularExpression('/vehicle_id/', $source, 'No vehicle matching in V2 selection.');
    }

    // J — Read-only

    public function test_selection_writes_nothing(): void
    {
        $a = $this->createDriver(1.0, ['last_assigned_at' => '2026-10-01 09:00:00']);
        $b = $this->createDriver(1.2);
        $this->giveActiveOrders($a->id, 1);
        $order = $this->createOrder();

        $usersBefore = DB::table('users')->orderBy('id')->get()->toArray();
        $ordersBefore = DB::table('orders')->orderBy('id')->get()->toArray();

        DB::enableQueryLog();
        $selected = $this->engine->selectCandidate($order, 7.0, [999999]);
        $this->engine->eligibleCandidates($order, 7.0);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame($b->id, $selected->id);
        foreach ($queries as $query) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $query['query'], 'Only SELECT statements allowed.');
        }

        $this->assertEquals($usersBefore, DB::table('users')->orderBy('id')->get()->toArray());
        $this->assertEquals($ordersBefore, DB::table('orders')->orderBy('id')->get()->toArray());

        $fresh = Order::findOrFail($order->id);
        $this->assertNull($fresh->delivery_man_id);
        $this->assertSame('create', $fresh->status);
        $raw = DB::table('orders')->where('id', $order->id)->first();
        $this->assertNull($raw->assignment_proposed_at);
        $this->assertNull($raw->search_status);
        $this->assertNull($raw->search_started_at);
        $this->assertNull($raw->search_radius_current);
        $this->assertSame(0, (int) $raw->search_retry_count);
        $this->assertNull(DB::table('users')->where('id', $b->id)->value('last_assigned_at'));
        $this->assertFalse($selected->isDirty());
    }

    // K — Runtime callers

    public function test_engine_has_no_runtime_caller(): void
    {
        $service = realpath(app_path('Services/AutoAssignEngineV2.php'));
        // V2 engine family (Phase 3K orchestrator: itself without runtime caller, see its own test).
        $orchestrator = realpath(app_path('Services/AutoAssignV2SearchOrchestrator.php'));
        $runtime = realpath(app_path('Services/AutoAssignV2Runtime.php')); // Phase 3L runtime (entry points pinned by its own test)
        $acceptanceHook = realpath(app_path('Services/AutoAssignV2AcceptanceHook.php')); // Phase 3M acceptance hook
        $driverProposal = realpath(app_path('Services/AutoAssignV2DriverProposal.php')); // Phase 3N-D read-only Driver proposal view
        $callers = [];

        foreach ([app_path(), base_path('routes'), resource_path()] as $root) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php' || in_array($file->getRealPath(), [$service, $orchestrator, $runtime, $acceptanceHook, $driverProposal], true)) {
                    continue;
                }
                if (preg_match('/AutoAssignEngineV2|selectCandidate|eligibleCandidates/', file_get_contents($file->getPathname()))) {
                    $callers[] = $file->getPathname();
                }
            }
        }

        $this->assertSame([], $callers);
    }
}
