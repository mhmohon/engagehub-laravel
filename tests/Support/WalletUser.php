<?php

namespace EngageHub\Laravel\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A user whose credit allowance lives on another table. */
class WalletUser extends Model
{
    protected $table = 'users';

    protected $guarded = [];

    protected $casts = ['trial_until' => 'datetime'];

    public function wallet(): HasOne
    {
        return $this->hasOne(Wallet::class, 'user_id');
    }
}
