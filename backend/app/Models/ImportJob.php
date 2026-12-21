<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ImportJob extends Model
{
    protected $fillable = [
        'created_by', 'type', 'disk', 'file_path', 'status',
        'total_rows', 'processed_rows', 'failed_rows', 'errors',
    ];

    protected function casts(): array
    {
        return ['errors' => 'array'];
    }
}
