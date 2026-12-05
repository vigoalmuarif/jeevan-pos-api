<?php

namespace Modules\Purchase\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Core\Abstracts\BaseController;
use Modules\Purchase\Http\Requests\CancelPurchaseOrderRequest;
use Modules\Purchase\Http\Requests\StorePurchaseOrderRequest;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Services\PurchaseOrderService;
use Modules\Purchase\Transformers\PurchaseOrderListResource;
use Modules\Purchase\Transformers\PurchaseOrderResource;
use Modules\Purchase\Transformers\ReceivablePurchaseOrderResource;

class PurchaseOrderController extends BaseController
{
    public function __construct(private readonly PurchaseOrderService $orders) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $filterBag = $request->query('filter');
        if (is_array($filterBag)) {
            $cleaned = $filterBag;
            foreach (['supplier_id', 'warehouse_id', 'branch_id'] as $intKey) {
                if (array_key_exists($intKey, $cleaned) && $cleaned[$intKey] !== null && $cleaned[$intKey] !== '') {
                    if (! is_numeric($cleaned[$intKey]) || (int) $cleaned[$intKey] <= 0) {
                        unset($cleaned[$intKey]);
                    } else {
                        $cleaned[$intKey] = (string) (int) $cleaned[$intKey];
                    }
                }
            }
            $request->query->set('filter', $cleaned);
        }

        return PurchaseOrderListResource::collection(
            $this->orders->getPaginated($request)
        );
    }

    public function options(): JsonResponse
    {
        return $this->success($this->orders->getOptions());
    }

    public function receivable(Request $request): JsonResponse
    {
        $rawSupplierId = $request->query('supplier_id');
        $supplierId = is_numeric($rawSupplierId) && (int) $rawSupplierId > 0 ? (int) $rawSupplierId : null;

        return $this->success(
            ReceivablePurchaseOrderResource::collection($this->orders->getReceivable($supplierId))
        );
    }

    public function show(int $id): JsonResponse
    {
        return $this->success(new PurchaseOrderResource($this->orders->find($id)));
    }

    public function store(StorePurchaseOrderRequest $request): JsonResponse
    {
        $data = $request->validated();
        $order = $this->orders->create($data, $data['items']);

        return $this->created(
            new PurchaseOrderResource($this->orders->find($order->id)),
            'Draft Purchase Order berhasil dibuat.'
        );
    }

    public function update(StorePurchaseOrderRequest $request, int $id): JsonResponse
    {
        $data = $request->validated();
        $this->orders->update(PurchaseOrder::query()->findOrFail($id), $data, $data['items']);

        return $this->success(
            new PurchaseOrderResource($this->orders->find($id)),
            'Draft Purchase Order berhasil diperbarui.'
        );
    }

    public function destroy(int $id): JsonResponse
    {
        $this->orders->delete(PurchaseOrder::query()->findOrFail($id));

        return $this->noContent();
    }

    public function submit(int $id): JsonResponse
    {
        $order = $this->orders->submit(PurchaseOrder::query()->findOrFail($id));

        return $this->success(
            new PurchaseOrderResource($this->orders->find($order->id)),
            $order->status === \Modules\Purchase\Enums\PurchaseOrderStatus::PendingApproval
                ? 'Purchase Order berhasil diajukan untuk persetujuan.'
                : 'Purchase Order berhasil disetujui.'
        );
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $target = PurchaseOrder::query()->findOrFail($id);
        $wasPending = $target->status === \Modules\Purchase\Enums\PurchaseOrderStatus::PendingApproval;
        $order = $this->orders->approve($target, $validated['notes'] ?? null);

        $message = match ($order->status) {
            \Modules\Purchase\Enums\PurchaseOrderStatus::PendingApproval => $wasPending
                ? 'Tahap persetujuan tercatat. Menunggu persetujuan level berikutnya.'
                : 'Purchase Order berhasil diajukan untuk persetujuan.',
            default => 'Purchase Order berhasil disetujui.',
        };

        return $this->success(
            new PurchaseOrderResource($this->orders->find($order->id)),
            $message
        );
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $order = $this->orders->reject(PurchaseOrder::query()->findOrFail($id), $validated['reason']);

        return $this->success(
            new PurchaseOrderResource($this->orders->find($order->id)),
            'Purchase Order ditolak.'
        );
    }

    public function requestRevision(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $order = $this->orders->requestRevision(PurchaseOrder::query()->findOrFail($id), $validated['reason']);

        return $this->success(
            new PurchaseOrderResource($this->orders->find($order->id)),
            'Permintaan revisi Purchase Order berhasil dikirim.'
        );
    }

    public function cancel(CancelPurchaseOrderRequest $request, int $id): JsonResponse
    {
        $order = $this->orders->cancel(PurchaseOrder::query()->findOrFail($id), $request->validated('reason'));

        return $this->success(
            new PurchaseOrderResource($this->orders->find($order->id)),
            'Purchase Order berhasil dibatalkan.'
        );
    }

    public function close(int $id): JsonResponse
    {
        $order = $this->orders->close(PurchaseOrder::query()->findOrFail($id));

        return $this->success(
            new PurchaseOrderResource($this->orders->find($order->id)),
            'Purchase Order berhasil ditutup.'
        );
    }

    public function pdf(Request $request, int $id, \Modules\Purchase\Services\PurchasePdfService $pdfs): \Illuminate\Http\Response
    {
        [$pdf, $filename] = $pdfs->purchaseOrder($id);

        return $pdfs->toResponse($pdf, $filename, $request->boolean('download'));
    }
}
