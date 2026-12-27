<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create(config('safepay.table_prefix', '') . 'transaction_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('transaction_id')->index();  // Plain reference to FedaPay transaction_id. Cannot be constrained UUID because logs are created BEFORE transactions sometimes.
            $table->foreignUuid('client_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('prestataire_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('description')->nullable();
            $table->string('status')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists(config('safepay.table_prefix', '') . 'transaction_logs');
    }
};
