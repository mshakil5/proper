<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{

    protected $guarded = [];

    protected $casts = [
        'hubrise_variants' => 'array',
    ];

    protected static function boot()
    {
      parent::boot();

      static::deleting(function ($model) {
        if (auth()->check()) {
          $model->deleted_by = auth()->id();
          $model->save();
        }
      });
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function tag()
    {
        return $this->belongsTo(Tag::class);
    }

    public function options()
    {
        return $this->hasMany(ProductOption::class);
    }

    public function activeOptions()
    {
        return $this->hasMany(ProductOption::class)
            ->where('is_active', 1)
            ->orderBy('sort_order');
    }

    public function variants()
    {
        return $this->hasMany(ProductVariant::class)->orderBy('sort_order');
    }

    public function activeVariants()
    {
        return $this->hasMany(ProductVariant::class)
            ->where('is_active', 1)
            ->orderBy('sort_order');
    }

    public function defaultVariant()
    {
        return $this->hasOne(ProductVariant::class)
            ->where('is_default', 1)
            ->where('is_active', 1);
    }

    public function mealDealVariant()
    {
        return $this->hasOne(ProductVariant::class)
            ->where('attribute_type', 'meal_deal')
            ->where('is_active', 1);
    }
}
