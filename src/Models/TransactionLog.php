<?php

namespace Safepay\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Model;

class TransactionLog extends Model
{
    use HasUuids;

    protected $casts = [
        'metadata' => 'array',
    ];

    public function getTable(): string
    {
        return config('safepay.table_prefix', '') . 'transaction_logs';
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'transaction_id', 'transaction_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'), 'client_id');
    }

    public function prestataire(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'), 'prestataire_id');
    }
}
