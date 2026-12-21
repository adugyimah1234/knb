<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaleAddress extends Model
{
    protected $fillable = [
        'sale_id', 'address_type', 'first_name', 'last_name', 'company',
        'address_line_1', 'address_line_2', 'city', 'state', 'postcode',
        'country', 'email', 'phone',
    ];
}
