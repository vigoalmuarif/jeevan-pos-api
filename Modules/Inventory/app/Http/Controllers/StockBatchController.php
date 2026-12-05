<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Inventory\Services\StockBatchService;

class StockBatchController extends BaseController
{
    public function __construct(
        private readonly StockBatchService $batches,
    ) {}

    public function options(): JsonResponse
    {
        return $this->success($this->batches->getOptions());
    }

    public function index(Request $request): JsonResponse
    {
        $data = $this->batches->monitoring([
            'warehouse_id' => $request->query('warehouse_id'),
            'status' => $request->query('status', 'all'),
            'search' => $request->query('search', ''),
            'include_empty' => $request->query('include_empty', false),
        ]);

        return $this->success($data);
    }
}
