<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PosCategory extends Model
{
    use HasFactory;

    protected $table = 'pos_categories';

    protected $fillable = [
        'store_id',
        'name',
        'description',
    ];

    protected $casts = [
        'store_id' => 'integer',
    ];

    public function products()
    {
        return $this->hasMany(Product::class, 'category_id');
    }
}
