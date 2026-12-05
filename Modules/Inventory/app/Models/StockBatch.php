<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Operational\Models\Warehouse;
use Modules\Product\Models\ProductVariant;

class StockBatch extends BaseModel
{
    use BelongsToMerchant;

    protected $table = 'stock_batches';

    protected $fillable = [
        'warehouse_id',
        'product_variant_id',
        'batch_number',
        'expiry_date',
        'qty_received',
        'qty_remaining',
        'unit_cost',
        'source_type',
        'source_id',
        'created_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date',
            'qty_received' => 'decimal:4',
            'qty_remaining' => 'decimal:4',
            'unit_cost' => 'decimal:4',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }
}
