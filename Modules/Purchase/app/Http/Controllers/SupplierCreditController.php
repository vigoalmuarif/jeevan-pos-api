<?php

namespace Modules\Purchase\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Core\Abstracts\BaseController;
use Modules\Purchase\Services\SupplierCreditService;

class SupplierCreditController extends BaseController
{
    public function __construct(private readonly SupplierCreditService $credits) {}

    public function index(): JsonResponse
    {
        return $this->success($this->credits->listBalances());
    }

    public function show(int $supplierId): JsonResponse
    {
        return $this->success($this->credits->getSupplierDetail($supplierId));
    }

    public function storeDownPayment(Request $request, int $supplierId): JsonResponse
    {
        $validated = $request->validate([
            'payment_date' => ['required', 'date'],
            'payment_method' => ['required', Rule::in(['cash', 'transfer', 'giro', 'other'])],
            'amount' => ['required', 'numeric', 'gt:0'],
            'reference_number' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $mutation = $this->credits->recordDownPayment($supplierId, $validated);

        return $this->created($mutation, 'Uang muka / deposit supplier berhasil dicatat.');
    }
}
