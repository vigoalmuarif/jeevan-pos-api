<?php

namespace Modules\Product\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Partner\Models\Supplier;

class Product extends BaseModel
{
    use BelongsToMerchant, SoftDeletes;

    protected function casts(): array
    {
        return [
            'track_stock' => 'boolean',
            'can_be_sold' => 'boolean',
            'can_be_purchased' => 'boolean',
            'is_taxable' => 'boolean',
            'tax_rate' => 'decimal:2',
            'min_stock' => 'decimal:4',
            'weight' => 'decimal:3',
            'is_active' => 'boolean',
        ];
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function unitConversions(): HasMany
    {
        return $this->hasMany(ProductUnitConversion::class)->orderByDesc('is_base')->orderBy('id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order')->orderBy('id');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'product_categories')
            ->withPivot(['is_primary'])
            ->withTimestamps();
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function suppliers(): BelongsToMany
    {
        return $this->belongsToMany(Supplier::class, 'product_supplier')
            ->withPivot('merchant_id')
            ->withTimestamps();
    }

    public function modifierGroups(): BelongsToMany
    {
        return $this->belongsToMany(ModifierGroup::class, 'product_modifier_groups')
            ->withPivot(['merchant_id', 'sort_order'])
            ->orderByPivot('sort_order')
            ->orderBy('modifier_groups.sort_order')
            ->withTimestamps();
    }
}
