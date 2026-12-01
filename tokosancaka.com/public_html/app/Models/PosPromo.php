<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PosPromo extends Model
{
    use HasFactory;

    protected $table = 'pos_promos';

    protected $fillable = [
        'store_id',
        'name',
        'code',
        'type',
        'value',
        'min_purchase',
        'is_active',
        'description',
    ];

    protected $casts = [
        'store_id'     => 'integer',
        'value'        => 'float',
        'min_purchase' => 'float',
        'is_active'    => 'boolean',
    ];
    public function store()
    {
        return $this->belongsTo(Store::class, 'store_id');
    }
}
