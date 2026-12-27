<?php
namespace Safepay\Traits;

use Safepay\Models\Transaction;
use Safepay\Services\EscrowService;

trait HasPayments {
    /**
     * Use a FedaPay payment made by this user to validate an order. Succeeds only once per transaction.
     */
    public function chargeEscrow(string $transactionId, string $prestataireId, int|float $expectedAmount, ?string $currency = null): array {
        return app(EscrowService::class)->charge($transactionId, (string) $this->getKey(), $prestataireId, $expectedAmount, $currency);
    }

    public function releaseEscrow(string $transactionId){
        // Seul le client qui a payé peut libérer les fonds.
        if (!$this->paidEscrow($transactionId)) {
            return ['success' => false, 'message' => 'Transaction not found', 'error' => 'Transaction not found'];
        }

        return app(EscrowService::class)->release($transactionId);
    }

    /**
     * Freeze the funds of a payment made by this user until the application settles the dispute.
     */
    public function disputeEscrow(string $transactionId, ?string $reason = null): array {
        if (!$this->paidEscrow($transactionId)) {
            return ['success' => false, 'message' => 'Transaction not found', 'error' => 'Transaction not found'];
        }

        return app(EscrowService::class)->dispute($transactionId, $reason);
    }

    protected function paidEscrow(string $transactionId): bool {
        return Transaction::where('transaction_id', $transactionId)
            ->where('client_id', $this->getKey())
            ->exists();
    }

    public function escrowTransactions(){
        return Transaction::where('client_id', $this->getKey());
    }
}
