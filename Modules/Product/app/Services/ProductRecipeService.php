<?php

declare(strict_types=1);

namespace Modules\Product\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Product\Models\ModifierOption;
use Modules\Product\Models\ModifierOptionRecipe;
use Modules\Product\Models\ProductRecipe;
use Modules\Product\Models\ProductRecipeItem;
use Modules\Product\Models\ProductVariant;
use Modules\Product\Models\ProductVariantUnit;

class ProductRecipeService
{
    /**
     * Daftar varian produk jual beserta ringkasan resep & estimasi Food Cost / Margin (ZERO N+1).
     *
     * @param  array<string, mixed>  $filters
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, int>}
     */
    public function listVariantsWithRecipeSummary(array $filters = []): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        $hasRecipe = isset($filters['has_recipe']) ? (string) $filters['has_recipe'] : 'all';
        $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 100);
        $page = max((int) ($filters['page'] ?? 1), 1);

        $query = ProductVariant::query()
            ->select('product_variants.*')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('product_variants.merchant_id', $merchantId)
            ->where('products.merchant_id', $merchantId)
            ->whereNull('products.deleted_at')
            ->where('products.is_active', true)
            ->where('products.can_be_sold', true)
            ->where('products.type', '<>', 'raw_material')
            ->where('product_variants.is_active', true);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('products.name', 'like', "%{$search}%")
                    ->orWhere('product_variants.name', 'like', "%{$search}%")
                    ->orWhere('product_variants.sku', 'like', "%{$search}%");
            });
        }

        if ($hasRecipe === 'yes') {
            $query->whereExists(function ($sub) use ($merchantId) {
                $sub->selectRaw('1')
                    ->from('product_recipes')
                    ->whereColumn('product_recipes.product_variant_id', 'product_variants.id')
                    ->where('product_recipes.merchant_id', $merchantId)
                    ->whereNull('product_recipes.deleted_at');
            });
        } elseif ($hasRecipe === 'no') {
            $query->whereNotExists(function ($sub) use ($merchantId) {
                $sub->selectRaw('1')
                    ->from('product_recipes')
                    ->whereColumn('product_recipes.product_variant_id', 'product_variants.id')
                    ->where('product_recipes.merchant_id', $merchantId)
                    ->whereNull('product_recipes.deleted_at');
            });
        }

        $paginator = $query
            ->with([
                'product:id,name,type,track_stock,can_be_sold',
                'units' => fn ($q) => $q->where('is_active', true)->with('unit:id,name,code')->orderByDesc('is_base')->orderBy('id'),
            ])
            ->orderBy('products.name')
            ->orderBy('product_variants.id')
            ->paginate($perPage, ['*'], 'page', $page);

        $variants = collect($paginator->items());
        $variantIds = $variants->pluck('id')->map(fn ($id) => (int) $id)->all();

        $recipesByVariant = empty($variantIds)
            ? collect()
            : ProductRecipe::query()
                ->where('merchant_id', $merchantId)
                ->whereIn('product_variant_id', $variantIds)
                ->with([
                    'items.ingredientUnit.unit:id,name,code',
                    'items.ingredientUnit.variant:id,product_id,name,sku',
                    'items.ingredientUnit.variant.product:id,name,type',
                ])
                ->get()
                ->keyBy('product_variant_id');

        $ingredientVariantIds = $recipesByVariant
            ->flatMap(fn (ProductRecipe $r) => $r->items->map(fn (ProductRecipeItem $it) => (int) ($it->ingredientUnit?->product_variant_id ?? 0)))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $avgCostByVariant = $this->batchResolveIngredientAvgCosts($merchantId, $ingredientVariantIds);

        $rows = $variants->map(function (ProductVariant $variant) use ($recipesByVariant, $avgCostByVariant) {
            /** @var ProductRecipe|null $recipe */
            $recipe = $recipesByVariant->get($variant->id);

            return $this->formatVariantRecipeSummary($variant, $recipe, $avgCostByVariant);
        })->values()->all();

        return [
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];
    }

    /**
     * Daftar satuan bahan baku yang tersedia untuk dipilih pada editor resep (ZERO N+1).
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function listIngredientOptions(array $filters = []): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        $includeAllProducts = filter_var($filters['include_all'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $query = ProductVariantUnit::query()
            ->select('product_variant_units.*')
            ->join('product_variants', 'product_variants.id', '=', 'product_variant_units.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('product_variant_units.merchant_id', $merchantId)
            ->where('product_variant_units.is_active', true)
            ->whereNull('product_variant_units.deleted_at')
            ->where('product_variants.is_active', true)
            ->whereNull('product_variants.deleted_at')
            ->where('products.is_active', true)
            ->whereNull('products.deleted_at')
            ->where('products.type', '<>', 'service');

        if (! $includeAllProducts) {
            $query->whereIn('products.type', ['raw_material', 'semi_finished']);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('products.name', 'like', "%{$search}%")
                    ->orWhere('product_variants.name', 'like', "%{$search}%")
                    ->orWhere('product_variants.sku', 'like', "%{$search}%");
            });
        }

        $units = $query
            ->with([
                'unit:id,name,code',
                'variant:id,product_id,name,sku',
                'variant.product:id,name,type',
            ])
            ->orderBy('products.name')
            ->orderByDesc('product_variant_units.is_base')
            ->limit(150)
            ->get();

        $variantIds = $units->pluck('product_variant_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $avgCostByVariant = $this->batchResolveIngredientAvgCosts($merchantId, $variantIds);

        return $units->map(function (ProductVariantUnit $vu) use ($avgCostByVariant) {
            $productName = (string) ($vu->variant?->product?->name ?? 'Bahan');
            $variantName = $vu->variant?->name ? (string) $vu->variant->name : null;
            $unitName = (string) ($vu->unit?->name ?? 'unit');
            $conversion = max(0.0001, (float) $vu->conversion_value);
            $baseAvgCost = $avgCostByVariant[(int) $vu->product_variant_id] ?? 0.0;
            $unitCost = $baseAvgCost > 0
                ? round($baseAvgCost * $conversion, 4)
                : round((float) $vu->cost, 4);

            return [
                'product_variant_unit_id' => (int) $vu->id,
                'product_variant_id' => (int) $vu->product_variant_id,
                'product_id' => (int) ($vu->variant?->product_id ?? 0),
                'product_name' => $productName,
                'variant_name' => $variantName,
                'product_type' => (string) ($vu->variant?->product?->type ?? 'raw_material'),
                'sku' => $vu->variant?->sku,
                'unit_name' => $unitName,
                'unit_code' => $vu->unit?->code,
                'conversion_value' => $conversion,
                'is_base' => (bool) $vu->is_base,
                'estimated_unit_cost' => $unitCost,
            ];
        })->values()->all();
    }

    /**
     * Detail resep untuk satu varian produk.
     *
     * @return array<string, mixed>
     */
    public function showForVariant(int $variantId): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $variant = ProductVariant::query()
            ->where('merchant_id', $merchantId)
            ->with([
                'product:id,name,type,track_stock,can_be_sold',
                'units' => fn ($q) => $q->where('is_active', true)->with('unit:id,name,code')->orderByDesc('is_base')->orderBy('id'),
            ])
            ->findOrFail($variantId);

        $recipe = ProductRecipe::query()
            ->where('merchant_id', $merchantId)
            ->where('product_variant_id', $variant->id)
            ->with([
                'items.ingredientUnit.unit:id,name,code',
                'items.ingredientUnit.variant:id,product_id,name,sku',
                'items.ingredientUnit.variant.product:id,name,type',
            ])
            ->first();

        $ingredientVariantIds = $recipe
            ? $recipe->items->map(fn (ProductRecipeItem $it) => (int) ($it->ingredientUnit?->product_variant_id ?? 0))
                ->filter(fn (int $id) => $id > 0)
                ->unique()
                ->values()
                ->all()
            : [];

        $avgCostByVariant = $this->batchResolveIngredientAvgCosts($merchantId, $ingredientVariantIds);

        return $this->formatVariantRecipeSummary($variant, $recipe, $avgCostByVariant);
    }

    /**
     * Buat atau perbarui resep untuk satu varian produk.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function upsertForVariant(int $variantId, array $data): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $variant = ProductVariant::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($variantId);

        $rawItems = $data['items'] ?? [];
        $unitIds = collect($rawItems)->pluck('ingredient_variant_unit_id')->map(fn ($id) => (int) $id)->unique()->all();

        $ingredientUnits = ProductVariantUnit::query()
            ->where('merchant_id', $merchantId)
            ->whereIn('id', $unitIds)
            ->get(['id', 'product_variant_id'])
            ->keyBy('id');

        foreach ($rawItems as $idx => $row) {
            $unitId = (int) $row['ingredient_variant_unit_id'];
            $vu = $ingredientUnits->get($unitId);
            if (! $vu) {
                throw ValidationException::withMessages([
                    "items.{$idx}.ingredient_variant_unit_id" => 'Satuan bahan baku tidak ditemukan.',
                ]);
            }
            if ((int) $vu->product_variant_id === (int) $variant->id) {
                throw ValidationException::withMessages([
                    "items.{$idx}.ingredient_variant_unit_id" => 'Varian produk tidak dapat menjadi bahan baku bagi dirinya sendiri.',
                ]);
            }
        }

        $userId = auth()->guard('merchant')->id();
        $now = now();

        DB::transaction(function () use ($merchantId, $variant, $data, $rawItems, $userId, $now) {
            $recipe = ProductRecipe::withTrashed()
                ->where('merchant_id', $merchantId)
                ->where('product_variant_id', $variant->id)
                ->first();

            if ($recipe) {
                if ($recipe->trashed()) {
                    $recipe->restore();
                }
                $recipe->update([
                    'yield_qty' => round(max(0.0001, (float) ($data['yield_qty'] ?? 1)), 4),
                    'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                    'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                    'updated_by' => $userId,
                ]);
            } else {
                $recipe = ProductRecipe::query()->create([
                    'merchant_id' => $merchantId,
                    'product_variant_id' => $variant->id,
                    'yield_qty' => round(max(0.0001, (float) ($data['yield_qty'] ?? 1)), 4),
                    'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                    'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
            }

            ProductRecipeItem::query()
                ->where('merchant_id', $merchantId)
                ->where('product_recipe_id', $recipe->id)
                ->delete();

            $rows = [];
            foreach (array_values($rawItems) as $index => $row) {
                $rows[] = [
                    'merchant_id' => $merchantId,
                    'product_recipe_id' => $recipe->id,
                    'ingredient_variant_unit_id' => (int) $row['ingredient_variant_unit_id'],
                    'quantity' => round((float) $row['quantity'], 4),
                    'waste_percent' => round(max(0.0, min(95.0, (float) ($row['waste_percent'] ?? 0))), 2),
                    'notes' => isset($row['notes']) && trim((string) $row['notes']) !== '' ? trim((string) $row['notes']) : null,
                    'sort_order' => $index,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            ProductRecipeItem::query()->insert($rows);
        });

        return $this->showForVariant($variant->id);
    }

    public function deleteForVariant(int $variantId): void
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $recipe = ProductRecipe::query()
            ->where('merchant_id', $merchantId)
            ->where('product_variant_id', $variantId)
            ->firstOrFail();

        $recipe->delete();
    }

    /**
     * Sinkronisasi tautan bahan baku pada satu ModifierOption (mis. Extra Shot -> 18g Biji Kopi).
     *
     * @param  array<int, array{ingredient_variant_unit_id: int, quantity: float|int}>  $items
     * @return array<int, array<string, mixed>>
     */
    public function syncModifierOptionRecipes(int $modifierOptionId, array $items): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $option = ModifierOption::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($modifierOptionId);

        $now = now();

        DB::transaction(function () use ($merchantId, $option, $items, $now) {
            ModifierOptionRecipe::query()
                ->where('merchant_id', $merchantId)
                ->where('modifier_option_id', $option->id)
                ->delete();

            if (empty($items)) {
                return;
            }

            $rows = array_map(fn (array $row) => [
                'merchant_id' => $merchantId,
                'modifier_option_id' => $option->id,
                'ingredient_variant_unit_id' => (int) $row['ingredient_variant_unit_id'],
                'quantity' => round((float) $row['quantity'], 4),
                'created_at' => $now,
                'updated_at' => $now,
            ], $items);

            ModifierOptionRecipe::query()->insert($rows);
        });

        return ModifierOptionRecipe::query()
            ->where('merchant_id', $merchantId)
            ->where('modifier_option_id', $option->id)
            ->with(['ingredientUnit.unit:id,name,code', 'ingredientUnit.variant.product:id,name'])
            ->get()
            ->map(fn (ModifierOptionRecipe $r) => [
                'id' => (int) $r->id,
                'ingredient_variant_unit_id' => (int) $r->ingredient_variant_unit_id,
                'ingredient_name' => (string) ($r->ingredientUnit?->variant?->product?->name ?? 'Bahan'),
                'unit_name' => (string) ($r->ingredientUnit?->unit?->name ?? 'unit'),
                'quantity' => (float) $r->quantity,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>  $variantIds
     * @return array<int, float>
     */
    private function batchResolveIngredientAvgCosts(int $merchantId, array $variantIds): array
    {
        if (empty($variantIds) || ! Schema::hasTable('warehouse_stocks')) {
            return [];
        }

        return DB::table('warehouse_stocks')
            ->where('merchant_id', $merchantId)
            ->whereIn('product_variant_id', $variantIds)
            ->where('avg_cost', '>', 0)
            ->groupBy('product_variant_id')
            ->selectRaw('product_variant_id, AVG(avg_cost) as resolved_avg_cost')
            ->pluck('resolved_avg_cost', 'product_variant_id')
            ->map(fn ($v) => round((float) $v, 4))
            ->all();
    }

    /**
     * @param  array<int, float>  $avgCostByVariant
     * @return array<string, mixed>
     */
    private function formatVariantRecipeSummary(
        ProductVariant $variant,
        ?ProductRecipe $recipe,
        array $avgCostByVariant,
    ): array {
        /** @var ProductVariantUnit|null $baseUnit */
        $baseUnit = $variant->units->first();
        $sellingPrice = round((float) ($baseUnit?->default_price ?? 0), 2);
        $yieldQty = $recipe ? max(0.0001, (float) $recipe->yield_qty) : 1.0;

        $formattedItems = [];
        $totalBatchCost = 0.0;

        if ($recipe) {
            foreach ($recipe->items as $item) {
                $vu = $item->ingredientUnit;
                if (! $vu) {
                    continue;
                }
                $qty = (float) $item->quantity;
                $waste = (float) $item->waste_percent;
                $conversion = max(0.0001, (float) $vu->conversion_value);
                $effectiveQty = round($qty * (1 + ($waste / 100)), 4);
                $effectiveBaseQty = round($effectiveQty * $conversion, 4);

                $baseAvgCost = $avgCostByVariant[(int) $vu->product_variant_id] ?? 0.0;
                $unitCost = $baseAvgCost > 0
                    ? round($baseAvgCost * $conversion, 4)
                    : round((float) $vu->cost, 4);

                $lineCost = round($effectiveQty * $unitCost, 2);
                $totalBatchCost += $lineCost;

                $formattedItems[] = [
                    'id' => (int) $item->id,
                    'ingredient_variant_unit_id' => (int) $item->ingredient_variant_unit_id,
                    'ingredient_variant_id' => (int) $vu->product_variant_id,
                    'ingredient_name' => (string) ($vu->variant?->product?->name ?? 'Bahan'),
                    'ingredient_variant_name' => $vu->variant?->name,
                    'sku' => $vu->variant?->sku,
                    'unit_name' => (string) ($vu->unit?->name ?? 'unit'),
                    'conversion_value' => $conversion,
                    'quantity' => $qty,
                    'waste_percent' => $waste,
                    'effective_base_qty' => $effectiveBaseQty,
                    'unit_cost' => $unitCost,
                    'line_cost' => $lineCost,
                    'notes' => $item->notes,
                ];
            }
        }

        $estimatedFoodCost = $recipe ? round($totalBatchCost / $yieldQty, 2) : 0.0;
        $foodCostPercent = ($recipe && $sellingPrice > 0)
            ? round(($estimatedFoodCost / $sellingPrice) * 100, 1)
            : 0.0;
        $estimatedMargin = $recipe ? round($sellingPrice - $estimatedFoodCost, 2) : 0.0;
        $marginPercent = ($recipe && $sellingPrice > 0)
            ? round(($estimatedMargin / $sellingPrice) * 100, 1)
            : 0.0;

        return [
            'product_variant_id' => (int) $variant->id,
            'product_id' => (int) $variant->product_id,
            'product_name' => (string) ($variant->product?->name ?? 'Produk'),
            'variant_name' => $variant->name,
            'sku' => $variant->sku,
            'unit_name' => (string) ($baseUnit?->unit?->name ?? 'pcs'),
            'selling_price' => $sellingPrice,
            'has_recipe' => $recipe !== null,
            'recipe_id' => $recipe ? (int) $recipe->id : null,
            'is_active' => $recipe ? (bool) $recipe->is_active : false,
            'yield_qty' => $yieldQty,
            'notes' => $recipe?->notes,
            'ingredient_count' => count($formattedItems),
            'estimated_food_cost' => $estimatedFoodCost,
            'food_cost_percent' => $foodCostPercent,
            'estimated_margin' => $estimatedMargin,
            'margin_percent' => $marginPercent,
            'items' => $formattedItems,
        ];
    }
}
