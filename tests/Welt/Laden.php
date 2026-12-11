<?php

namespace Peppermint\SystemBridge\Tests\Welt;

use Illuminate\Database\Eloquent\Model;

/** Ein Shop: beim Shop-Produkt der eigene, beim Manager der `ExternalShop`. */
class Laden extends Model
{
    protected $table = 'laeden';

    protected $guarded = [];

    public $timestamps = false;
}
