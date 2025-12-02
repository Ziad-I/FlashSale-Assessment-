<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;


class Product extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'available',
        'price',
    ];

    protected $casts = [
        'available' => 'integer',
        'price' => 'decimal:2',
    ];
}
