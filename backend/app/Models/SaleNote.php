<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaleNote extends Model
{
    protected $fillable = ['sale_id', 'created_by', 'is_customer_note', 'note'];

    protected function casts(): array
    {
        return ['is_customer_note' => 'boolean'];
    }
}
