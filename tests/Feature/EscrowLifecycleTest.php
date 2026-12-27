<?php

namespace Safepay\Tests\Feature;

use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Safepay\Jobs\ProcessWebhook;
use Safepay\Jobs\ReleaseEscrowJob;
use Safepay\Models\Transaction;
use Safepay\Services\EscrowService;
use Safepay\Services\FedapayService;
use Safepay\Tests\Support\FedapayTestCase;

class EscrowLifecycleTest extends FedapayTestCase
{
    private function escrow(): EscrowService
    {
        return $this->app->make(EscrowService::class);
    }

    private function releaseDue(): void
    {
        $this->artisan('safepay:release-due')->assertSuccessful();
    }

    // Litiges

    /** @test */
    public function a_dispute_blocks_every_release_until_it_is_closed(): void
    {
        $this->lockPayment();
        $this->assertTrue($this->user('client')->disputeEscrow('1001', 'Colis non reçu')['success']);
        $this->assertDatabaseHas('transaction_logs', ['transaction_id' => '1001', 'status' => 'disputed']);

        $this->travel(30)->days();
        $this->releaseDue();
        $this->assertFalse($this->user('client')->releaseEscrow('1001')['success']);
        $this->assertSame('disputed', $this->storedStatus());
        $this->assertCount(0, $this->fedapay->sent('/payouts'));

        $this->assertTrue($this->escrow()->closeDispute('1001')['success']);
        $this->releaseDue();
        $this->assertSame('released', $this->storedStatus());
    }

    /** @test */
    public function only_the_client_can_open_a_dispute_and_only_before_the_release(): void
    {
        $this->lockPayment();
        $this->assertFalse($this->user('seller')->disputeEscrow('1001')['success']);
        $this->assertFalse($this->user('attacker')->disputeEscrow('1001')['success']);

        $this->user('client')->releaseEscrow('1001');
        $this->assertFalse($this->user('client')->disputeEscrow('1001')['success']);
        $this->assertSame('released', $this->storedStatus());
    }

    /** @test */
    public function a_payment_marked_as_refunded_can_never_be_used_again(): void
    {
        (new ProcessWebhook('1001'))->handle();
        $this->escrow()->dispute('1001');
        $this->assertTrue($this->escrow()->markRefunded('1001')['success']);

        $this->assertFalse($this->user('client')->chargeEscrow('1001', 'seller', 50000)['success']);
        $this->assertFalse($this->user('client')->releaseEscrow('1001')['success']);
        $this->assertFalse($this->escrow()->closeDispute('1001')['success']);
        $this->travel(30)->days();
        $this->releaseDue();
        $this->assertSame('refunded', $this->storedStatus());
        $this->assertCount(0, $this->fedapay->sent('/payouts'));
    }

    // Libération automatique

    /** @test */
    public function funds_are_released_after_the_delay_without_any_queue(): void
    {
        config(['queue.default' => 'absente']);
        $this->lockPayment();

        $this->travel(47)->hours();
        $this->releaseDue();
        $this->assertSame('escrow_lock', $this->storedStatus());

        $this->travel(2)->hours();
        $this->releaseDue();
        $this->assertSame('released', $this->storedStatus());
    }

    /** @test */
    public function a_zero_delay_also_stops_the_releases_already_planned(): void
    {
        $this->lockPayment();
        config(['safepay.escrow_delay' => 0]);
        $this->travel(30)->days();
        $this->releaseDue();

        $this->assertSame('escrow_lock', $this->storedStatus());
    }

    /** @test */
    public function a_failed_automatic_release_is_retried_later(): void
    {
        $this->lockPayment();
        $this->fedapay->payoutsDown = true;
        $this->travel(49)->hours();
        $this->releaseDue();
        $this->releaseDue();
        $this->assertCount(1, $this->fedapay->sent('/payouts'));
        $this->assertSame('escrow_lock', $this->storedStatus());

        $this->fedapay->payoutsDown = false;
        $this->travel(61)->minutes();
        $this->releaseDue();
        $this->assertSame('released', $this->storedStatus());
    }

    /** @test */
    public function automatic_releases_stop_after_five_failures(): void
    {
        $this->lockPayment();
        $this->fedapay->payoutsDown = true;
        Log::spy();

        for ($day = 0; $day < 20; $day++) {
            $this->travel(4)->days();
            $this->releaseDue();
        }

        $this->assertCount(5, $this->fedapay->sent('/payouts'));
        Log::shouldHaveReceived('critical')->once();

        // Le client peut toujours libérer lui-même.
        $this->fedapay->payoutsDown = false;
        $this->assertTrue($this->user('client')->releaseEscrow('1001')['success']);
    }

    /** @test */
    public function a_job_queued_by_v1_is_handed_over_to_the_command(): void
    {
        $this->lockPayment();
        Transaction::query()->update(['release_at' => null]);

        (new ReleaseEscrowJob('1001'))->handle();
        $this->releaseDue();
        $this->assertSame('released', $this->storedStatus());
    }

    // Libération interrompue avant l'envoi

    /** @test */
    public function an_interrupted_release_is_unlocked_after_an_hour(): void
    {
        $this->lockPayment();
        Transaction::query()->update(['status' => 'releasing']);

        $this->artisan('safepay:sync-payouts');
        $this->assertSame('releasing', $this->storedStatus());

        $this->travel(61)->minutes();
        $this->artisan('safepay:sync-payouts');
        $this->assertSame('escrow_lock', $this->storedStatus());
    }

    /** @test */
    public function a_slow_release_does_not_pay_when_another_one_took_over(): void
    {
        $this->lockPayment();
        // Une autre libération enregistre son versement pendant que celle-ci crée le sien.
        $this->fedapay->onPayoutCreated = fn () => Transaction::query()->update(['payout_id' => '999']);

        $this->assertFalse($this->user('client')->releaseEscrow('1001')['success']);
        $this->assertCount(0, $this->fedapay->sent('/payouts/start'));
        $this->assertDatabaseHas('transactions', ['status' => 'releasing', 'payout_id' => '999']);
    }

    // Paiements non attribuables

    /** @test */
    public function an_approved_payment_without_owner_leaves_one_trace(): void
    {
        $this->fedapay->transactions['1001']['custom_metadata'] = null;
        (new ProcessWebhook('1001'))->handle();
        (new ProcessWebhook('1001'))->handle();

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_logs', 1);
        $this->assertDatabaseHas('transaction_logs', ['transaction_id' => '1001', 'status' => 'unassigned']);
    }

    /** @test */
    public function a_client_cannot_pay_themselves(): void
    {
        $this->fedapay->transactions['1001']['custom_metadata'] = ['client_id' => 'client', 'prestataire_id' => 'client'];

        $this->assertFalse($this->user('client')->chargeEscrow('1001', 'client', 50000)['success']);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseHas('transaction_logs', ['transaction_id' => '1001', 'status' => 'unassigned']);
    }

    // Devise

    /** @test */
    public function the_currency_comes_from_fedapay(): void
    {
        $this->fedapay->transactions['1001']['currency_id'] = 2;

        $this->assertFalse($this->user('client')->chargeEscrow('1001', 'seller', 50000)['success']);
        $this->assertTrue($this->user('client')->chargeEscrow('1001', 'seller', 50000, 'GNF')['success']);
        $this->assertDatabaseHas('transactions', ['transaction_id' => '1001', 'currency' => 'GNF']);

        $this->user('client')->releaseEscrow('1001');
        $this->assertSame('GNF', $this->fedapay->sent('/payouts')[0]['currency']['iso']);
    }

    /** @test */
    public function an_unreachable_currency_is_retried_instead_of_guessed(): void
    {
        $this->fedapay->currencies = [];

        try {
            (new ProcessWebhook('1001'))->handle();
            $this->fail('Le job aurait dû échouer pour être relancé.');
        } catch (RuntimeException) {
        }

        $this->assertDatabaseCount('transactions', 0);
    }

    /** @test */
    public function a_currency_wrongly_saved_by_v1_is_fixed_before_the_payout(): void
    {
        $this->lockPayment();
        $this->fedapay->transactions['1001']['currency_id'] = 2;

        $this->assertTrue($this->user('client')->releaseEscrow('1001')['success']);
        $this->assertSame('GNF', $this->fedapay->sent('/payouts')[0]['currency']['iso']);
        $this->assertDatabaseHas('transactions', ['transaction_id' => '1001', 'currency' => 'GNF']);
    }

    // Configuration et modèles

    /** @test */
    public function the_commission_is_set_when_the_funds_are_locked(): void
    {
        config(['safepay.commission' => 2.5]);
        $this->lockPayment();
        config(['safepay.commission' => 20]);
        $this->user('client')->releaseEscrow('1001');

        $this->assertSame(48750, $this->fedapay->sent('/payouts')[0]['amount']);
    }

    /** @test */
    public function a_transaction_cannot_be_mass_assigned(): void
    {
        $this->expectException(MassAssignmentException::class);

        Transaction::create(['client_id' => 'attacker', 'status' => 'escrow_lock', 'amount' => 1000000]);
    }

    /** @test */
    public function the_sandbox_is_reported_in_production(): void
    {
        Log::spy();
        new FedapayService();
        Log::shouldNotHaveReceived('warning');

        $this->app->detectEnvironment(fn () => 'production');
        new FedapayService();
        Log::shouldHaveReceived('warning')->once();
    }

    /** @test */
    public function a_failed_release_can_be_followed_in_the_database(): void
    {
        $this->lockPayment();
        $this->travel(49)->hours();
        $this->fedapay->payoutStatus = 'processing';
        $this->releaseDue();
        $this->fedapay->payoutStatus = 'failed';
        $this->artisan('safepay:sync-payouts');

        $this->assertSame('escrow_lock', $this->storedStatus());
        $this->assertSame(1, (int) DB::table('transactions')->value('release_attempts'));
        $this->assertNotNull(DB::table('transactions')->value('release_at'));
    }
}
