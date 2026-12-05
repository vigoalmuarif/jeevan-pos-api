<?php

declare(strict_types=1);

namespace Modules\Purchase\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;

class GoodsReceiptItemBatch extends BaseModel
{
    use BelongsToMerchant;

    protected $table = 'goods_receipt_item_batches';

    protected $fillable = [
        'goods_receipt_item_id',
        'batch_number',
        'expiry_date',
        'unit_quantity',
        'base_quantity',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date',
            'unit_quantity' => 'decimal:4',
            'base_quantity' => 'decimal:4',
        ];
    }

    public function goodsReceiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class);
    }
}
