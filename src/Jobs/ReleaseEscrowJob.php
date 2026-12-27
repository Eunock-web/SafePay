<?php

namespace Safepay\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Safepay\Enums\TransactionStatus;
use Safepay\Models\Transaction;

/**
 * No longer dispatched: safepay:release-due now releases the funds, with retries.
 * Kept for the jobs still waiting in the queue when upgrading from v1, which it hands over to that command.
 *
 * @deprecated 2.0
 */
class ReleaseEscrowJob implements ShouldQueue
{
    use Queueable;
    use Dispatchable;
    use InteractsWithQueue;
    use SerializesModels;

    public function __construct(public string $transactionId)
    {
    }

    public function handle(): void
    {
        Transaction::where('transaction_id', $this->transactionId)
            ->where('status', TransactionStatus::EscrowLock->value)
            ->whereNull('release_at')
            ->update(['release_at' => now()]);
    }
}
