<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class MenuProduct extends Model
{
    use SoftDeletes;

    protected $fillable = ['restaurant_id', 'category_id', 'name', 'description', 'price_minor', 'active'];

    protected function casts(): array
    {
        return ['price_minor' => 'integer', 'active' => 'boolean'];
    }
}
