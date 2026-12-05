<?php

declare(strict_types=1);

namespace Modules\Purchase\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Abstracts\BaseModel;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\User\Models\User;

class PurchaseApprovalStep extends BaseModel
{
    use BelongsToMerchant;

    public const STATUS_WAITING = 'waiting';
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_REVISION_REQUESTED = 'revision_requested';
    public const STATUS_SUPERSEDED = 'superseded';

    protected $table = 'purchase_approval_steps';

    protected $fillable = [
        'approvable_type',
        'approvable_id',
        'approval_rule_id',
        'cycle',
        'level',
        'label',
        'role_id',
        'role_name',
        'user_id',
        'status',
        'acted_by',
        'acted_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'cycle' => 'integer',
            'level' => 'integer',
            'acted_at' => 'datetime',
        ];
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(PurchaseApprovalRule::class, 'approval_rule_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acted_by');
    }
}
