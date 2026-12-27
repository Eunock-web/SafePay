<?php

namespace Safepay\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Safepay\Traits\HasPayments;

class User extends Model
{
    use HasPayments;

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];
}
