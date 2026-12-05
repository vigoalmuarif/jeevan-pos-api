<?php

declare(strict_types=1);

namespace Modules\Product\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;

class ProductRecipeItem extends BaseModel
{
    use BelongsToMerchant;

    protected $table = 'product_recipe_items';

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'waste_percent' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(ProductRecipe::class, 'product_recipe_id');
    }

    public function ingredientUnit(): BelongsTo
    {
        return $this->belongsTo(ProductVariantUnit::class, 'ingredient_variant_unit_id');
    }
}
