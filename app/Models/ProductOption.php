<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductOption extends Model
{
    protected $fillable = [
        'product_id',
        'variant_id',
        'category_id',
        'name',
        'type',
        'max_select',
        'is_required',
        'sort_order',
        'hubrise_ref',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_required' => 'boolean',
    ];

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function items()
    {
        return $this->hasMany(ProductOptionItem::class);
    }

    public function activeItems()
    {
        return $this->hasMany(ProductOptionItem::class)
            ->where('is_active', 1);
    }
}