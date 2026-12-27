<?php

namespace Safepay\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Model;
class Transaction extends Model
{
    use HasUuids;

    // No $fillable: every column decides who gets paid, how much or when. Only EscrowService writes them.

    protected $casts = [
        'amount' => 'decimal:2',
        'commission' => 'decimal:2',
        'charged_at' => 'datetime',
        'release_at' => 'datetime',
        'release_attempts' => 'integer',
    ];

    public function getTable(): string
    {
        return config('safepay.table_prefix', '') . 'transactions';
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'), 'client_id');
    }

    public function prestataire(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'), 'prestataire_id');
    }

    public function transactionLogs(): HasMany
    {
        return $this->hasMany(TransactionLog::class, 'transaction_id', 'transaction_id');
    }
}
