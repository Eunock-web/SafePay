<?php

namespace Safepay\Console;

use Illuminate\Console\Command;
use Safepay\Enums\TransactionStatus;
use Safepay\Models\Transaction;
use Safepay\Services\EscrowService;

class SyncPayoutsCommand extends Command
{
    protected $signature = 'safepay:sync-payouts';

    protected $description = 'Confirm with FedaPay the payouts that are still being processed';

    public function handle(EscrowService $escrowService): int
    {
        $escrowService->unlockInterruptedReleases();

        Transaction::where('status', TransactionStatus::Releasing->value)
            ->whereNotNull('payout_id')
            ->lazyById()
            ->each(function (Transaction $transaction) use ($escrowService) {
                $result = $escrowService->syncPayout($transaction);
                $this->line("{$transaction->transaction_id}: {$result['message']}");
            });

        return self::SUCCESS;
    }
}
