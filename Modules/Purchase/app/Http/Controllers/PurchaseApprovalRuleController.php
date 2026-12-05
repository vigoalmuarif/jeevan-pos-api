<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Purchase\Http\Requests\StorePurchaseApprovalRuleRequest;
use Modules\Purchase\Models\PurchaseApprovalRule;
use Modules\Purchase\Services\PurchaseApprovalService;

class PurchaseApprovalRuleController extends BaseController
{
    public function __construct(
        private readonly PurchaseApprovalService $approvals,
    ) {}

    public function options(): JsonResponse
    {
        return $this->success($this->approvals->getOptions());
    }

    public function index(Request $request): JsonResponse
    {
        $docType = $request->query('document_type');
        $rules = $this->approvals->listRules(is_string($docType) ? $docType : null);

        return $this->success($rules->map(fn (PurchaseApprovalRule $r) => $this->formatRule($r))->values());
    }

    public function store(StorePurchaseApprovalRuleRequest $request): JsonResponse
    {
        $rule = $this->approvals->createRule($request->validated());

        return $this->created($this->formatRule($rule), 'Aturan persetujuan berhasil ditambahkan.');
    }

    public function update(StorePurchaseApprovalRuleRequest $request, int $id): JsonResponse
    {
        $rule = $this->approvals->updateRule($id, $request->validated());

        return $this->success($this->formatRule($rule), 'Aturan persetujuan berhasil diperbarui.');
    }

    public function destroy(int $id): JsonResponse
    {
        $this->approvals->deleteRule($id);

        return $this->noContent();
    }

    private function formatRule(PurchaseApprovalRule $r): array
    {
        return [
            'id' => $r->id,
            'document_type' => $r->document_type,
            'branch_id' => $r->branch_id,
            'branch_name' => $r->branch?->name,
            'level' => $r->level,
            'name' => $r->name,
            'min_amount' => $r->min_amount !== null ? (float) $r->min_amount : null,
            'max_amount' => $r->max_amount !== null ? (float) $r->max_amount : null,
            'role_id' => $r->role_id,
            'role_name' => $r->role?->name,
            'user_id' => $r->user_id,
            'user_name' => $r->user?->name,
            'is_active' => (bool) $r->is_active,
        ];
    }
}
