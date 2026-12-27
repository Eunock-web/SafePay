<?php
namespace Safepay\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Safepay\Enums\TransactionStatus;
use Safepay\Jobs\ReleaseEscrowJob;
use Safepay\Models\Transaction;
use Safepay\Models\TransactionLog;
use Exception;

class EscrowService
{
    protected FedapayService $fedapayService;

    public function __construct(FedapayService $fedapayService)
    {
        $this->fedapayService = $fedapayService;
    }

    /**
     * Save a verified FedaPay transaction in the Transaction and TransactionLog tables.
     *
     * Idempotent : a transaction already locked, being released or released is never overwritten,
     * so a replayed webhook cannot put released funds back in escrow.
     *
     * The client and the prestataire always come from the `client_id` / `prestataire_id` keys of the FedaPay
     * transaction's custom_metadata. $clientId / $prestataireId are only compared with them: a caller can never
     * claim a payment that was not made for them.
     *
     * This only records the payment. To validate an order, use charge(), which consumes it once.
     * A result with `retryable => true` is a transient failure the caller should retry.
     */
    public function handleTransaction(string $transactionId, $prestataireId = null, $clientId = null)
    {
        $verification = $this->fedapayService->verifyCollect($transactionId);
        $txData = $verification['data'] ?? null;

        if (!$txData) {
            // FedaPay unreachable or transaction not retrievable: this is not a declined payment.
            return $this->failure($verification['error'] ?? 'Unable to verify the transaction') + ['retryable' => true];
        }

        $metadata = json_decode(json_encode($txData->custom_metadata ?? null), true) ?: [];
        $ownerId = $this->metadataId($metadata, 'client_id');
        $payeeId = $this->metadataId($metadata, 'prestataire_id');
        $fedapayId = (string) ($txData->id ?? $transactionId);
        $approved = ($verification['success'] ?? false) === true;

        if ($ownerId === null || $payeeId === null || ($approved && !isset($txData->amount))) {
            Log::error('Safepay: client_id / prestataire_id metadata or amount missing for transaction', ['transaction_id' => $fedapayId]);
            return $this->failure('Missing client_id, prestataire_id or amount');
        }

        if (($clientId !== null && (string) $clientId !== $ownerId) || ($prestataireId !== null && (string) $prestataireId !== $payeeId)) {
            Log::warning('Safepay: client or prestataire does not match the FedaPay metadata', ['transaction_id' => $fedapayId]);
            return $this->failure('Transaction does not match this client and prestataire');
        }

        try {
            $result = DB::transaction(function () use ($txData, $metadata, $ownerId, $payeeId, $fedapayId, $approved) {
                $existing = Transaction::where('transaction_id', $fedapayId)->lockForUpdate()->first();

                // Replay protection: only a missing or failed transaction can be (re)written.
                if ($existing && $existing->status !== TransactionStatus::Failed->value) {
                    // Refunded or canceled since it was recorded: the row is kept, but it is no longer a valid payment.
                    return $approved
                        ? ['success' => true, 'message' => 'Transaction already processed', 'transaction' => $existing]
                        : $this->failure('Transaction declined or failed');
                }

                $status = $approved ? TransactionStatus::EscrowLock : TransactionStatus::Failed;

                TransactionLog::create([
                    'transaction_id' => $fedapayId,
                    'client_id' => $ownerId,
                    'prestataire_id' => $payeeId,
                    'description' => $txData->description ?? ($approved ? 'Success transaction' : 'Failed transaction'),
                    'status' => $txData->status ?? $status->value,
                    'metadata' => $metadata,
                ]);

                $transaction = Transaction::updateOrCreate(
                    ['transaction_id' => $fedapayId],
                    [
                        'client_id' => $ownerId,
                        'prestataire_id' => $payeeId,
                        'amount' => $txData->amount ?? 0,
                        'currency' => data_get($txData, 'currency.iso', 'XOF'),
                        'payment_method' => $txData->mode ?? 'unknown',
                        'description' => $txData->description ?? null,
                        'status' => $status->value,
                    ]
                );

                return $approved
                    ? ['success' => true, 'message' => 'Transaction created successfully and locked', 'transaction' => $transaction, 'locked' => true]
                    : $this->failure('Transaction declined or failed');
            });

            if ($result['locked'] ?? false) {
                $this->scheduleAutoRelease($fedapayId);
            }
            unset($result['locked']);

            return $result;
        } catch (Exception $e) {
            Log::error('Safepay handleTransaction failed: ' . $e->getMessage(), ['transaction_id' => $fedapayId]);
            return $this->failure('Database error while saving the transaction') + ['retryable' => true];
        }
    }

    /**
     * Use a payment to validate an order. Succeeds only once per FedaPay transaction, only for the client who
     * paid and only for the exact expected amount, so one payment can never validate two orders.
     *
     * On success, `transaction` holds the recorded Transaction. `already_charged => true` means that the payment
     * is valid but has already been used.
     */
    public function charge(string $transactionId, string $clientId, string $prestataireId, int|float $expectedAmount): array
    {
        $result = $this->handleTransaction($transactionId, $prestataireId, $clientId);

        if ($result['success'] !== true) {
            return $result;
        }

        $transaction = $result['transaction'];

        if (round((float) $transaction->amount, 2) !== round((float) $expectedAmount, 2)) {
            Log::warning('Safepay: paid amount does not match the expected amount', [
                'transaction_id' => $transaction->transaction_id,
                'amount' => $transaction->amount,
                'expected' => $expectedAmount,
            ]);
            return $this->failure('Paid amount does not match the expected amount');
        }

        // Atomic: of two concurrent calls, only one can update the row.
        $charged = Transaction::whereKey($transaction->getKey())
            ->where('client_id', $clientId)
            ->whereNull('charged_at')
            ->update(['charged_at' => now()]);

        if ($charged !== 1) {
            return $this->failure('Transaction already charged') + ['already_charged' => true];
        }

        return ['success' => true, 'message' => $result['message'], 'transaction' => $transaction->refresh()];
    }

    /**
     * Release escrow funds to the prestataire. Does not check who is asking: from a user request, call
     * releaseEscrow() on the client instead.
     *
     * Status flow: escrow_lock -> releasing -> released. `released` means FedaPay confirmed the payout was sent;
     * until then a successful result has `status => 'releasing'` and syncPayout() finishes the job.
     * The transaction only goes back to escrow_lock when we are sure no money left.
     */
    public function release(string $transactionId)
    {
        // The `releasing` claim must be committed before FedaPay is called. Inside a caller's transaction, a rollback
        // would erase it after the money left, and the next release would pay again.
        // One level is tolerated in unit tests, for RefreshDatabase.
        if (DB::transactionLevel() > (app()->runningUnitTests() ? 1 : 0)) {
            Log::error('Safepay: release() called inside a database transaction', ['transaction_id' => $transactionId]);
            return $this->failure('release() must not be called inside a database transaction');
        }

        $payoutCreated = false;

        try {
            $txDetails = DB::transaction(function () use ($transactionId) {
                $transaction = Transaction::where('transaction_id', $transactionId)
                    ->lockForUpdate()
                    ->first();

                if (!$transaction) {
                    return ['error' => 'Transaction not found'];
                }

                if ($transaction->status !== TransactionStatus::EscrowLock->value) {
                    return ['error' => 'Transaction is not active in escrow'];
                }

                $prestataireInfo = config('auth.providers.users.model')::find($transaction->prestataire_id);

                if (!$prestataireInfo) {
                    return ['error' => 'Prestataire details not found'];
                }

                $commission = $this->calculateCommission((float) $transaction->amount);
                $payoutAmount = (int) round((float) $transaction->amount) - $commission;

                if ($payoutAmount <= 0) {
                    return ['error' => 'Amount is not enough to cover the commission'];
                }

                // Claim the transaction before talking to FedaPay: a concurrent release now fails the status check.
                // payout_id is cleared so that syncPayout() cannot act on the payout of a previous failed attempt.
                $transaction->update(['status' => TransactionStatus::Releasing->value, 'commission' => $commission, 'payout_id' => null]);

                return [
                    'amount' => $transaction->amount,
                    'payout_amount' => $payoutAmount,
                    'currency' => $transaction->currency ?? 'XOF',
                    'description' => $transaction->description,
                    'prestataire' => $prestataireInfo,
                ];
            });

            if (isset($txDetails['error'])) {
                return $this->failure($txDetails['error']);
            }

            // The payment may have been refunded since it was locked.
            $verification = $this->fedapayService->verifyCollect($transactionId);

            if (($verification['success'] ?? false) !== true) {
                Log::warning('Safepay: release refused, payment not confirmed by FedaPay', [
                    'transaction_id' => $transactionId,
                    'fedapay_status' => $verification['data']->status ?? null,
                ]);
                $this->setStatus($transactionId, TransactionStatus::EscrowLock);
                return $this->failure("Le paiement n'est pas confirmé par FedaPay, les fonds restent bloqués.");
            }

            $data = [
                'amount' => $txDetails['payout_amount'],
                'currency' => ['iso' => $txDetails['currency']],
                'description' => 'Payout for transaction: ' . $txDetails['description'],
                // Unique per attempt: FedaPay asks never to reuse a reference.
                'merchant_reference' => 'SAFEPAY-' . $transactionId . '-' . now()->format('YmdHis'),
                'customer' => [
                    'firstname' => $txDetails['prestataire']->firstname,
                    'lastname' => $txDetails['prestataire']->lastname,
                    'email' => $txDetails['prestataire']->email,
                    'phone_number' => [
                        'number' => $txDetails['prestataire']->phone ?? '',
                        'country' => $txDetails['prestataire']->country ?? 'BJ'
                    ]
                ]
            ];

            $payout = $this->fedapayService->payout($data);

            if (!($payout['success'] === true && isset($payout['data']))) {
                // Nothing was sent: safe to unlock.
                $this->setStatus($transactionId, TransactionStatus::EscrowLock);
                return $this->failure('La demande de création du paiement a échoué sur FedaPay.');
            }

            $payoutCreated = true;
            $payoutId = (string) ($payout['data']->id ?? '');
            Transaction::where('transaction_id', $transactionId)->update(['payout_id' => $payoutId]);

            try {
                $payout['data']->sendNow();
            } catch (Exception $e) {
                // Ambiguous (timeout...): FedaPay may have sent the funds. Keep `releasing`, syncPayout() will settle it.
                Log::error('Payout execution failed, status to be confirmed: ' . $e->getMessage(), ['transaction_id' => $transactionId, 'payout_id' => $payoutId]);
                return $this->failure('Une erreur est survenue lors de la finalisation du transfert.');
            }

            return $this->applyPayoutStatus($transactionId, $payoutId, (string) ($payout['data']->status ?? ''));
        } catch (Exception $e) {
            Log::error('Release method failed: ' . $e->getMessage(), ['transaction_id' => $transactionId, 'payout_created' => $payoutCreated]);

            if (!$payoutCreated) {
                Transaction::where('transaction_id', $transactionId)
                    ->where('status', TransactionStatus::Releasing->value)
                    ->update(['status' => TransactionStatus::EscrowLock->value]);
            }

            return $this->failure("Une erreur d'exécution interne est survenue.");
        }
    }

    /**
     * Ask FedaPay for the outcome of a payout left in `releasing` and update the transaction accordingly.
     */
    public function syncPayout(Transaction $transaction): array
    {
        $payoutId = (string) $transaction->payout_id;

        if ($transaction->status !== TransactionStatus::Releasing->value || $payoutId === '') {
            return $this->failure('No payout awaiting confirmation');
        }

        $payout = $this->fedapayService->retrievePayout($payoutId);

        if (($payout['success'] ?? false) !== true) {
            return $this->failure($payout['error'] ?? 'Unable to retrieve the payout');
        }

        return $this->applyPayoutStatus($transaction->transaction_id, $payoutId, (string) ($payout['data']->status ?? ''));
    }

    /**
     * Only `sent` and `failed` are final; any other payout status leaves the transaction in `releasing`.
     */
    protected function applyPayoutStatus(string $transactionId, string $payoutId, string $payoutStatus): array
    {
        $awaiting = Transaction::where('transaction_id', $transactionId)
            ->where('payout_id', $payoutId)
            ->where('status', TransactionStatus::Releasing->value);

        if ($payoutStatus === 'sent') {
            $awaiting->update(['status' => TransactionStatus::Released->value]);

            return ['success' => true, 'message' => 'Payout successfully processed', 'status' => TransactionStatus::Released->value];
        }

        if ($payoutStatus === 'failed') {
            // FedaPay confirmed that nothing was delivered: safe to unlock.
            $awaiting->update(['status' => TransactionStatus::EscrowLock->value]);
            Log::error('Safepay: payout failed, funds back in escrow', ['transaction_id' => $transactionId, 'payout_id' => $payoutId]);

            return $this->failure('Le versement a échoué sur FedaPay, les fonds restent bloqués.');
        }

        return ['success' => true, 'message' => 'Payout started, awaiting confirmation', 'status' => TransactionStatus::Releasing->value];
    }

    /**
     * Platform fee (config safepay.commission, in %) withheld from the payout, rounded to the currency unit.
     */
    public function calculateCommission(float $amount): int
    {
        $rate = (float) config('safepay.commission', 0);

        return $rate > 0 ? (int) round($amount * $rate / 100) : 0;
    }

    /**
     * Auto-release the funds after config safepay.escrow_delay hours (0 / null disables it).
     * Skipped on the sync queue driver, which ignores delays and would release immediately.
     */
    protected function scheduleAutoRelease(string $transactionId): void
    {
        $hours = (float) config('safepay.escrow_delay', 0);

        if ($hours <= 0) {
            return;
        }

        $connection = config('queue.default');
        if (config("queue.connections.$connection.driver") === 'sync') {
            Log::warning('Safepay: auto-release skipped, the sync queue driver cannot delay jobs.', ['transaction_id' => $transactionId]);
            return;
        }

        ReleaseEscrowJob::dispatch($transactionId)->delay(now()->addMinutes((int) round($hours * 60)));
    }

    /**
     * `message` and `error` carry the same text: callers historically read one or the other.
     */
    protected function failure(string $message): array
    {
        return ['success' => false, 'message' => $message, 'error' => $message];
    }

    protected function metadataId(array $metadata, string $key): ?string
    {
        $value = $metadata[$key] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    protected function setStatus(string $transactionId, TransactionStatus $status): void
    {
        Transaction::where('transaction_id', $transactionId)->update(['status' => $status->value]);
    }
}
