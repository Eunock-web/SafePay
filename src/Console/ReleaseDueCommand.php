<?php

namespace Safepay\Console;

use Illuminate\Console\Command;
use Safepay\Services\EscrowService;

class ReleaseDueCommand extends Command
{
    protected $signature = 'safepay:release-due';

    protected $description = 'Release the escrows whose delay is over';

    public function handle(EscrowService $escrowService): int
    {
        foreach ($escrowService->releaseDue() as $transactionId => $result) {
            $this->line("$transactionId: {$result['message']}");
        }

        return self::SUCCESS;
    }
}
