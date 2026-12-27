<?php
namespace Safepay\Traits;

use Safepay\Models\Transaction;
use Safepay\Services\EscrowService;

trait HasPayments {
    /**
     * Use a FedaPay payment made by this user to validate an order. Succeeds only once per transaction.
     */
    public function chargeEscrow(string $transactionId, string $prestataireId, int|float $expectedAmount): array {
        return app(EscrowService::class)->charge($transactionId, (string) $this->getKey(), $prestataireId, $expectedAmount);
    }

    public function releaseEscrow(string $transactionId){
        // Seul le client qui a payé peut libérer les fonds.
        $owned = Transaction::where('transaction_id', $transactionId)
            ->where('client_id', $this->getKey())
            ->exists();

        if (!$owned) {
            return ['success' => false, 'message' => 'Transaction not found'];
        }

        return app(EscrowService::class)->release($transactionId);
    }

    public function escrowTransactions(){
        return Transaction::where('client_id', $this->getKey());
    }
}
