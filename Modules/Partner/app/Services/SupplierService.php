<?php

namespace Modules\Partner\Services;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Support\DataTableConfig;
use Modules\Core\Support\ServerSideTable;
use Modules\Partner\Models\Supplier;
use Spatie\QueryBuilder\AllowedFilter;

class SupplierService
{
    public function __construct(protected Supplier $model) {}

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $config = new DataTableConfig(
            allowedFields: [
                'id',
                'code',
                'name',
                'contact_person',
                'phone',
                'payment_term_days',
                'is_active',
                'created_at',
            ],
            allowedFilters: [
                AllowedFilter::exact('is_active'),
                AllowedFilter::exact('region_id'),
            ],
            with: [],
            withCount: ['products'],
            allowedSorts: ['name', 'code', 'products_count', 'created_at'],
            searchableColumns: ['name', 'code', 'phone', 'email', 'contact_person'],
            defaultSort: '-created_at',
        );

        return ServerSideTable::paginate($this->model->newQuery(), $config, $request);
    }

    public function getSupplierProducts(Supplier $supplier, Request $request): array
    {
        $merchantId = (int) MerchantContext::id();
        abort_unless((int) $supplier->merchant_id === $merchantId, 404, 'Supplier tidak ditemukan.');

        $search = trim((string) $request->query('search', ''));
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(50, max(1, (int) $request->query('per_page', 10)));

        $query = DB::table('product_supplier as ps')
            ->join('products as p', 'p.id', '=', 'ps.product_id')
            ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
            ->where('ps.merchant_id', $merchantId)
            ->where('ps.supplier_id', $supplier->id)
            ->where('p.merchant_id', $merchantId)
            ->whereNull('p.deleted_at');

        if ($search !== '') {
            $like = '%' . mb_strtolower($search) . '%';
            $query->where(function ($q) use ($like, $merchantId) {
                $q->whereRaw('LOWER(p.name) LIKE ?', [$like])
                    ->orWhereExists(function ($sub) use ($like, $merchantId) {
                        $sub->select(DB::raw(1))
                            ->from('product_variants as pv')
                            ->whereColumn('pv.product_id', 'p.id')
                            ->where('pv.merchant_id', $merchantId)
                            ->whereNull('pv.deleted_at')
                            ->whereRaw('LOWER(pv.sku) LIKE ?', [$like]);
                    });
            });
        }

        $paginator = $query
            ->orderBy('p.name')
            ->paginate(
                $perPage,
                [
                    'p.id',
                    'p.name',
                    'p.type',
                    'p.is_active',
                    'b.name as brand_name',
                ],
                'page',
                $page
            );

        $items = collect($paginator->items());
        $productIds = $items->pluck('id')->map(fn ($id) => (int) $id)->all();

        $variantsByProduct = [];
        $categoriesByProduct = [];

        if ($productIds !== []) {
            $variantRows = DB::table('product_variants as pv')
                ->leftJoin('product_variant_units as pvu', function ($join) use ($merchantId) {
                    $join->on('pvu.product_variant_id', '=', 'pv.id')
                        ->where('pvu.merchant_id', '=', $merchantId)
                        ->where('pvu.is_base', '=', true)
                        ->whereNull('pvu.deleted_at');
                })
                ->leftJoin('units as u', 'u.id', '=', 'pvu.unit_id')
                ->where('pv.merchant_id', $merchantId)
                ->whereIn('pv.product_id', $productIds)
                ->where('pv.is_active', true)
                ->whereNull('pv.deleted_at')
                ->orderByDesc('pv.is_default')
                ->orderBy('pv.id')
                ->get([
                    'pv.product_id',
                    'pv.sku',
                    'pvu.cost',
                    'pvu.default_price',
                    'u.name as unit_name',
                ]);

            foreach ($variantRows as $row) {
                $pId = (int) $row->product_id;
                if (! isset($variantsByProduct[$pId])) {
                    $variantsByProduct[$pId] = [
                        'count' => 0,
                        'default_sku' => $row->sku,
                        'base_unit_name' => $row->unit_name,
                        'cost' => $row->cost !== null ? (float) $row->cost : 0.0,
                        'default_price' => $row->default_price !== null ? (float) $row->default_price : 0.0,
                    ];
                }
                $variantsByProduct[$pId]['count']++;
            }

            $categoryRows = DB::table('product_categories as pc')
                ->join('categories as c', 'c.id', '=', 'pc.category_id')
                ->whereIn('pc.product_id', $productIds)
                ->orderBy('c.name')
                ->get(['pc.product_id', 'c.name']);

            foreach ($categoryRows as $row) {
                $categoriesByProduct[(int) $row->product_id][] = $row->name;
            }
        }

        $data = $items->map(function ($item) use ($variantsByProduct, $categoriesByProduct) {
            $pId = (int) $item->id;
            $variantInfo = $variantsByProduct[$pId] ?? null;

            return [
                'id' => $pId,
                'name' => $item->name,
                'type' => $item->type,
                'is_active' => (bool) $item->is_active,
                'brand_name' => $item->brand_name,
                'categories' => $categoriesByProduct[$pId] ?? [],
                'variants_count' => $variantInfo['count'] ?? 0,
                'default_sku' => $variantInfo['default_sku'] ?? null,
                'base_unit_name' => $variantInfo['base_unit_name'] ?? null,
                'cost' => $variantInfo['cost'] ?? 0,
                'default_price' => $variantInfo['default_price'] ?? 0,
            ];
        })->values()->all();

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }



    public function create(array $data): Supplier
    {
        return DB::transaction(function () use ($data) {

            $supplier = Supplier::create([
                'merchant_id' => MerchantContext::id(),
                'code'        => $data['code'],
                'name'        => $data['name'],
                'contact_person' => $data['contact_person'],
                'phone'        => $data['phone'],
                'email'        => $data['email'],
                'region_code'  => $data['region_code'],
                'tax_id'       => $data['tax_id'],
                'address'      => $data['address'],
                'postal_code'  => $data['postal_code'],
                'payment_term_days' => $data['payment_term_days'],
                'bank_name'     => $data['bank_name'],
                'bank_account_name' => $data['bank_account_name'],
                'bank_account_number' => $data['bank_account_number'],
                'notes'        => $data['notes'],
                'is_active'    => $data['is_active'],
                'created_by'   => $data['created_by'],
            ]);

            return $supplier;
        });
    }


    public function update(
        Supplier $supplier,
        array $data
    ): Supplier {
        return DB::transaction(function () use ($supplier, $data) {
            $supplier->update([
                'merchant_id' => MerchantContext::id(),
                'code'        => $data['code'],
                'name'        => $data['name'],
                'contact_person' => $data['contact_person'],
                'phone'        => $data['phone'],
                'email'        => $data['email'],
                'region_code'  => $data['region_code'],
                'tax_id'       => $data['tax_id'],
                'address'      => $data['address'],
                'postal_code'  => $data['postal_code'],
                'payment_term_days' => $data['payment_term_days'],
                'bank_name'    => $data['bank_name'],
                'bank_account_name' => $data['bank_account_name'],
                'bank_account_number' => $data['bank_account_number'],
                'notes'        => $data['notes'],
                'is_active'    => $data['is_active'],
                'created_by'   => $data['created_by'],
            ]);

            return $supplier;
        });
    }


    public function delete(Supplier $supplier): void
    {
        $supplier->delete();
    }
}
