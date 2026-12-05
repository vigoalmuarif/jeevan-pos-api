<?php

use Illuminate\Support\Facades\Route;
use Modules\Product\Http\Controllers\BrandController;
use Modules\Product\Http\Controllers\CategoryController;
use Modules\Product\Http\Controllers\ProductController;
use Modules\Product\Http\Controllers\PriceListController;
use Modules\Product\Http\Controllers\ProductPriceController;
use Modules\Product\Http\Controllers\ProductVariantUnitController;
use Modules\Product\Http\Controllers\AssortmentController;
use Modules\Product\Http\Controllers\ModifierGroupController;
use Modules\Product\Http\Controllers\ProductRecipeController;
use Modules\Product\Http\Controllers\UnitController;

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
])
    ->group(function () {
        Route::get('products', [ProductController::class, 'index'])->middleware('role_or_permission:owner|product.view');
        Route::post('products', [ProductController::class, 'store'])->middleware('role_or_permission:owner|product.create');
        Route::get('products/{product}', [ProductController::class, 'show'])->whereNumber('product')->middleware('role_or_permission:owner|product.view');
        Route::post('products/{product}', [ProductController::class, 'update'])->whereNumber('product')->middleware('role_or_permission:owner|product.update');
        Route::patch('products/{product}', [ProductController::class, 'update'])->whereNumber('product')->middleware('role_or_permission:owner|product.update');
        Route::delete('products/{product}', [ProductController::class, 'destroy'])->whereNumber('product')->middleware('role_or_permission:owner|product.delete');
        Route::post('products/{product}/variants', [ProductController::class, 'storeVariant'])->whereNumber('product')->middleware('role_or_permission:owner|product.create');
        Route::patch('products/{product}/variants/{variant}', [ProductController::class, 'updateVariant'])->whereNumber('product')->whereNumber('variant')->middleware('role_or_permission:owner|product.update');
        Route::delete('products/{product}/variants/{variant}', [ProductController::class, 'destroyVariant'])->whereNumber('product')->whereNumber('variant')->middleware('role_or_permission:owner|product.delete');
        Route::post('variants/{variant}/units', [ProductVariantUnitController::class, 'store'])->whereNumber('variant')->middleware('role_or_permission:owner|product.create');
        Route::patch('variant-units/{variantUnit}', [ProductVariantUnitController::class, 'update'])->whereNumber('variantUnit')->middleware('role_or_permission:owner|product.update');
        Route::delete('variant-units/{variantUnit}', [ProductVariantUnitController::class, 'destroy'])->whereNumber('variantUnit')->middleware('role_or_permission:owner|product.delete');

        Route::get('price-lists', [PriceListController::class, 'index'])->middleware('role_or_permission:owner|product.view');
        Route::post('price-lists', [PriceListController::class, 'store'])->middleware('role_or_permission:owner|product.create');
        Route::get('price-lists/{priceList}', [PriceListController::class, 'show'])->whereNumber('priceList')->middleware('role_or_permission:owner|product.view');
        Route::patch('price-lists/{priceList}', [PriceListController::class, 'update'])->whereNumber('priceList')->middleware('role_or_permission:owner|product.update');
        Route::delete('price-lists/{priceList}', [PriceListController::class, 'destroy'])->whereNumber('priceList')->middleware('role_or_permission:owner|product.delete');
        Route::get('price-lists/{priceList}/items', [PriceListController::class, 'items'])->whereNumber('priceList')->middleware('role_or_permission:owner|product.view');
        Route::put('price-lists/{priceList}/items', [PriceListController::class, 'bulkUpsertItems'])->whereNumber('priceList')->middleware('role_or_permission:owner|product.update');
        Route::get('variant-units/{variantUnit}/prices', [ProductPriceController::class, 'index'])->whereNumber('variantUnit')->middleware('role_or_permission:owner|product.view');
        Route::get('variant-units/{variantUnit}/resolved-price', [ProductPriceController::class, 'resolve'])->whereNumber('variantUnit')->middleware('role_or_permission:owner|product.view');
        Route::post('variant-units/{variantUnit}/prices', [ProductPriceController::class, 'store'])->whereNumber('variantUnit')->middleware('role_or_permission:owner|product.create');
        Route::patch('variant-units/{variantUnit}/prices/{price}', [ProductPriceController::class, 'update'])->whereNumber('variantUnit')->whereNumber('price')->middleware('role_or_permission:owner|product.update');
        Route::delete('variant-units/{variantUnit}/prices/{price}', [ProductPriceController::class, 'destroy'])->whereNumber('variantUnit')->whereNumber('price')->middleware('role_or_permission:owner|product.delete');

        Route::get('assortment-groups', [AssortmentController::class, 'index'])->middleware('role_or_permission:owner|product.view');
        Route::post('assortment-groups', [AssortmentController::class, 'store'])->middleware('role_or_permission:owner|product.create');
        Route::patch('assortment-groups/{group}', [AssortmentController::class, 'update'])->whereNumber('group')->middleware('role_or_permission:owner|product.update');
        Route::delete('assortment-groups/{group}', [AssortmentController::class, 'destroy'])->whereNumber('group')->middleware('role_or_permission:owner|product.delete');
        Route::put('assortment-groups/{group}/variants', [AssortmentController::class, 'syncVariants'])->whereNumber('group')->middleware('role_or_permission:owner|product.update');
        Route::put('branches/{branch}/assortment-groups', [AssortmentController::class, 'syncBranchGroups'])->whereNumber('branch')->middleware('role_or_permission:owner|product.update');
        Route::put('branches/{branch}/product-overrides/{variant}', [AssortmentController::class, 'setOverride'])->whereNumber('branch')->whereNumber('variant')->middleware('role_or_permission:owner|product.update');
        Route::delete('branches/{branch}/product-overrides/{variant}', [AssortmentController::class, 'removeOverride'])->whereNumber('branch')->whereNumber('variant')->middleware('role_or_permission:owner|product.update');
        Route::get('branches/{branch}/active-products', [AssortmentController::class, 'activeProducts'])->whereNumber('branch')->middleware('role_or_permission:owner|product.view');
        Route::get('branches/{branch}/product-availability', [AssortmentController::class, 'availability'])->whereNumber('branch')->middleware('role_or_permission:owner|product.view|product.update');
        Route::get('products/{product}/branch-availability', [AssortmentController::class, 'productBranchAvailability'])->whereNumber('product')->middleware('role_or_permission:owner|product.view|product.update');

        Route::get('modifier-groups', [ModifierGroupController::class, 'index'])->middleware('role_or_permission:owner|product.view');
        Route::post('modifier-groups', [ModifierGroupController::class, 'store'])->middleware('role_or_permission:owner|product.create');
        Route::get('modifier-groups/{modifierGroup}', [ModifierGroupController::class, 'show'])->whereNumber('modifierGroup')->middleware('role_or_permission:owner|product.view');
        Route::patch('modifier-groups/{modifierGroup}', [ModifierGroupController::class, 'update'])->whereNumber('modifierGroup')->middleware('role_or_permission:owner|product.update');
        Route::delete('modifier-groups/{modifierGroup}', [ModifierGroupController::class, 'destroy'])->whereNumber('modifierGroup')->middleware('role_or_permission:owner|product.delete');
        Route::put('products/{product}/modifier-groups', [ModifierGroupController::class, 'syncProductGroups'])->whereNumber('product')->middleware('role_or_permission:owner|product.update');

        Route::get('recipes', [ProductRecipeController::class, 'index'])->middleware('role_or_permission:owner|product.view');
        Route::get('recipes/ingredients', [ProductRecipeController::class, 'ingredients'])->middleware('role_or_permission:owner|product.view');
        Route::get('variants/{variant}/recipe', [ProductRecipeController::class, 'show'])->whereNumber('variant')->middleware('role_or_permission:owner|product.view');
        Route::put('variants/{variant}/recipe', [ProductRecipeController::class, 'upsert'])->whereNumber('variant')->middleware('role_or_permission:owner|product.update');
        Route::delete('variants/{variant}/recipe', [ProductRecipeController::class, 'destroy'])->whereNumber('variant')->middleware('role_or_permission:owner|product.update');
        Route::put('modifier-options/{modifierOption}/recipes', [ProductRecipeController::class, 'syncModifierOption'])->whereNumber('modifierOption')->middleware('role_or_permission:owner|product.update');

        Route::name('products.')
            ->group(function() {
                Route::apiResource('units', UnitController::class)->names('units');
                Route::apiResource('categories', CategoryController::class)->names('categories');
                Route::apiResource('brands', BrandController::class)->names('brands');
            });
    });
