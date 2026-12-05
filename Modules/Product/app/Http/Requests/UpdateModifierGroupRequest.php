<?php

declare(strict_types=1);

namespace Modules\Product\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateModifierGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'selection_type' => ['sometimes', 'required', 'string', Rule::in(['single', 'multiple'])],
            'is_required' => ['nullable', 'boolean'],
            'min_select' => ['nullable', 'integer', 'min:0', 'max:50'],
            'max_select' => ['nullable', 'integer', 'min:1', 'max:50'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'options' => ['sometimes', 'array', 'min:1'],
            'options.*.id' => ['nullable', 'integer', 'min:1'],
            'options.*.name' => ['required_with:options', 'string', 'max:120'],
            'options.*.price_adjustment' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'options.*.is_default' => ['nullable', 'boolean'],
            'options.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'options.*.is_active' => ['nullable', 'boolean'],
            'options.*.recipes' => ['sometimes', 'array'],
            'options.*.recipes.*.ingredient_variant_unit_id' => ['required', 'integer', 'min:1'],
            'options.*.recipes.*.quantity' => ['required', 'numeric', 'gt:0'],
        ];
    }
}
