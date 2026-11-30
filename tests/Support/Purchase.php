<?php

namespace EngageHub\Laravel\Tests\Support;

use Illuminate\Database\Eloquent\Model;

/** A payments table with its own column names, mapped from EngageHub's "Set up sync". */
class Purchase extends Model
{
    protected $table = 'purchases';

    protected $guarded = [];

    protected $hidden = ['gateway_payload'];
}
