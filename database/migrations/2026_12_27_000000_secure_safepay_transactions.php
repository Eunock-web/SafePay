<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        // The host application may own an unrelated `transactions` table.
        if (! Schema::hasColumn($this->table('transactions'), 'prestataire_id')) {
            return;
        }

        Schema::table($this->table('transactions'), function (Blueprint $table) {
            $table->timestamp('charged_at')->nullable();  // When the payment was used to validate an order
        });

        // Payments recorded before this column existed may already have validated an order: do not let them be used again.
        DB::table($this->table('transactions'))->update(['charged_at' => DB::raw('created_at')]);

        $this->setUserForeignKeys('restrict');
    }

    public function down(): void
    {
        if (! Schema::hasColumn($this->table('transactions'), 'charged_at')) {
            return;
        }

        $this->setUserForeignKeys('cascade');

        Schema::table($this->table('transactions'), function (Blueprint $table) {
            $table->dropColumn('charged_at');
        });
    }

    private function table(string $name): string
    {
        return config('safepay.table_prefix', '') . $name;
    }

    /**
     * Deleting a user must not erase the payments and their logs.
     */
    private function setUserForeignKeys(string $onDelete): void
    {
        // Laravel 10 cannot alter foreign keys on SQLite. New installs already get the right ones at creation.
        if (DB::getDriverName() === 'sqlite' && version_compare(app()->version(), '11.0.0', '<')) {
            return;
        }

        foreach (['transactions', 'transaction_logs'] as $name) {
            Schema::table($this->table($name), function (Blueprint $table) use ($onDelete) {
                foreach (['client_id', 'prestataire_id'] as $column) {
                    $table->dropForeign([$column]);
                    $table->foreign($column)->references('id')->on('users')->onDelete($onDelete);
                }
            });
        }
    }
};
