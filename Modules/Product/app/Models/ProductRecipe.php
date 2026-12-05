<?php

declare(strict_types=1);

namespace Modules\Product\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;

class ProductRecipe extends BaseModel
{
    use BelongsToMerchant, SoftDeletes;

    protected $table = 'product_recipes';

    protected function casts(): array
    {
        return [
            'yield_qty' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProductRecipeItem::class, 'product_recipe_id')->orderBy('sort_order')->orderBy('id');
    }
}
