<?php

namespace App\Console\Commands;

use App\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class OrderAutoCancelCommand extends Command
{

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'order:autocancel';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Order Cancelled Successfully!';

    /**
     * Search states of an Auto-Assign V2 search (phase 3K) that must never be cancelled silently:
     * 'searching' (still looking for a Driver) and 'paused' (waiting for the client's "Continue").
     */
    private const PROTECTED_V2_SEARCH_STATUSES = ['searching', 'paused'];

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $now = Carbon::now()->addMinutes(30);

        // Candidates read without lock; each one is re-checked under its row lock before cancelling.
        $candidateIds = $this->cancellable($now)->pluck('id');

        foreach ($candidateIds as $orderId) {
            // One row lock per transaction (the order row, first lock of every Auto-Assign V2
            // operation too): no deadlock cycle. Cancel only if ALL conditions still hold after the
            // lock (still 'create', still due, not an active/paused V2 search); otherwise skip.
            DB::transaction(function () use ($orderId, $now) {
                $order = $this->cancellable($now)->whereKey($orderId)->lockForUpdate()->first();
                if ($order === null) {
                    return;
                }

                $order->status = 'cancelled';
                $order->save();
            });
        }

        return Command::SUCCESS;
    }

    /**
     * Historical rule (unchanged): 'create' orders whose pickup end_time is before now + 30 min,
     * minus the orders engaged in an Auto-Assign V2 search (search started and searching/paused).
     * Legacy orders have search_started_at = NULL and search_status = NULL: still cancelled as before.
     */
    private function cancellable(Carbon $limit): Builder
    {
        return Order::where('status', 'create')
            ->whereRaw("STR_TO_DATE(JSON_UNQUOTE(JSON_EXTRACT(pickup_point, '$.end_time')), '%Y-%m-%d %H:%i') < ?", [$limit])
            ->where(function (Builder $query) {
                $query->whereNull('search_started_at')
                    ->orWhereNull('search_status')
                    ->orWhereNotIn('search_status', self::PROTECTED_V2_SEARCH_STATUSES);
            });
    }
}
