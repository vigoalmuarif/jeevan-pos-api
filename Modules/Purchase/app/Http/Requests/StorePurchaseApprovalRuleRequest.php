<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Purchase\Models\PurchaseApprovalRule;

class StorePurchaseApprovalRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'document_type' => ['required', 'string', Rule::in([
                PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
            ])],
            'branch_id' => ['nullable', 'integer'],
            'level' => ['required', 'integer', 'min:1', 'max:20'],
            'name' => ['required', 'string', 'max:100'],
            'min_amount' => ['nullable', 'numeric', 'min:0'],
            'max_amount' => ['nullable', 'numeric', 'min:0'],
            'role_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
