<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductOptionItem extends Model
{
    protected $fillable = [
        'product_option_id',
        'product_id',
        'override_price',
        'hubrise_option_ref',
        'is_active',
        'display_name',
        'size',
    ];

    protected $casts = [
        'override_price' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function productOption()
    {
        return $this->belongsTo(ProductOption::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}