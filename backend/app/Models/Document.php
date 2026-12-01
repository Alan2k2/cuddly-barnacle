<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Document extends Model
{
    protected $fillable = ['type', 'number', 'title', 'custom_data', 'docstatus', 'amends_id'];

    protected function casts(): array
    {
        return ['custom_data' => 'array', 'posting_data' => 'array', 'docstatus' => 'integer'];
    }
}
