<?php

namespace Modules\Purchase\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Purchase\Http\Requests\UpsertSupplierCatalogRequest;
use Modules\Purchase\Services\SupplierCatalogService;

class SupplierCatalogController extends BaseController
{
    public function __construct(private readonly SupplierCatalogService $catalog) {}

    public function index(Request $request, int $supplierId): JsonResponse
    {
        return $this->success(
            $this->catalog->listForSupplier($supplierId, (string) $request->query('search', ''))
        );
    }

    public function upsert(UpsertSupplierCatalogRequest $request, int $supplierId): JsonResponse
    {
        $entry = $this->catalog->upsert($supplierId, $request->validated());

        return $this->success($entry, 'Katalog harga supplier berhasil disimpan.');
    }

    public function destroy(int $supplierId, int $productId): JsonResponse
    {
        $this->catalog->delete($supplierId, $productId);

        return $this->noContent();
    }
}
