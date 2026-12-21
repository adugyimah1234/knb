<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaleStatusEvent extends Model
{
    protected $fillable = [
        'sale_id', 'changed_by', 'from_status', 'to_status', 'note',
    ];
}
