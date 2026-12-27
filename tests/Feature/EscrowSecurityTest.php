<?php

namespace Safepay\Tests\Feature;

use FedaPay\Requestor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Safepay\Jobs\ProcessWebhook;
use Safepay\Models\Transaction;
use Safepay\Tests\Support\FakeFedapayHttpClient;
use Safepay\Tests\Support\User;
use Safepay\Tests\TestCase;

class EscrowSecurityTest extends TestCase
{
    private FakeFedapayHttpClient $fedapay;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.connections.sqlite.foreign_key_constraints', true);
        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function ($table) {
            $table->uuid('id')->primary();
            foreach (['firstname', 'lastname', 'email', 'phone'] as $column) {
                $table->string($column)->nullable();
            }
        });

        foreach (['client', 'seller', 'attacker', 'accomplice'] as $id) {
            User::create(['id' => $id, 'firstname' => $id, 'lastname' => 'Test', 'email' => "$id@example.test", 'phone' => '60000000']);
        }

        $this->fedapay = new FakeFedapayHttpClient();
        $this->fedapay->transactions['1001'] = [
            'id' => 1001,
            'status' => 'approved',
            'amount' => 50000,
            'mode' => 'mtn_open',
            'custom_metadata' => ['client_id' => 'client', 'prestataire_id' => 'seller'],
        ];
        Requestor::setHttpClient($this->fedapay);
    }

    protected function tearDown(): void
    {
        Requestor::setHttpClient(null);
        parent::tearDown();
    }

    private function user(string $id): User
    {
        return User::findOrFail($id);
    }

    private function storedStatus(): ?string
    {
        return Transaction::where('transaction_id', '1001')->value('status');
    }

    private function lockPayment(): void
    {
        $this->assertTrue($this->user('client')->chargeEscrow('1001', 'seller', 50000)['success']);
    }

    // Faille 1 : détournement du paiement d'un tiers

    /** @test */
    public function a_user_cannot_claim_the_payment_of_another_client(): void
    {
        $this->assertFalse($this->user('attacker')->chargeEscrow('1001', 'accomplice', 50000)['success']);
        $this->assertFalse($this->user('attacker')->chargeEscrow('1001', 'seller', 50000)['success']);
        $this->assertFalse($this->user('attacker')->releaseEscrow('1001')['success']);
        $this->assertDatabaseCount('transactions', 0);

        // Le webhook légitime est toujours pris en compte ensuite.
        (new ProcessWebhook('1001'))->handle();
        $this->assertDatabaseHas('transactions', ['transaction_id' => '1001', 'client_id' => 'client', 'prestataire_id' => 'seller']);
    }

    /** @test */
    public function a_client_cannot_redirect_a_payment_to_another_prestataire(): void
    {
        $this->assertFalse($this->user('client')->chargeEscrow('1001', 'accomplice', 50000)['success']);
        $this->assertDatabaseCount('transactions', 0);
    }

    /** @test */
    public function a_payment_without_metadata_cannot_be_claimed(): void
    {
        $this->fedapay->transactions['1001']['custom_metadata'] = null;

        $this->assertFalse($this->user('attacker')->chargeEscrow('1001', 'accomplice', 50000)['success']);
        $this->assertDatabaseCount('transactions', 0);
    }

    // Faille 2 : réutilisation d'un paiement

    /** @test */
    public function a_payment_can_validate_only_one_order(): void
    {
        $first = $this->user('client')->chargeEscrow('1001', 'seller', 50000);
        $second = $this->user('client')->chargeEscrow('1001', 'seller', 50000);

        $this->assertTrue($first['success']);
        $this->assertEquals(50000, $first['transaction']->amount);
        $this->assertFalse($second['success']);
        $this->assertTrue($second['already_charged']);
    }

    /** @test */
    public function a_payment_already_recorded_by_the_webhook_can_still_be_charged_once(): void
    {
        (new ProcessWebhook('1001'))->handle();

        $this->assertTrue($this->user('client')->chargeEscrow('1001', 'seller', 50000)['success']);
        $this->assertFalse($this->user('client')->chargeEscrow('1001', 'seller', 50000)['success']);
    }

    /** @test */
    public function an_unexpected_amount_is_refused_without_consuming_the_payment(): void
    {
        $this->assertFalse($this->user('client')->chargeEscrow('1001', 'seller', 75000)['success']);
        $this->assertTrue($this->user('client')->chargeEscrow('1001', 'seller', 50000)['success']);
    }

    /** @test */
    public function a_payment_refunded_after_the_webhook_cannot_be_charged(): void
    {
        (new ProcessWebhook('1001'))->handle();
        $this->fedapay->transactions['1001']['status'] = 'refunded';

        $this->assertFalse($this->user('client')->chargeEscrow('1001', 'seller', 50000)['success']);
        $this->assertSame('escrow_lock', $this->storedStatus());
    }

    // Faille 3 : double versement

    /** @test */
    public function release_is_refused_inside_a_database_transaction(): void
    {
        $this->lockPayment();
        $this->app->detectEnvironment(fn () => 'production');

        try {
            DB::transaction(function () {
                $this->assertFalse($this->user('client')->releaseEscrow('1001')['success']);
                throw new RuntimeException('Erreur métier');
            });
        } catch (RuntimeException) {
        }

        $this->assertCount(0, $this->fedapay->sent('/payouts'));
        $this->assertTrue($this->user('client')->releaseEscrow('1001')['success']);
        $this->assertFalse($this->user('client')->releaseEscrow('1001')['success']);
        $this->assertCount(1, $this->fedapay->sent('/payouts/start'));
    }

    // Faille 4 : versement échoué marqué comme libéré

    /** @test */
    public function a_sent_payout_releases_the_transaction(): void
    {
        $this->lockPayment();
        $result = $this->user('client')->releaseEscrow('1001');

        $this->assertTrue($result['success']);
        $this->assertSame('released', $result['status']);
        $this->assertSame('released', $this->storedStatus());
        $this->assertSame('seller@example.test', $this->fedapay->sent('/payouts')[0]['customer']['email']);
        $this->assertStringStartsWith('SAFEPAY-1001-', $this->fedapay->sent('/payouts')[0]['merchant_reference']);
    }

    /** @test */
    public function a_failed_payout_keeps_the_funds_in_escrow_and_can_be_retried(): void
    {
        $this->lockPayment();
        $this->fedapay->payoutStatus = 'failed';
        $result = $this->user('client')->releaseEscrow('1001');

        $this->assertFalse($result['success']);
        $this->assertArrayHasKey('message', $result);
        $this->assertSame('escrow_lock', $this->storedStatus());

        $this->fedapay->payoutStatus = 'sent';
        $this->assertTrue($this->user('client')->releaseEscrow('1001')['success']);
        $this->assertSame('released', $this->storedStatus());
    }

    /**
     * @test
     * @dataProvider payoutOutcomes
     */
    public function a_processing_payout_is_settled_by_the_sync_command(string $payoutStatus, string $expected): void
    {
        $this->lockPayment();
        $this->fedapay->payoutStatus = 'processing';
        $this->assertSame('releasing', $this->user('client')->releaseEscrow('1001')['status']);
        $this->assertSame('releasing', $this->storedStatus());

        $this->fedapay->payoutStatus = $payoutStatus;
        $this->artisan('safepay:sync-payouts')->assertSuccessful();

        $this->assertSame($expected, $this->storedStatus());
        $this->assertCount(1, $this->fedapay->sent('/payouts/start'));
    }

    public static function payoutOutcomes(): array
    {
        return [
            'envoyé' => ['sent', 'released'],
            'échoué' => ['failed', 'escrow_lock'],
            'toujours en cours' => ['processing', 'releasing'],
        ];
    }

    /** @test */
    public function a_timeout_while_sending_is_never_paid_twice(): void
    {
        $this->lockPayment();
        $this->fedapay->sendTimesOut = true;

        $this->assertFalse($this->user('client')->releaseEscrow('1001')['success']);
        $this->assertSame('releasing', $this->storedStatus());
        $this->assertFalse($this->user('client')->releaseEscrow('1001')['success']);
        $this->assertCount(1, $this->fedapay->sent('/payouts'));

        $this->artisan('safepay:sync-payouts')->assertSuccessful();
        $this->assertSame('released', $this->storedStatus());
    }

    /** @test */
    public function the_sync_command_is_scheduled(): void
    {
        $commands = array_map(fn ($event) => $event->command, $this->app->make(Schedule::class)->events());

        $this->assertNotEmpty(preg_grep('/safepay:sync-payouts/', $commands));
    }

    // Faille 5 : versement d'un paiement remboursé

    /** @test */
    public function a_refunded_payment_is_not_released(): void
    {
        $this->lockPayment();
        $this->fedapay->transactions['1001']['status'] = 'refunded';

        $this->assertFalse($this->user('client')->releaseEscrow('1001')['success']);
        $this->assertSame('escrow_lock', $this->storedStatus());
        $this->assertCount(0, $this->fedapay->sent('/payouts'));
    }

    /** @test */
    public function a_payment_transferred_to_the_merchant_account_is_still_released(): void
    {
        $this->lockPayment();
        $this->fedapay->transactions['1001']['status'] = 'transferred';

        $this->assertTrue($this->user('client')->releaseEscrow('1001')['success']);
        $this->assertSame('released', $this->storedStatus());
    }

    // Faille 7 : suppression d'un utilisateur

    /** @test */
    public function deleting_a_user_never_erases_payments(): void
    {
        $this->lockPayment();

        foreach (['client', 'seller'] as $id) {
            try {
                $this->user($id)->delete();
                $this->fail("La suppression de $id aurait dû être refusée.");
            } catch (QueryException) {
            }
        }

        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('transaction_logs', 1);
    }
}
