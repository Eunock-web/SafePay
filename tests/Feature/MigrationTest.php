<?php

namespace Safepay\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Safepay\Tests\TestCase;

class MigrationTest extends TestCase
{
    private string $databasePath;

    /**
     * L'application hôte possède sa propre table `transactions`, créée par une migration du même nom que la nôtre.
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $this->databasePath = sys_get_temp_dir() . '/safepay_' . uniqid();
        mkdir($this->databasePath . '/migrations', 0777, true);
        file_put_contents($this->hostMigration(), <<<'PHP'
            <?php
            return new class extends Illuminate\Database\Migrations\Migration {
                public function up(): void
                {
                    Illuminate\Support\Facades\Schema::create('transactions', function ($table) {
                        $table->id();
                        $table->string('libelle');
                    });
                }
            };
            PHP);

        $app->useDatabasePath($this->databasePath);
        $app['config']->set('safepay.table_prefix', 'safepay_');
    }

    protected function tearDown(): void
    {
        unlink($this->hostMigration());
        rmdir($this->databasePath . '/migrations');
        rmdir($this->databasePath);
        parent::tearDown();
    }

    private function hostMigration(): string
    {
        return $this->databasePath . '/migrations/2025_01_01_000000_create_transactions_table.php';
    }

    /** @test */
    public function the_table_prefix_avoids_a_conflict_with_the_host_application(): void
    {
        $this->assertSame(['id', 'libelle'], Schema::getColumnListing('transactions'));
        $this->assertTrue(Schema::hasColumns('safepay_transactions', ['prestataire_id', 'charged_at', 'release_at']));
        $this->assertTrue(Schema::hasTable('safepay_transaction_logs'));
        $this->assertSame('safepay_transactions', (new \Safepay\Models\Transaction())->getTable());
    }

    /** @test */
    public function tables_created_by_v1_0_are_upgraded(): void
    {
        if (version_compare($this->app->version(), '11.0.0', '<')) {
            $this->markTestSkipped('Laravel 10 ne sait pas modifier ces tables sur SQLite.');
        }

        config(['safepay.table_prefix' => 'v1_']);
        Schema::create('users', fn (Blueprint $table) => $table->uuid('id')->primary());
        Schema::create('v1_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('transaction_id')->unique()->nullable();
            $table->foreignUuid('client_id')->constrained('users')->onDelete('cascade');
            $table->foreignUuid('prestataire_id')->constrained('users')->onDelete('cascade');
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('XOF');
            $table->string('description')->nullable();
            $table->enum('payment_method', ['mobile_money', 'card', 'virement'])->nullable()->default('mobile_money');
            $table->enum('status', ['escrow_lock', 'failed', 'approved', 'released']);
            $table->timestamps();
        });
        Schema::create('v1_transaction_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('transaction_id')->index();
            $table->foreignUuid('client_id')->constrained('users')->onDelete('cascade');
            $table->foreignUuid('prestataire_id')->constrained('users')->onDelete('cascade');
            $table->string('description')->nullable();
            $table->string('status')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
        DB::table('v1_transactions')->insert(['id' => 'a', 'transaction_id' => '1', 'client_id' => 'c', 'prestataire_id' => 'p', 'amount' => 10, 'status' => 'escrow_lock']);

        foreach (['000000_secure_safepay_transactions', '000001_upgrade_safepay_tables'] as $name) {
            (require __DIR__ . "/../../database/migrations/2026_12_27_$name.php")->up();
        }

        DB::table('v1_transactions')->update(['status' => 'releasing', 'payment_method' => 'mtn_open', 'commission' => 1, 'payout_id' => '7']);
        DB::table('v1_transaction_logs')->insert(['id' => 'l', 'transaction_id' => '2', 'status' => 'unassigned']);
        $this->assertDatabaseHas('v1_transactions', ['transaction_id' => '1', 'status' => 'releasing', 'release_attempts' => 0]);
    }
}
