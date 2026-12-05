<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Operational\Models\Branch;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Models\PurchaseApprovalRule;
use Modules\Purchase\Models\PurchaseApprovalStep;
use Modules\User\Models\User;

/**
 * Multi-Level Approval Matrix untuk Purchase Order (PO) dan Purchase Request (PR).
 *
 * Prinsip:
 * - Opsional & backward-compatible: jika merchant tidak punya rule aktif yang cocok,
 *   dokumen langsung lolos (1-klik approve seperti sebelumnya).
 * - min_amount & max_amount keduanya nullable/opsional.
 * - Setiap pengajuan ulang setelah revisi menaikkan `cycle` sehingga riwayat revisi &
 *   catatan approver sebelumnya tetap terekam rapi.
 */
class PurchaseApprovalService
{
    /** @return Collection<int, PurchaseApprovalRule> */
    public function listRules(?string $documentType = null): Collection
    {
        $query = PurchaseApprovalRule::query()
            ->with(['branch:id,name', 'role:id,name', 'user:id,name,email'])
            ->orderBy('document_type')
            ->orderBy('level')
            ->orderBy('id');

        if ($documentType !== null && $documentType !== '') {
            $query->where('document_type', $documentType);
        }

        return $query->get();
    }

    public function getOptions(): array
    {
        $merchantId = MerchantContext::id();

        $roles = DB::table('roles')
            ->where('guard_name', 'merchant')
            ->where(function ($q) use ($merchantId) {
                $q->where('merchant_id', $merchantId)->orWhereNull('merchant_id');
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => (string) $r->name])
            ->values()
            ->all();

        $users = User::query()
            ->where('merchant_id', $merchantId)
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn ($u) => ['id' => (int) $u->id, 'name' => (string) $u->name, 'email' => (string) $u->email])
            ->values()
            ->all();

        $branches = Branch::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($b) => ['id' => (int) $b->id, 'name' => (string) $b->name])
            ->values()
            ->all();

        return [
            'document_types' => [
                ['value' => PurchaseApprovalRule::DOC_PURCHASE_ORDER, 'label' => 'Purchase Order (PO)'],
                ['value' => PurchaseApprovalRule::DOC_PURCHASE_REQUEST, 'label' => 'Purchase Request (PR)'],
            ],
            'roles' => $roles,
            'users' => $users,
            'branches' => $branches,
        ];
    }

    public function createRule(array $data): PurchaseApprovalRule
    {
        $this->validateRuleData($data);

        $rule = PurchaseApprovalRule::create($data);

        return $rule->load(['branch:id,name', 'role:id,name', 'user:id,name,email']);
    }

    public function updateRule(int $id, array $data): PurchaseApprovalRule
    {
        $rule = PurchaseApprovalRule::query()->findOrFail($id);
        $this->validateRuleData($data);

        $rule->fill($data)->save();

        return $rule->load(['branch:id,name', 'role:id,name', 'user:id,name,email']);
    }

    public function deleteRule(int $id): void
    {
        $rule = PurchaseApprovalRule::query()->findOrFail($id);
        $rule->delete();
    }

    /**
     * Cari aturan approval aktif yang cocok dengan jenis dokumen, nominal, dan cabang.
     *
     * @return Collection<int, PurchaseApprovalRule>
     */
    public function matchingRules(string $documentType, string $amount, ?int $branchId = null): Collection
    {
        $rules = PurchaseApprovalRule::query()
            ->with(['role:id,name'])
            ->where('document_type', $documentType)
            ->where('is_active', true)
            ->where(function ($q) use ($branchId) {
                $q->whereNull('branch_id');
                if ($branchId !== null) {
                    $q->orWhere('branch_id', $branchId);
                }
            })
            ->orderBy('level')
            ->orderBy('id')
            ->get();

        return $rules->filter(function (PurchaseApprovalRule $rule) use ($amount) {
            if ($rule->min_amount !== null && bccomp($amount, (string) $rule->min_amount, 4) < 0) {
                return false;
            }
            if ($rule->max_amount !== null && bccomp($amount, (string) $rule->max_amount, 4) > 0) {
                return false;
            }

            return true;
        })->values();
    }

    /**
     * Inisialisasi langkah persetujuan saat dokumen diajukan (submit).
     * Harus dipanggil di dalam DB::transaction().
     *
     * @return array{has_rules: bool, steps: Collection<int, PurchaseApprovalStep>}
     */
    public function initiateApproval(string $documentType, int $documentId, string $amount, ?int $branchId = null): array
    {
        $rules = $this->matchingRules($documentType, $amount, $branchId);

        if ($rules->isEmpty()) {
            return ['has_rules' => false, 'steps' => collect()];
        }

        // Tandai step terbuka sebelumnya (bila ada) sebagai superseded
        PurchaseApprovalStep::query()
            ->where('approvable_type', $documentType)
            ->where('approvable_id', $documentId)
            ->whereIn('status', [PurchaseApprovalStep::STATUS_PENDING, PurchaseApprovalStep::STATUS_WAITING])
            ->update(['status' => PurchaseApprovalStep::STATUS_SUPERSEDED]);

        $nextCycle = ((int) PurchaseApprovalStep::query()
            ->where('approvable_type', $documentType)
            ->where('approvable_id', $documentId)
            ->max('cycle')) + 1;

        $created = collect();
        foreach ($rules as $index => $rule) {
            $step = PurchaseApprovalStep::create([
                'approvable_type' => $documentType,
                'approvable_id' => $documentId,
                'approval_rule_id' => $rule->id,
                'cycle' => $nextCycle,
                'level' => $rule->level,
                'label' => $rule->name,
                'role_id' => $rule->role_id,
                'role_name' => $rule->role?->name,
                'user_id' => $rule->user_id,
                'status' => $index === 0
                    ? PurchaseApprovalStep::STATUS_PENDING
                    : PurchaseApprovalStep::STATUS_WAITING,
            ]);
            $created->push($step);
        }

        return ['has_rules' => true, 'steps' => $created];
    }

    public function hasActivePendingStep(string $documentType, int $documentId): bool
    {
        return PurchaseApprovalStep::query()
            ->where('approvable_type', $documentType)
            ->where('approvable_id', $documentId)
            ->where('status', PurchaseApprovalStep::STATUS_PENDING)
            ->exists();
    }

    /**
     * Setujui step aktif saat ini.
     *
     * @return array{fully_approved: bool, step: PurchaseApprovalStep, next_step: ?PurchaseApprovalStep}
     */
    public function approveCurrentStep(string $documentType, int $documentId, ?string $notes = null): array
    {
        $steps = PurchaseApprovalStep::query()
            ->where('approvable_type', $documentType)
            ->where('approvable_id', $documentId)
            ->whereIn('status', [PurchaseApprovalStep::STATUS_PENDING, PurchaseApprovalStep::STATUS_WAITING])
            ->orderBy('cycle')
            ->orderBy('level')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $current = $steps->firstWhere('status', PurchaseApprovalStep::STATUS_PENDING);
        if (! $current) {
            throw new PurchaseRuleException('Tidak ada tahap persetujuan yang sedang menunggu untuk dokumen ini.');
        }

        $this->assertUserCanActOnStep($current);

        $current->forceFill([
            'status' => PurchaseApprovalStep::STATUS_APPROVED,
            'acted_by' => auth('merchant')->id(),
            'acted_at' => now(),
            'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
        ])->save();

        $next = $steps->first(fn (PurchaseApprovalStep $s) => $s->id !== $current->id
            && $s->cycle === $current->cycle
            && $s->status === PurchaseApprovalStep::STATUS_WAITING);

        if ($next) {
            $next->forceFill(['status' => PurchaseApprovalStep::STATUS_PENDING])->save();

            return [
                'fully_approved' => false,
                'step' => $current,
                'next_step' => $next,
            ];
        }

        return [
            'fully_approved' => true,
            'step' => $current,
            'next_step' => null,
        ];
    }

    /**
     * Tolak atau minta revisi pada step aktif (jika dokumen memakai approval matrix).
     */
    public function decideNegativeOnCurrentStep(
        string $documentType,
        int $documentId,
        string $targetStatus,
        string $reason,
    ): ?PurchaseApprovalStep {
        $steps = PurchaseApprovalStep::query()
            ->where('approvable_type', $documentType)
            ->where('approvable_id', $documentId)
            ->whereIn('status', [PurchaseApprovalStep::STATUS_PENDING, PurchaseApprovalStep::STATUS_WAITING])
            ->orderBy('cycle')
            ->orderBy('level')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $current = $steps->firstWhere('status', PurchaseApprovalStep::STATUS_PENDING);
        if (! $current) {
            throw new PurchaseRuleException('Tidak ada tahap persetujuan yang sedang menunggu untuk dokumen ini.');
        }

        $this->assertUserCanActOnStep($current);

        $current->forceFill([
            'status' => $targetStatus,
            'acted_by' => auth('merchant')->id(),
            'acted_at' => now(),
            'notes' => trim($reason),
        ])->save();

        foreach ($steps as $s) {
            if ($s->id !== $current->id && $s->status === PurchaseApprovalStep::STATUS_WAITING) {
                $s->forceFill(['status' => PurchaseApprovalStep::STATUS_SUPERSEDED])->save();
            }
        }

        return $current;
    }

    /**
     * Tandai seluruh step approval aktif (pending/waiting) sebagai superseded saat dokumen dibatalkan.
     */
    public function cancelActiveSteps(string $documentType, int $documentId): void
    {
        PurchaseApprovalStep::query()
            ->where('approvable_type', $documentType)
            ->where('approvable_id', $documentId)
            ->whereIn('status', [PurchaseApprovalStep::STATUS_PENDING, PurchaseApprovalStep::STATUS_WAITING])
            ->update(['status' => PurchaseApprovalStep::STATUS_SUPERSEDED]);
    }

    public function canUserActOnStep(PurchaseApprovalStep $step, ?User $user = null): bool
    {
        $user ??= auth('merchant')->user();
        if (! $user) {
            return false;
        }

        // Owner selalu dapat menyetujui semua level agar operasional tidak pernah terkunci.
        if (method_exists($user, 'hasRole') && $user->hasRole('owner')) {
            return true;
        }

        if ($step->user_id !== null && (int) $step->user_id === (int) $user->id) {
            return true;
        }

        if ($step->role_id !== null && $user->roles()->where('roles.id', $step->role_id)->exists()) {
            return true;
        }

        return false;
    }

    /**
     * Ringkasan langkah persetujuan untuk ditampilkan di Resource API (PO / PR Detail).
     */
    public function getDocumentApprovalSummary(string $documentType, int $documentId): array
    {
        $steps = PurchaseApprovalStep::query()
            ->with(['actor:id,name', 'assignedUser:id,name'])
            ->where('approvable_type', $documentType)
            ->where('approvable_id', $documentId)
            ->orderBy('cycle')
            ->orderBy('level')
            ->orderBy('id')
            ->get();

        $current = $steps->firstWhere('status', PurchaseApprovalStep::STATUS_PENDING);

        return [
            'approval_steps' => $steps->map(fn (PurchaseApprovalStep $s) => [
                'id' => $s->id,
                'cycle' => $s->cycle,
                'level' => $s->level,
                'label' => $s->label,
                'role_id' => $s->role_id,
                'role_name' => $s->role_name,
                'user_id' => $s->user_id,
                'user_name' => $s->assignedUser?->name,
                'status' => $s->status,
                'acted_by' => $s->acted_by,
                'acted_by_name' => $s->actor?->name,
                'acted_at' => $s->acted_at?->toISOString(),
                'notes' => $s->notes,
            ])->values()->all(),
            'current_approval_step' => $current ? [
                'id' => $current->id,
                'cycle' => $current->cycle,
                'level' => $current->level,
                'label' => $current->label,
                'role_id' => $current->role_id,
                'role_name' => $current->role_name,
                'user_id' => $current->user_id,
                'user_name' => $current->assignedUser?->name,
            ] : null,
            'can_current_user_approve' => $current ? $this->canUserActOnStep($current) : null,
        ];
    }

    private function assertUserCanActOnStep(PurchaseApprovalStep $step): void
    {
        if (! $this->canUserActOnStep($step)) {
            $target = $step->role_name
                ? "role \"{$step->role_name}\""
                : ($step->assignedUser?->name ? "user \"{$step->assignedUser->name}\"" : 'approver yang ditunjuk');

            throw new PurchaseRuleException(
                "Tahap persetujuan Level {$step->level} ({$step->label}) hanya dapat diproses oleh {$target}."
            );
        }
    }

    private function validateRuleData(array $data): void
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId !== null, 403, 'Merchant context is required.');

        if (empty($data['role_id']) && empty($data['user_id'])) {
            throw ValidationException::withMessages([
                'role_id' => 'Pilih minimal satu target approver (Role atau User spesifik).',
            ]);
        }

        if (isset($data['min_amount'], $data['max_amount'])
            && $data['min_amount'] !== null
            && $data['max_amount'] !== null
            && bccomp((string) $data['max_amount'], (string) $data['min_amount'], 2) < 0
        ) {
            throw ValidationException::withMessages([
                'max_amount' => 'Nominal maksimum harus lebih besar atau sama dengan nominal minimum.',
            ]);
        }

        if (! empty($data['branch_id'])) {
            $branchExists = Branch::query()
                ->where('merchant_id', $merchantId)
                ->where('id', $data['branch_id'])
                ->where('is_active', true)
                ->exists();
            if (! $branchExists) {
                throw ValidationException::withMessages(['branch_id' => 'Cabang tidak aktif atau tidak ditemukan.']);
            }
        }

        if (! empty($data['role_id'])) {
            $roleExists = DB::table('roles')
                ->where('id', $data['role_id'])
                ->where('guard_name', 'merchant')
                ->where(function ($q) use ($merchantId) {
                    $q->where('merchant_id', $merchantId)->orWhereNull('merchant_id');
                })
                ->exists();
            if (! $roleExists) {
                throw ValidationException::withMessages(['role_id' => 'Role tidak ditemukan pada merchant ini.']);
            }
        }

        if (! empty($data['user_id'])) {
            $userExists = User::query()
                ->where('merchant_id', $merchantId)
                ->where('id', $data['user_id'])
                ->exists();
            if (! $userExists) {
                throw ValidationException::withMessages(['user_id' => 'User tidak ditemukan pada merchant ini.']);
            }
        }
    }
}
