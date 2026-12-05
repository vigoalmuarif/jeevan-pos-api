<?php

namespace Modules\Purchase\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Purchase\Exceptions\PurchaseRuleException;

/**
 * Buku besar saldo kredit / deposit & uang muka (DP) supplier (GAP-PURCHASE-03).
 *
 * Semua mutasi berjalan dalam DB::transaction() dengan lockForUpdate() pada baris
 * supplier_credit_balances agar saldo tidak pernah negatif atau race-condition.
 */
class SupplierCreditService
{
    public function getBalance(int $supplierId): string
    {
        $merchantId = $this->requireMerchant();

        $balance = DB::table('supplier_credit_balances')
            ->where('merchant_id', $merchantId)
            ->where('supplier_id', $supplierId)
            ->value('balance');

        return bcadd((string) ($balance ?? '0'), '0', 4);
    }

    public function listBalances(): Collection
    {
        $merchantId = $this->requireMerchant();

        return DB::table('supplier_credit_balances as scb')
            ->join('suppliers as s', 's.id', '=', 'scb.supplier_id')
            ->where('scb.merchant_id', $merchantId)
            ->where('s.merchant_id', $merchantId)
            ->orderByDesc('scb.balance')
            ->orderBy('s.name')
            ->get([
                'scb.supplier_id',
                's.name as supplier_name',
                's.code as supplier_code',
                'scb.balance',
                'scb.last_mutated_at',
            ]);
    }

    public function getSupplierDetail(int $supplierId, int $limit = 50): array
    {
        $merchantId = $this->requireMerchant();

        $supplier = DB::table('suppliers')
            ->where('merchant_id', $merchantId)
            ->where('id', $supplierId)
            ->first(['id', 'name', 'code']);

        abort_unless($supplier, 404, 'Supplier tidak ditemukan.');

        $mutations = DB::table('supplier_credit_mutations')
            ->where('merchant_id', $merchantId)
            ->where('supplier_id', $supplierId)
            ->orderByDesc('mutated_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get([
                'id',
                'mutation_type',
                'amount',
                'balance_before',
                'balance_after',
                'reference_type',
                'reference_id',
                'reference_number',
                'payment_method',
                'notes',
                'mutated_at',
                'created_at',
            ]);

        return [
            'supplier' => [
                'id' => (int) $supplier->id,
                'name' => $supplier->name,
                'code' => $supplier->code,
            ],
            'balance' => $this->getBalance($supplierId),
            'mutations' => $mutations,
        ];
    }

    /** Catat uang muka (DP) / top-up deposit baru ke supplier. */
    public function recordDownPayment(int $supplierId, array $data): object
    {
        $merchantId = $this->requireMerchant();

        $exists = DB::table('suppliers')
            ->where('merchant_id', $merchantId)
            ->where('id', $supplierId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw new PurchaseRuleException('Supplier tidak aktif atau tidak ditemukan.');
        }

        $amount = bcadd((string) $data['amount'], '0', 4);
        if (bccomp($amount, '0', 4) <= 0) {
            throw new PurchaseRuleException('Nominal uang muka/deposit harus lebih besar dari 0.');
        }

        return DB::transaction(function () use ($supplierId, $amount, $data) {
            $refNo = ! empty($data['reference_number'])
                ? (string) $data['reference_number']
                : 'DP-' . now()->format('Ymd-His');

            return $this->recordMutation(
                supplierId: $supplierId,
                amount: $amount,
                mutationType: 'down_payment',
                referenceType: 'supplier_down_payment',
                referenceId: null,
                referenceNumber: $refNo,
                paymentMethod: (string) ($data['payment_method'] ?? 'transfer'),
                notes: $data['notes'] ?? 'Uang muka / deposit supplier',
                mutatedAt: $data['payment_date'] ?? now(),
            );
        });
    }

    /**
     * Satu-satunya jalur tulis untuk saldo kredit supplier dan ledger mutasinya.
     * WAJIB dipanggil di dalam DB::transaction().
     */
    public function recordMutation(
        int $supplierId,
        string $amount,
        string $mutationType,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $referenceNumber = null,
        ?string $paymentMethod = null,
        ?string $notes = null,
        mixed $mutatedAt = null,
    ): object {
        $merchantId = $this->requireMerchant();

        if (DB::transactionLevel() === 0) {
            throw new LogicException('SupplierCreditService::recordMutation() harus dijalankan di dalam DB::transaction().');
        }

        $delta = bcadd($amount, '0', 4);
        if (bccomp($delta, '0', 4) === 0) {
            throw new PurchaseRuleException('Nominal mutasi saldo kredit supplier tidak boleh nol.');
        }

        DB::table('supplier_credit_balances')->insertOrIgnore([
            'merchant_id' => $merchantId,
            'supplier_id' => $supplierId,
            'balance' => '0.0000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $row = DB::table('supplier_credit_balances')
            ->where('merchant_id', $merchantId)
            ->where('supplier_id', $supplierId)
            ->lockForUpdate()
            ->first();

        $before = bcadd((string) $row->balance, '0', 4);
        $after = bcadd($before, $delta, 4);

        if (bccomp($after, '0', 4) < 0) {
            throw new PurchaseRuleException(
                'Saldo kredit/deposit supplier tidak mencukupi. Batalkan pembayaran yang memakai saldo kredit terlebih dahulu atau kurangi nominal.'
            );
        }

        $effectiveAt = $mutatedAt ? \Illuminate\Support\Carbon::parse($mutatedAt) : now();

        DB::table('supplier_credit_balances')
            ->where('id', $row->id)
            ->update([
                'balance' => $after,
                'last_mutated_at' => $effectiveAt,
                'updated_at' => now(),
            ]);

        $mutationId = DB::table('supplier_credit_mutations')->insertGetId([
            'merchant_id' => $merchantId,
            'supplier_id' => $supplierId,
            'mutation_type' => $mutationType,
            'amount' => $delta,
            'balance_before' => $before,
            'balance_after' => $after,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reference_number' => $referenceNumber,
            'payment_method' => $paymentMethod,
            'notes' => $notes,
            'mutated_at' => $effectiveAt,
            'created_by' => auth('merchant')->id(),
            'created_at' => now(),
        ]);

        return (object) [
            'id' => $mutationId,
            'supplier_id' => $supplierId,
            'amount' => $delta,
            'balance_before' => $before,
            'balance_after' => $after,
        ];
    }

    private function requireMerchant(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return (int) $merchantId;
    }
}
