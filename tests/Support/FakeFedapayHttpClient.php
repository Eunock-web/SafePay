<?php

namespace Safepay\Tests\Support;

/**
 * Remplace uniquement la couche HTTP : le SDK FedaPay, ses objets et nos services restent réels.
 */
class FakeFedapayHttpClient
{
    /** @var array<int, array{0: string, 1: string, 2: array}> */
    public array $calls = [];

    /** @var array<string, array> */
    public array $transactions = [];

    /** Statut renvoyé par l'envoi du payout, puis par sa consultation. */
    public string $payoutStatus = 'sent';

    public bool $sendTimesOut = false;

    private int $lastPayoutId = 0;

    public function request($method, $url, $params, $headers): array
    {
        $this->calls[] = [$method, $url, $params];
        $path = substr($url, strpos($url, '/v1/') + 3);

        if (preg_match('#^/transactions/([^/]+)$#', $path, $match)) {
            return isset($this->transactions[$match[1]])
                ? $this->json(['v1/transaction' => ['klass' => 'v1/transaction'] + $this->transactions[$match[1]]])
                : [json_encode(['message' => 'Not found']), 404, []];
        }

        if ($path === '/payouts') {
            return $this->json(['v1/payout' => $this->payout(++$this->lastPayoutId, 'pending')]);
        }

        if ($path === '/payouts/start') {
            if ($this->sendTimesOut) {
                throw new \RuntimeException('Operation timed out');
            }

            return $this->json(['v1/payouts' => [$this->payout($this->lastPayoutId, $this->payoutStatus)]]);
        }

        if (preg_match('#^/payouts/(\d+)$#', $path, $match)) {
            return $this->json(['v1/payout' => $this->payout((int) $match[1], $this->payoutStatus)]);
        }

        throw new \LogicException("Appel FedaPay inattendu : $method $path");
    }

    /** @return array<int, array> Paramètres des appels dont l'URL se termine par $suffix. */
    public function sent(string $suffix): array
    {
        return array_values(array_map(
            fn (array $call) => $call[2],
            array_filter($this->calls, fn (array $call) => str_ends_with($call[1], $suffix))
        ));
    }

    private function payout(int $id, string $status): array
    {
        return ['klass' => 'v1/payout', 'id' => $id, 'status' => $status];
    }

    private function json(array $body): array
    {
        return [json_encode($body), 200, []];
    }
}
