<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        $transactions = $this->table('transactions');

        // Not our table: it belongs to the host application.
        if (! Schema::hasColumn($transactions, 'prestataire_id')) {
            return;
        }

        // Tables created by v1.0.x: columns are missing, and enums reject the current statuses.
        if (! Schema::hasColumn($transactions, 'payout_id')) {
            $this->upgradeFromV10($transactions, $this->table('transaction_logs'));
        }

        Schema::table($transactions, function (Blueprint $table) {
            $table->timestamp('release_at')->nullable()->index();  // Next automatic release attempt
            $table->unsignedTinyInteger('release_attempts')->default(0);
        });
    }

    public function down(): void
    {
        $transactions = $this->table('transactions');

        if (! Schema::hasColumn($transactions, 'release_at')) {
            return;
        }

        Schema::table($transactions, function (Blueprint $table) {
            $table->dropIndex(['release_at']);
        });
        Schema::table($transactions, function (Blueprint $table) {
            $table->dropColumn(['release_at', 'release_attempts']);
        });
    }

    private function table(string $name): string
    {
        return config('safepay.table_prefix', '') . $name;
    }

    private function upgradeFromV10(string $transactions, string $logs): void
    {
        $laravel10 = version_compare(app()->version(), '11.0.0', '<');

        if ($laravel10 && DB::getDriverName() === 'sqlite') {
            throw new RuntimeException('Safepay: Laravel 10 cannot alter the SQLite tables created by Safepay v1.0. Upgrade to Laravel 11+ or recreate the database.');
        }

        if (DB::getDriverName() === 'pgsql') {
            // On PostgreSQL, an enum is a varchar with a check constraint.
            foreach (['status', 'payment_method'] as $column) {
                DB::statement('alter table ' . DB::getQueryGrammar()->wrapTable($transactions)
                    . ' drop constraint if exists "' . DB::getTablePrefix() . $transactions . '_' . $column . '_check"');
            }
        }

        if ($laravel10) {
            // Without this, Laravel 10 needs doctrine/dbal to change a column.
            Schema::useNativeSchemaOperationsIfPossible();
        }

        Schema::table($transactions, function (Blueprint $table) {
            $table->decimal('commission', 10, 2)->nullable();
            $table->string('payout_id')->nullable();
            $table->index('status');
        });
        Schema::table($transactions, function (Blueprint $table) {
            $table->string('payment_method')->nullable()->default('mobile_money')->change();
            $table->string('status')->change();
        });
        Schema::table($logs, function (Blueprint $table) {
            $table->uuid('client_id')->nullable()->change();
            $table->uuid('prestataire_id')->nullable()->change();
        });

        if ($laravel10) {
            Schema::useNativeSchemaOperationsIfPossible(false);
        }
    }
};
