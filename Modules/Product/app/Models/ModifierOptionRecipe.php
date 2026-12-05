<?php

declare(strict_types=1);

namespace Modules\Product\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;

class ModifierOptionRecipe extends BaseModel
{
    use BelongsToMerchant;

    protected $table = 'modifier_option_recipes';

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
        ];
    }

    public function modifierOption(): BelongsTo
    {
        return $this->belongsTo(ModifierOption::class, 'modifier_option_id');
    }

    public function ingredientUnit(): BelongsTo
    {
        return $this->belongsTo(ProductVariantUnit::class, 'ingredient_variant_unit_id');
    }
}
