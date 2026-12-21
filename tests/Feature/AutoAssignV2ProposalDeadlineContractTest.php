<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Services\AutoAssignEngineV2;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Auto-Assign V2 — Phase 3N-C (specification): READ-ONLY proof of the deadline contract planned for
 * the Driver proposal endpoint. No production code: the formula below is the one the future endpoint
 * would publish (expires_at = stored assignment_proposed_at + assignment_response_timeout_seconds +
 * PROPOSED_AT_STORAGE_MARGIN_SECONDS), checked against the FROZEN 3I authority isProposalExpired()
 * at the exact boundary, for the current 60 s and the decided 120 s. Only app_settings is touched
 * (value restored); no order is written.
 */
class AutoAssignV2ProposalDeadlineContractTest extends TestCase
{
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
        $this->settingsBackup = (array) DB::table('app_settings')->select(['id', 'assignment_response_timeout_seconds'])->first();
    }

    protected function tearDown(): void
    {
        if ($this->settingsBackup !== null) {
            DB::table('app_settings')->where('id', $this->settingsBackup['id'])
                ->update(['assignment_response_timeout_seconds' => $this->settingsBackup['assignment_response_timeout_seconds']]);
        }
        parent::tearDown();
    }

    private function proposal(string $storedProposedAt): Order
    {
        $order = new Order();
        $order->setRawAttributes(['assignment_proposed_at' => $storedProposedAt]);

        return $order;
    }

    /** Planned endpoint formula (display contract), never an authority by itself. */
    private static function publishedExpiresAt(Order $order, int $timeoutSeconds): Carbon
    {
        return Carbon::parse($order->getAttributes()['assignment_proposed_at'], 'UTC')
            ->addSeconds($timeoutSeconds + AutoAssignEngineV2::PROPOSED_AT_STORAGE_MARGIN_SECONDS);
    }

    public static function timeouts(): array
    {
        return ['current 60 s' => [60], 'decided 120 s' => [120]];
    }

    /** @dataProvider timeouts */
    public function test_published_deadline_is_exactly_the_3i_expiry_boundary(int $timeout): void
    {
        DB::table('app_settings')->update(['assignment_response_timeout_seconds' => $timeout]);
        $engine = new AutoAssignEngineV2();
        $this->assertSame($timeout, $engine->assignmentResponseTimeoutSeconds(), 'Single backend source: app_settings.');

        $order = $this->proposal('2026-10-02 10:30:00');
        $expiresAt = self::publishedExpiresAt($order, $engine->assignmentResponseTimeoutSeconds());

        $this->assertSame(Carbon::parse('2026-10-02 10:30:00', 'UTC')->addSeconds($timeout + 1)->toIso8601String(), $expiresAt->toIso8601String());
        $this->assertFalse($engine->isProposalExpired($order, $expiresAt->copy()), 'Valid AT the published deadline (boundary included).');
        $this->assertTrue($engine->isProposalExpired($order, $expiresAt->copy()->addMicrosecond()), 'Expired 1 µs after it.');
        $this->assertFalse($engine->isProposalExpired($order, Carbon::parse('2026-10-02 10:30:00', 'UTC')->addSeconds($timeout)), 'Product timeout fully granted.');
    }

    public function test_120s_remaining_time_is_derived_from_the_server_deadline_never_reset(): void
    {
        DB::table('app_settings')->update(['assignment_response_timeout_seconds' => 120]);
        $engine = new AutoAssignEngineV2();
        $order = $this->proposal('2026-10-02 10:30:00');
        $expiresAt = self::publishedExpiresAt($order, $engine->assignmentResponseTimeoutSeconds());
        $this->assertSame('2026-10-02 10:32:01', $expiresAt->format('Y-m-d H:i:s'));

        // Opened at 10:30:45 -> ~76 s (75 s product + 1 s storage margin), never 120.
        $at = Carbon::parse('2026-10-02 10:30:45', 'UTC');
        $this->assertSame(76, (int) floor($at->diffInMilliseconds($expiresAt, false) / 1000));
        $this->assertFalse($engine->isProposalExpired($order, $at));

        // Opened at 10:31:50 -> ~11 s.
        $at = Carbon::parse('2026-10-02 10:31:50', 'UTC');
        $this->assertSame(11, (int) floor($at->diffInMilliseconds($expiresAt, false) / 1000));

        // Opened at 10:32:02 -> expired (EXPIRED, no buttons), remaining clamps to 0.
        $at = Carbon::parse('2026-10-02 10:32:02', 'UTC');
        $this->assertTrue($engine->isProposalExpired($order, $at));
        $this->assertSame(0, max(0, (int) floor($at->diffInMilliseconds($expiresAt, false) / 1000)));
    }
}
