<?php

namespace Safepay\Tests\Support;

use FedaPay\Requestor;
use Illuminate\Support\Facades\Schema;
use Safepay\Models\Transaction;
use Safepay\Tests\TestCase;

/**
 * Vrai SDK FedaPay, clés étrangères actives, et un paiement approuvé (1001) de `client` pour `seller`.
 */
abstract class FedapayTestCase extends TestCase
{
    protected FakeFedapayHttpClient $fedapay;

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
            'currency_id' => 1,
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

    protected function user(string $id): User
    {
        return User::findOrFail($id);
    }

    protected function storedStatus(): ?string
    {
        return Transaction::where('transaction_id', '1001')->value('status');
    }

    protected function lockPayment(): void
    {
        $this->assertTrue($this->user('client')->chargeEscrow('1001', 'seller', 50000)['success']);
    }
}
