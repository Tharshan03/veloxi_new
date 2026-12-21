<?php

namespace Tests\Feature;

use App\Exceptions\AutoAssignV2ConfigurationException;
use App\Models\User;
use App\Services\AutoAssignEngineV2;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Auto-Assign V2 — Phase 3B partial gate: account authorization + voluntary availability + capacity.
 *
 * Runs ONLY against the local test database (veloxi_local_test). Every test is wrapped
 * in a transaction that is rolled back: fixtures and setting changes never persist.
 */
class AutoAssignV2AvailabilityGateTest extends TestCase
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
        DB::table('app_settings')->update(['max_active_orders' => 5]);
    }

    /**
     * Baseline valid Driver; $overrides replaces individual columns.
     */
    private function createDriver(array $overrides = []): User
    {
        $suffix = uniqid('gatev2_', true);

        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Gate V2 test driver',
            'email' => $suffix . '@example.test',
            'username' => $suffix,
            'password' => 'not-a-real-hash',
            'user_type' => 'delivery_man',
            'status' => 1,
            'email_verified_at' => now(),
            'otp_verify_at' => now(),
            'document_verified_at' => now(),
            'is_available' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        return User::withTrashed()->findOrFail($id);
    }

    private function createOrders(int $driverId, string $status, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::table('orders')->insert([
                'delivery_man_id' => $driverId,
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    // Baseline

    public function test_valid_driver_passes(): void
    {
        $this->assertTrue($this->engine->passesAvailabilityAndCapacityGate($this->createDriver()));
    }

    // Each gate fails independently

    public function test_missing_user_fails(): void
    {
        $this->assertFalse($this->engine->passesAvailabilityAndCapacityGate(null));
    }

    public function test_unsaved_user_fails(): void
    {
        $driver = (new User())->forceFill([
            'user_type' => 'delivery_man',
            'status' => 1,
            'email_verified_at' => now(),
            'otp_verify_at' => now(),
            'document_verified_at' => now(),
            'is_available' => true,
        ]);

        $this->assertFalse($this->engine->passesAvailabilityAndCapacityGate($driver));
    }

    public function test_soft_deleted_driver_fails(): void
    {
        $driver = $this->createDriver(['deleted_at' => now()]);

        $this->assertFalse($this->engine->passesAvailabilityAndCapacityGate($driver));
    }

    public static function wrong_user_types(): array
    {
        return [['client'], ['admin'], ['']];
    }

    /** @dataProvider wrong_user_types */
    public function test_wrong_user_type_fails(string $userType): void
    {
        $driver = $this->createDriver(['user_type' => $userType]);

        $this->assertFalse($this->engine->passesAvailabilityAndCapacityGate($driver));
    }

    public function test_inactive_account_fails_even_when_available(): void
    {
        $driver = $this->createDriver(['status' => 0, 'is_available' => 1]);

        $this->assertFalse($this->engine->passesAvailabilityAndCapacityGate($driver));
    }

    public static function verification_columns(): array
    {
        return [['email_verified_at'], ['otp_verify_at'], ['document_verified_at']];
    }

    /** @dataProvider verification_columns */
    public function test_missing_verification_fails(string $column): void
    {
        $driver = $this->createDriver([$column => null]);

        $this->assertFalse($this->engine->passesAvailabilityAndCapacityGate($driver));
    }

    public function test_unavailable_driver_with_active_account_fails(): void
    {
        $driver = $this->createDriver(['status' => 1, 'is_available' => 0]);

        $this->assertFalse($this->engine->passesAvailabilityAndCapacityGate($driver));
    }

    // Availability x capacity

    public function test_available_with_capacity_4_of_5_passes(): void
    {
        $driver = $this->createDriver();
        $this->createOrders($driver->id, 'active', 4);

        $this->assertTrue($this->engine->passesAvailabilityAndCapacityGate($driver));
    }

    public function test_available_with_capacity_5_of_5_fails(): void
    {
        $driver = $this->createDriver();
        $this->createOrders($driver->id, 'courier_assigned', 5);

        $this->assertFalse($this->engine->passesAvailabilityAndCapacityGate($driver));
    }

    public function test_available_with_capacity_above_max_fails(): void
    {
        $driver = $this->createDriver();
        $this->createOrders($driver->id, 'courier_assigned', 6);

        $this->assertFalse($this->engine->passesAvailabilityAndCapacityGate($driver));
    }

    public function test_unavailable_with_empty_capacity_fails(): void
    {
        $driver = $this->createDriver(['is_available' => 0]);

        $this->assertSame(0, $this->engine->activeOrderCount($driver->id));
        $this->assertFalse($this->engine->passesAvailabilityAndCapacityGate($driver));
    }

    public function test_non_capacity_statuses_do_not_block_the_gate(): void
    {
        $driver = $this->createDriver();
        foreach (['pending', 'delayed', 'reschedule', 'failed', 'completed', 'cancelled'] as $status) {
            $this->createOrders($driver->id, $status, 2);
        }

        $this->assertTrue($this->engine->passesAvailabilityAndCapacityGate($driver));
    }

    public function test_gate_follows_configured_limit(): void
    {
        $driver = $this->createDriver();
        $this->createOrders($driver->id, 'active', 3);

        DB::table('app_settings')->update(['max_active_orders' => 3]);
        $this->assertFalse($this->engine->passesAvailabilityAndCapacityGate($driver));

        DB::table('app_settings')->update(['max_active_orders' => 4]);
        $this->assertTrue($this->engine->passesAvailabilityAndCapacityGate($driver));
    }

    // Configuration failure (Phase 3 semantics preserved)

    public function test_missing_configuration_throws_for_otherwise_valid_driver(): void
    {
        $driver = $this->createDriver();
        DB::table('app_settings')->delete();

        $this->expectException(AutoAssignV2ConfigurationException::class);
        $this->engine->passesAvailabilityAndCapacityGate($driver);
    }

    public function test_invalid_configuration_throws_for_otherwise_valid_driver(): void
    {
        $driver = $this->createDriver();
        DB::table('app_settings')->update(['max_active_orders' => 0]);

        $this->expectException(AutoAssignV2ConfigurationException::class);
        $this->engine->passesAvailabilityAndCapacityGate($driver);
    }

    public function test_configuration_is_not_read_when_an_earlier_check_fails(): void
    {
        $driver = $this->createDriver(['is_available' => 0]);
        DB::table('app_settings')->delete();

        // Documented short-circuit: still fails closed, capacity (and its config) is never reached.
        $this->assertFalse($this->engine->passesAvailabilityAndCapacityGate($driver));
    }

    // Representative local data (read-only: no fixture, no write)

    public function test_existing_driver_9_read_only(): void
    {
        $driver = User::find(9);

        // Local snapshot: authorized and verified, but is_available=0, 3 capacity orders.
        $this->assertSame(1, $driver->status);
        $this->assertFalse($driver->is_available);
        $this->assertSame(3, $this->engine->activeOrderCount(9));
        $this->assertFalse($this->engine->passesAvailabilityAndCapacityGate($driver));
    }

    public function test_existing_driver_15_read_only(): void
    {
        $driver = User::find(15);

        // Local snapshot: account inactive (status=0), is_available=0, 5 capacity orders.
        $this->assertSame(0, $driver->status);
        $this->assertFalse($driver->is_available);
        $this->assertSame(5, $this->engine->activeOrderCount(15));
        $this->assertFalse($this->engine->passesAvailabilityAndCapacityGate($driver));
    }
}
