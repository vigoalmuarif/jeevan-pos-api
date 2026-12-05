<?php

declare(strict_types=1);

namespace Modules\ExtPurchaseRequest\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\ExtPurchaseRequest\Http\Requests\CancelPurchaseRequestRequest;
use Modules\ExtPurchaseRequest\Http\Requests\ConvertPurchaseRequestToOrdersRequest;
use Modules\ExtPurchaseRequest\Http\Requests\PurchaseRequestProductOptionsRequest;
use Modules\ExtPurchaseRequest\Http\Requests\RejectPurchaseRequestRequest;
use Modules\ExtPurchaseRequest\Http\Requests\RequestRevisionPurchaseRequestRequest;
use Modules\ExtPurchaseRequest\Http\Requests\StorePurchaseRequestRequest;
use Modules\ExtPurchaseRequest\Services\PurchaseRequestService;
use Modules\ExtPurchaseRequest\Transformers\PurchaseRequestListResource;
use Modules\ExtPurchaseRequest\Transformers\PurchaseRequestResource;
use Modules\Purchase\Transformers\PurchaseOrderListResource;

class PurchaseRequestController extends Controller
{
    public function __construct(
        private readonly PurchaseRequestService $service,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $filterBag = $request->query('filter');
        $filterArray = is_array($filterBag) ? $filterBag : [];

        $pick = static fn (string $key): mixed => $filterArray[$key] ?? $request->query($key);
        $pickInt = static function (mixed $value): ?int {
            if ($value === null || $value === '' || ! is_numeric($value)) {
                return null;
            }
            $int = (int) $value;

            return $int > 0 ? $int : null;
        };

        $sortBy = $request->query('sort_by');
        $sortDir = $request->query('sort_dir');
        $sortParam = $request->query('sort');
        if (is_string($sortParam) && trim($sortParam) !== '' && ! is_string($sortBy)) {
            $trimmed = trim($sortParam);
            if (str_starts_with($trimmed, '-')) {
                $sortBy = substr($trimmed, 1);
                $sortDir = 'desc';
            } else {
                $sortBy = $trimmed;
                $sortDir = 'asc';
            }
        }

        $filters = [
            'status' => $pick('status'),
            'warehouse_id' => $pickInt($pick('warehouse_id')),
            'branch_id' => $pickInt($pick('branch_id')),
            'source' => $pick('source'),
            'search' => $pick('search'),
            'sort_by' => $sortBy,
            'sort_dir' => $sortDir,
        ];

        return PurchaseRequestListResource::collection($this->service->getPaginated($filters, $perPage));
    }

    public function options(): JsonResponse
    {
        return response()->json($this->service->getOptions());
    }

    public function productOptions(PurchaseRequestProductOptionsRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->searchProductOptions($request->validated()),
        ]);
    }

    public function lowStockSuggestions(Request $request): JsonResponse
    {
        $warehouseId = (int) $request->query('warehouse_id', 0);
        $branchId = $request->query('branch_id') ? (int) $request->query('branch_id') : null;

        return response()->json([
            'data' => $this->service->getLowStockSuggestions($warehouseId, $branchId),
        ]);
    }

    public function approvedItems(Request $request): JsonResponse
    {
        $pickInt = static function (mixed $value): ?int {
            if ($value === null || $value === '' || ! is_numeric($value)) {
                return null;
            }
            $int = (int) $value;

            return $int > 0 ? $int : null;
        };

        $items = $this->service->getApprovedItems([
            'purchase_request_id' => $pickInt($request->query('purchase_request_id')),
            'warehouse_id' => $pickInt($request->query('warehouse_id')),
            'branch_id' => $pickInt($request->query('branch_id')),
            'product_variant_id' => $pickInt($request->query('product_variant_id')),
        ]);

        return response()->json([
            'data' => $items->map(fn ($item) => [
                'purchase_request_item_id' => $item->id,
                'purchase_request_id' => $item->purchase_request_id,
                'document_number' => $item->purchaseRequest?->document_number,
                'request_date' => $item->purchaseRequest?->request_date?->format('Y-m-d'),
                'required_date' => $item->purchaseRequest?->required_date?->format('Y-m-d'),
                'warehouse_id' => $item->purchaseRequest?->warehouse_id,
                'warehouse_name' => $item->purchaseRequest?->warehouse?->name,
                'branch_id' => $item->purchaseRequest?->branch_id,
                'branch_name' => $item->purchaseRequest?->branch?->name,
                'product_id' => $item->productVariant?->product_id,
                'product_variant_id' => $item->product_variant_id,
                'product_name' => $item->productVariant?->product?->name,
                'variant_name' => $item->productVariant?->name,
                'sku' => $item->productVariant?->sku,
                'tax_rate' => $item->getAttribute('resolved_tax_rate') ?? 0.0,
                'unit_id' => $item->unit_id,
                'unit_name' => $item->unit?->name,
                'unit_code' => $item->unit?->code,
                'conversion_rate' => (string) $item->conversion_rate,
                'base_quantity' => (string) $item->base_quantity,
                'ordered_base_quantity' => (string) $item->ordered_base_quantity,
                'remaining_base_quantity' => (string) $item->remaining_base_quantity,
                'suggested_supplier_id' => $item->suggested_supplier_id,
                'suggested_supplier_name' => $item->suggestedSupplier?->name,
                'preferred_supplier_id' => $item->getAttribute('preferred_supplier_id'),
                'supplier_catalogs' => $item->getAttribute('supplier_catalogs') ?? [],
                'estimated_unit_price' => $item->estimated_unit_price !== null ? (string) $item->estimated_unit_price : null,
                'notes' => $item->notes,
            ]),
        ]);
    }

    public function approvedItemOptions(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->getApprovedItemOptions(
                (string) $request->query('type', ''),
                (string) $request->query('search', ''),
            ),
        ]);
    }

    public function show(int $id): PurchaseRequestResource
    {
        return new PurchaseRequestResource($this->service->find($id));
    }

    public function store(StorePurchaseRequestRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $pr = $this->service->create($validated, $validated['items']);

        return (new PurchaseRequestResource($this->service->find($pr->id)))
            ->response()
            ->setStatusCode(201);
    }

    public function update(StorePurchaseRequestRequest $request, int $id): PurchaseRequestResource
    {
        $validated = $request->validated();
        $this->service->update($id, $validated, $validated['items']);

        return new PurchaseRequestResource($this->service->find($id));
    }

    public function destroy(int $id): JsonResponse
    {
        $this->service->delete($id);

        return response()->json(['message' => 'Purchase Request berhasil dihapus.'], 200);
    }

    public function submit(int $id): PurchaseRequestResource
    {
        $pr = $this->service->submit($id);

        return new PurchaseRequestResource($this->service->find($pr->id));
    }

    public function approve(Request $request, int $id): PurchaseRequestResource
    {
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $pr = $this->service->approve($id, $validated['notes'] ?? null);

        return new PurchaseRequestResource($this->service->find($pr->id));
    }

    public function reject(RejectPurchaseRequestRequest $request, int $id): PurchaseRequestResource
    {
        $pr = $this->service->reject($id, $request->validated()['reason']);

        return new PurchaseRequestResource($this->service->find($pr->id));
    }

    public function requestRevision(RequestRevisionPurchaseRequestRequest $request, int $id): PurchaseRequestResource
    {
        $pr = $this->service->requestRevision($id, $request->validated()['reason']);

        return new PurchaseRequestResource($this->service->find($pr->id));
    }

    public function cancel(CancelPurchaseRequestRequest $request, int $id): PurchaseRequestResource
    {
        $pr = $this->service->cancel($id, $request->validated()['reason']);

        return new PurchaseRequestResource($this->service->find($pr->id));
    }

    public function close(int $id): PurchaseRequestResource
    {
        $pr = $this->service->close($id);

        return new PurchaseRequestResource($this->service->find($pr->id));
    }

    public function convertToOrders(ConvertPurchaseRequestToOrdersRequest $request): JsonResponse
    {
        $orders = \Illuminate\Database\Eloquent\Collection::make(
            $this->service->convertToOrders($request->validated()['groups'])->all()
        );
        $orders->load([
            'supplier:id,name,code',
            'warehouse:id,name,code',
            'branch:id,name,code',
        ]);
        $orders->loadCount('items');

        return response()->json([
            'message' => count($orders).' Purchase Order berhasil dibuat dari Purchase Request.',
            'data' => PurchaseOrderListResource::collection($orders),
        ], 201);
    }
}
