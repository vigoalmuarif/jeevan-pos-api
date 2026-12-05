<?php

declare(strict_types=1);

namespace Modules\Purchase\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Core\Traits\HasAudit;
use Modules\Operational\Models\Branch;
use Modules\User\Models\User;
use Spatie\Permission\Models\Role;

class PurchaseApprovalRule extends BaseModel
{
    use BelongsToMerchant, HasAudit, SoftDeletes;

    public const DOC_PURCHASE_ORDER = 'purchase_order';
    public const DOC_PURCHASE_REQUEST = 'purchase_request';

    protected $table = 'purchase_approval_rules';

    protected $fillable = [
        'branch_id',
        'document_type',
        'level',
        'name',
        'min_amount',
        'max_amount',
        'role_id',
        'user_id',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'min_amount' => 'decimal:2',
            'max_amount' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
