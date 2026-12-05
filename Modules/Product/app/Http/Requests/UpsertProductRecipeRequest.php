<?php

declare(strict_types=1);

namespace Modules\Product\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Abstracts\BaseFormRequest;

class UpsertProductRecipeRequest extends BaseFormRequest
{
    protected string $permissionPrefix = 'product';

    protected function isUpdate(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $merchantId = $this->merchantId();

        return [
            'yield_qty' => ['sometimes', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.ingredient_variant_unit_id' => [
                'required',
                'integer',
                Rule::exists('product_variant_units', 'id')
                    ->where('merchant_id', $merchantId)
                    ->whereNull('deleted_at'),
            ],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.waste_percent' => ['sometimes', 'numeric', 'min:0', 'max:95'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
