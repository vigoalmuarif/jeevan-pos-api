<?php

namespace Modules\Purchase\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Purchase\Services\PurchaseAnalyticsService;

class PurchaseAnalyticsController extends BaseController
{
    public function __construct(private readonly PurchaseAnalyticsService $analytics) {}

    public function overview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->success($this->analytics->overview(
            dateFrom: $validated['date_from'] ?? null,
            dateTo: $validated['date_to'] ?? null,
            branchId: isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
        ));
    }
}
