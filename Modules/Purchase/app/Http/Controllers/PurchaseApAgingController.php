<?php

namespace Modules\Purchase\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Purchase\Services\PurchaseApAgingService;

class PurchaseApAgingController extends BaseController
{
    public function __construct(private readonly PurchaseApAgingService $aging) {}

    public function summary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'as_of_date' => ['nullable', 'date'],
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->success($this->aging->summary(
            asOfDate: $validated['as_of_date'] ?? null,
            supplierId: isset($validated['supplier_id']) ? (int) $validated['supplier_id'] : null,
            branchId: isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
        ));
    }

    public function supplierStatement(Request $request, int $supplierId): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        return $this->success($this->aging->supplierStatement(
            supplierId: $supplierId,
            dateFrom: $validated['date_from'] ?? null,
            dateTo: $validated['date_to'] ?? null,
        ));
    }
}
