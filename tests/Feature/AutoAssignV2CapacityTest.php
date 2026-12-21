<?php

namespace Tests\Feature;

use App\Exceptions\AutoAssignV2ConfigurationException;
use App\Models\AppSetting;
use App\Services\AutoAssignEngineV2;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Auto-Assign V2 — Phase 3 capacity foundation.
 *
 * Runs ONLY against the local test database (veloxi_local_test). Every test is wrapped
 * in a transaction that is rolled back: fixtures and setting changes never persist.
 */
class AutoAssignV2CapacityTest extends TestCase
{
    use DatabaseTransactions;

    private AutoAssignEngineV2 $engine;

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

        $this->engine = new AutoAssignEngineV2();
    }

    private function createDriver(): int
    {
        $suffix = uniqid('capv2_', true);

        return DB::table('users')->insertGetId([
            'name' => 'Capacity V2 test driver',
            'email' => $suffix . '@example.test',
            'username' => $suffix,
            'password' => 'not-a-real-hash',
            'user_type' => 'delivery_man',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createOrders(int $driverId, string $status, int $count = 1, bool $deleted = false): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::table('orders')->insert([
                'delivery_man_id' => $driverId,
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
                'deleted_at' => $deleted ? now() : null,
            ]);
        }
    }

    private function setMaxActiveOrders($value): void
    {
        DB::table('app_settings')->update(['max_active_orders' => $value]);
    }

    // A. Counted statuses

    public static function counted_statuses(): array
    {
        return array_map(fn ($s) => [$s], AutoAssignEngineV2::CAPACITY_STATUSES);
    }

    /** @dataProvider counted_statuses */
    public function test_status_consumes_capacity(string $status): void
    {
        $driver = $this->createDriver();
        $this->createOrders($driver, $status);

        $this->assertSame(1, $this->engine->activeOrderCount($driver));
    }

    public static function excluded_statuses(): array
    {
        return array_map(fn ($s) => [$s], [
            'create', 'draft', 'pending', 'delayed', 'reschedule', 'failed', 'completed', 'cancelled',
            'courier_pending', 'unexpected_status',
        ]);
    }

    /** @dataProvider excluded_statuses */
    public function test_status_does_not_consume_capacity(string $status): void
    {
        $driver = $this->createDriver();
        $this->createOrders($driver, $status, 3);

        $this->assertSame(0, $this->engine->activeOrderCount($driver));
    }

    public function test_canonical_status_list_is_exactly_the_five_v2_statuses(): void
    {
        $this->assertSame(
            ['courier_assigned', 'active', 'courier_picked_up', 'courier_departed', 'courier_arrived'],
            AutoAssignEngineV2::CAPACITY_STATUSES
        );
    }

    public function test_soft_deleted_counted_order_does_not_count(): void
    {
        $driver = $this->createDriver();
        $this->createOrders($driver, 'courier_assigned', 2, deleted: true);
        $this->createOrders($driver, 'courier_assigned', 1);

        $this->assertSame(1, $this->engine->activeOrderCount($driver));
    }

    public function test_only_the_given_drivers_orders_are_counted(): void
    {
        $driver = $this->createDriver();
        $other = $this->createDriver();
        $this->createOrders($other, 'active', 4);
        $this->createOrders($driver, 'active', 1);

        $this->assertSame(1, $this->engine->activeOrderCount($driver));
    }

    public function test_mixed_statuses_count_only_v2_statuses(): void
    {
        $driver = $this->createDriver();
        foreach (AutoAssignEngineV2::CAPACITY_STATUSES as $status) {
            $this->createOrders($driver, $status);
        }
        foreach (['pending', 'delayed', 'reschedule', 'failed', 'completed', 'cancelled', 'create', 'draft'] as $status) {
            $this->createOrders($driver, $status);
        }

        $this->assertSame(5, $this->engine->activeOrderCount($driver));
    }

    // B. Boundaries (max_active_orders = 5)

    public static function boundaries(): array
    {
        return [
            '0 existing' => [0, true],
            '1 existing' => [1, true],
            '2 existing' => [2, true],
            '3 existing' => [3, true],
            '4 existing' => [4, true],
            '5 existing' => [5, false],
            '6 existing' => [6, false],
        ];
    }

    /** @dataProvider boundaries */
    public function test_capacity_boundary(int $existing, bool $expected): void
    {
        $this->setMaxActiveOrders(5);
        $driver = $this->createDriver();
        $this->createOrders($driver, 'courier_assigned', $existing);

        $this->assertSame($existing, $this->engine->activeOrderCount($driver));
        $this->assertSame($expected, $this->engine->hasCapacity($driver));
    }

    public function test_four_to_five_boundary_and_no_sixth_order(): void
    {
        $this->setMaxActiveOrders(5);
        $driver = $this->createDriver();
        $this->createOrders($driver, 'active', 4);

        // 4 existing: one more allowed, reaching the ceiling of 5.
        $this->assertTrue($this->engine->hasCapacity($driver));

        $this->createOrders($driver, 'courier_assigned', 1);

        // 5 existing: saturated, a 6th order is refused (the old "<=" semantics would allow it).
        $this->assertSame(5, $this->engine->activeOrderCount($driver));
        $this->assertFalse($this->engine->hasCapacity($driver));
    }

    // C. Configuration

    public function test_max_active_orders_is_read_from_app_settings(): void
    {
        $this->setMaxActiveOrders(7);
        $this->assertSame(7, $this->engine->maxActiveOrders());

        $this->setMaxActiveOrders(5);
        $this->assertSame(5, $this->engine->maxActiveOrders());
    }

    public function test_changing_the_setting_changes_the_capacity_result(): void
    {
        $driver = $this->createDriver();
        $this->createOrders($driver, 'active', 3);

        $this->setMaxActiveOrders(5);
        $this->assertTrue($this->engine->hasCapacity($driver));

        $this->setMaxActiveOrders(3);
        $this->assertFalse($this->engine->hasCapacity($driver));

        $this->setMaxActiveOrders(4);
        $this->assertTrue($this->engine->hasCapacity($driver));
    }

    public function test_missing_app_settings_row_fails_closed(): void
    {
        $driver = $this->createDriver();
        DB::table('app_settings')->delete();

        $this->expectException(AutoAssignV2ConfigurationException::class);
        $this->engine->hasCapacity($driver);
    }

    public function test_null_setting_in_database_fails_closed(): void
    {
        // Column is NOT NULL: simulate a row that yields NULL (e.g. manual/legacy data).
        $this->expectException(AutoAssignV2ConfigurationException::class);
        AutoAssignEngineV2::resolveMaxActiveOrders((new AppSetting())->setRawAttributes(['max_active_orders' => null]));
    }

    public function test_missing_column_fails_closed(): void
    {
        // Production state before the Phase 1 app_settings migration: the attribute does not exist.
        $setting = (new AppSetting())->setRawAttributes(['id' => 1, 'auto_assign' => 1, 'distance' => 40]);

        $this->expectException(AutoAssignV2ConfigurationException::class);
        AutoAssignEngineV2::resolveMaxActiveOrders($setting);
    }

    public function test_null_row_fails_closed(): void
    {
        $this->expectException(AutoAssignV2ConfigurationException::class);
        AutoAssignEngineV2::resolveMaxActiveOrders(null);
    }

    public static function invalid_values(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'empty string' => [''],
            'text' => ['abc'],
            'decimal' => ['2.5'],
            'boolean' => [true],
        ];
    }

    /** @dataProvider invalid_values */
    public function test_invalid_setting_fails_closed($value): void
    {
        $this->expectException(AutoAssignV2ConfigurationException::class);
        AutoAssignEngineV2::resolveMaxActiveOrders((new AppSetting())->setRawAttributes(['max_active_orders' => $value]));
    }

    public function test_zero_in_database_fails_closed_instead_of_saturating_or_opening(): void
    {
        $driver = $this->createDriver();
        $this->setMaxActiveOrders(0);

        $this->expectException(AutoAssignV2ConfigurationException::class);
        $this->engine->hasCapacity($driver);
    }

    public function test_no_hardcoded_fallback_in_service(): void
    {
        $source = file_get_contents(app_path('Services/AutoAssignEngineV2.php'));

        $this->assertDoesNotMatchRegularExpression('/\?\?|\?:/', $source, 'No null-coalescing/elvis fallback allowed.');
        $this->assertDoesNotMatchRegularExpression('/\b5\b/', $source, 'The limit must not be hardcoded in the service.');
    }

    // D. Existing representative local data (read-only: no fixture, no write)

    public function test_existing_driver_9_read_only(): void
    {
        $this->assertSame(3, $this->engine->activeOrderCount(9));
        $this->assertSame(5, $this->engine->maxActiveOrders());
        $this->assertTrue($this->engine->hasCapacity(9));
    }

    public function test_existing_driver_15_read_only(): void
    {
        $this->assertSame(5, $this->engine->activeOrderCount(15));
        $this->assertSame(5, $this->engine->maxActiveOrders());
        $this->assertFalse($this->engine->hasCapacity(15));
    }
}
