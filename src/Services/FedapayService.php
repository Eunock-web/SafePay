<?php
namespace Safepay\Services;

use InvalidArgumentException;
use FedaPay\Currency;
use FedaPay\FedaPay;
use FedaPay\Payout as FedapayPayout;
use FedaPay\Transaction as FedaPayTransaction;
use Illuminate\Support\Facades\Log;

class FedapayService{
        public function __construct(){
            $secretKey = config('safepay.secret_key');
            $environment = config('safepay.environment');

            if (empty($secretKey) || empty($environment)) {
                throw new InvalidArgumentException('Configuration FedaPay incomplète. Vérifiez votre .env');
            }

            if (app()->isProduction() && !in_array($environment, ['live', 'production'], true)) {
                Log::warning("Safepay: FEDAPAY_ENVIRONMENT vaut '$environment' en production, les paiements reçus sont fictifs.");
            }

            FedaPay::setApiKey($secretKey);
            FedaPay::setEnvironment($environment);

        }

        public function verifyCollect(string $transactionId){
            try {
                // Verify the status of the transaction in question
                $transaction = FedaPayTransaction::retrieve($transactionId);

                // `transferred`: paid, and FedaPay already moved the funds to the merchant's account.
                if (!in_array($transaction->status, ['approved', 'transferred'], true)) {
                    return [
                        'success' => false,
                        'message' => 'Transaction denied',
                        'data' => $transaction
                    ];
                }

                return [
                    'success' => true,
                    'message' => 'Transaction successfully',
                    'data' => $transaction
                ];
            } catch (\Exception $e) {
                Log::error('FedaPay verifyCollect exception: ' . $e->getMessage(), ['transaction_id' => $transactionId]);
                return [
                    'success' => false,
                    'error' => 'Une erreur est survenue lors de la vérification de la transaction.',
                ];
            }
        }

        /**
         * ISO code of a FedaPay transaction's currency. FedaPay usually returns only a `currency_id`.
         * Null when FedaPay cannot be reached: guessing could pay out in the wrong currency.
         */
        public function currencyIso(object $transaction): ?string {
            $default = config('safepay.currency', 'XOF');
            $iso = data_get($transaction, 'currency.iso');

            if ($iso || !isset($transaction->currency_id)) {
                return $iso ?: $default;
            }

            try {
                $iso = data_get(Currency::retrieve($transaction->currency_id), 'iso');
            } catch (\Exception $e) {
                Log::error('FedaPay currencyIso exception: ' . $e->getMessage(), ['currency_id' => $transaction->currency_id]);
                return null;
            }

            if (!$iso) {
                Log::warning("Safepay: FedaPay ne donne pas le code de la devise, $default utilisé.", ['currency_id' => $transaction->currency_id]);
            }

            return $iso ?: $default;
        }

        public function retrievePayout(string $payoutId): array {
            try {
                return ['success' => true, 'data' => FedapayPayout::retrieve($payoutId)];
            } catch (\Exception $e) {
                Log::error('FedaPay retrievePayout exception: ' . $e->getMessage(), ['payout_id' => $payoutId]);
                return [
                    'success' => false,
                    'error' => 'Une erreur est survenue lors de la vérification du versement.',
                ];
            }
        }

        public function payout(array $data){
            try{
                //create payout
                $createPayout = FedapayPayout::create($data);

                if($createPayout){
                    return [
                        'success' => true,
                        'message' => 'Payout created',
                        'data' => $createPayout
                    ];
                }

                return [
                    'success' => false,
                    'message' => 'Payout creation failure',
                ];
                
            }catch(\Exception $e){
                // Nettoyage des données PII pour les logs
                $safeData = [
                    'amount' => $data['amount'] ?? null,
                    'currency' => $data['currency'] ?? null,
                ];

                Log::error('FedaPay payout exception: ' . $e->getMessage(), ['safe_data' => $safeData]);
                return [
                    'success' => false,
                    'error' => 'Une erreur est survenue lors de la création du paiement.',
                ];
            }
        }
}
