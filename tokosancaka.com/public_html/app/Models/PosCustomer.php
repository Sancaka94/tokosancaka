<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PosCustomer extends Model
{
    use HasFactory;

    protected $table = 'pos_customers';

    protected $fillable = [
        'store_id',
        'name',
        'phone',
        'email',
        'address',
        'notes',
        'total_transactions',
        'total_spent',
        'points',
    ];

    protected $casts = [
        'store_id'           => 'integer',
        'total_transactions' => 'integer',
        'total_spent'        => 'float',
        'points'             => 'integer',
    ];
    public function store()
    {
        return $this->belongsTo(Store::class, 'store_id');
    }
}
