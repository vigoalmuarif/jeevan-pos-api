<?php

declare(strict_types=1);

namespace Modules\Product\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Modules\Core\Helpers\MerchantContext;
use Modules\Product\Http\Requests\UpsertProductRecipeRequest;
use Modules\Product\Services\ProductRecipeService;

class ProductRecipeController extends Controller
{
    public function __construct(
        private readonly ProductRecipeService $service,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(
            $this->service->listVariantsWithRecipeSummary(
                $request->only(['search', 'has_recipe', 'per_page', 'page']),
            ),
        );
    }

    public function ingredients(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->listIngredientOptions(
                $request->only(['search', 'include_all']),
            ),
        ]);
    }

    public function show(int $variant): JsonResponse
    {
        return response()->json([
            'data' => $this->service->showForVariant($variant),
        ]);
    }

    public function upsert(UpsertProductRecipeRequest $request, int $variant): JsonResponse
    {
        return response()->json([
            'data' => $this->service->upsertForVariant($variant, $request->validated()),
            'message' => 'Resep produk berhasil disimpan.',
        ]);
    }

    public function destroy(int $variant): JsonResponse
    {
        $this->service->deleteForVariant($variant);

        return response()->json([
            'message' => 'Resep produk berhasil dihapus.',
        ]);
    }

    public function syncModifierOption(Request $request, int $modifierOption): JsonResponse
    {
        $merchantId = MerchantContext::id();
        $validated = $request->validate([
            'items' => ['present', 'array'],
            'items.*.ingredient_variant_unit_id' => [
                'required',
                'integer',
                Rule::exists('product_variant_units', 'id')
                    ->where('merchant_id', $merchantId)
                    ->whereNull('deleted_at'),
            ],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
        ]);

        return response()->json([
            'data' => $this->service->syncModifierOptionRecipes($modifierOption, $validated['items']),
            'message' => 'Tautan bahan baku modifier berhasil disimpan.',
        ]);
    }
}
