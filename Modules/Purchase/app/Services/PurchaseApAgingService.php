<?php

namespace Modules\Purchase\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Helpers\MerchantContext;
use Modules\Purchase\Enums\DocumentStatus;
use Modules\Purchase\Enums\PaymentMethod;
use Modules\Purchase\Enums\PaymentStatus;

/**
 * Laporan Umur Hutang Supplier (Accounts Payable Aging) & Kartu Hutang Supplier
 * (Supplier Statement of Account). Semua penjumlahan memakai BCMath skala 4.
 */
class PurchaseApAgingService
{
    public function summary(?string $asOfDate = null, ?int $supplierId = null, ?int $branchId = null): array
    {
        $merchantId = $this->requireMerchant();
        $asOf = $asOfDate ? Carbon::parse($asOfDate)->startOfDay() : Carbon::parse($this->merchantToday())->startOfDay();

        $query = DB::table('purchase_invoices as pi')
            ->join('suppliers as s', 's.id', '=', 'pi.supplier_id')
            ->where('pi.merchant_id', $merchantId)
            ->where('s.merchant_id', $merchantId)
            ->where('pi.status', DocumentStatus::Posted->value)
            ->where('pi.payment_status', '<>', PaymentStatus::Paid->value)
            ->where('pi.balance_amount', '>', 0)
            ->whereNull('pi.deleted_at');

        if ($supplierId !== null && $supplierId > 0) {
            $query->where('pi.supplier_id', $supplierId);
        }
        if ($branchId !== null && $branchId > 0) {
            $query->where('pi.branch_id', $branchId);
        }

        $invoices = $query
            ->orderBy('s.name')
            ->orderBy('pi.due_date')
            ->get([
                'pi.id',
                'pi.supplier_id',
                's.name as supplier_name',
                's.code as supplier_code',
                'pi.document_number',
                'pi.supplier_invoice_number',
                'pi.invoice_date',
                'pi.due_date',
                'pi.grand_total',
                'pi.paid_amount',
                'pi.balance_amount',
            ]);

        $totals = $this->emptyBuckets();
        $totals['invoice_count'] = 0;

        $bySupplier = [];

        foreach ($invoices as $inv) {
            $balance = bcadd((string) $inv->balance_amount, '0', 4);
            $daysOverdue = 0;
            if ($inv->due_date) {
                $due = Carbon::parse($inv->due_date)->startOfDay();
                if ($due->lt($asOf)) {
                    $daysOverdue = (int) $due->diffInDays($asOf);
                }
            }

            $bucket = match (true) {
                $daysOverdue <= 0 => 'current',
                $daysOverdue <= 30 => 'days_1_30',
                $daysOverdue <= 60 => 'days_31_60',
                $daysOverdue <= 90 => 'days_61_90',
                default => 'over_90',
            };

            $sid = (int) $inv->supplier_id;
            if (! isset($bySupplier[$sid])) {
                $bySupplier[$sid] = array_merge([
                    'supplier_id' => $sid,
                    'supplier_name' => $inv->supplier_name,
                    'supplier_code' => $inv->supplier_code,
                    'invoice_count' => 0,
                    'oldest_due_date' => null,
                ], $this->emptyBuckets());
            }

            $bySupplier[$sid][$bucket] = bcadd($bySupplier[$sid][$bucket], $balance, 4);
            $bySupplier[$sid]['total_payable'] = bcadd($bySupplier[$sid]['total_payable'], $balance, 4);
            if ($daysOverdue > 0) {
                $bySupplier[$sid]['overdue_total'] = bcadd($bySupplier[$sid]['overdue_total'], $balance, 4);
            }
            $bySupplier[$sid]['invoice_count']++;
            if ($inv->due_date && ($bySupplier[$sid]['oldest_due_date'] === null || $inv->due_date < $bySupplier[$sid]['oldest_due_date'])) {
                $bySupplier[$sid]['oldest_due_date'] = $inv->due_date;
            }

            $totals[$bucket] = bcadd($totals[$bucket], $balance, 4);
            $totals['total_payable'] = bcadd($totals['total_payable'], $balance, 4);
            if ($daysOverdue > 0) {
                $totals['overdue_total'] = bcadd($totals['overdue_total'], $balance, 4);
            }
            $totals['invoice_count']++;
        }

        $suppliers = array_values($bySupplier);
        usort($suppliers, fn (array $a, array $b) => bccomp($b['total_payable'], $a['total_payable'], 4));

        $totals['supplier_count'] = count($suppliers);

        return [
            'as_of_date' => $asOf->toDateString(),
            'totals' => $totals,
            'suppliers' => $suppliers,
        ];
    }

    public function supplierStatement(int $supplierId, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $merchantId = $this->requireMerchant();

        $supplier = DB::table('suppliers')
            ->where('merchant_id', $merchantId)
            ->where('id', $supplierId)
            ->first(['id', 'name', 'code', 'phone', 'email', 'payment_term_days']);

        abort_unless($supplier, 404, 'Supplier tidak ditemukan.');

        $openingBalance = '0.0000';
        if ($dateFrom) {
            $priorInvoiced = (string) (DB::table('purchase_invoices')
                ->where('merchant_id', $merchantId)
                ->where('supplier_id', $supplierId)
                ->where('status', DocumentStatus::Posted->value)
                ->whereNull('deleted_at')
                ->whereDate('invoice_date', '<', $dateFrom)
                ->sum('grand_total') ?? '0');

            $priorPaid = (string) (DB::table('purchase_payments')
                ->where('merchant_id', $merchantId)
                ->where('supplier_id', $supplierId)
                ->where('status', DocumentStatus::Posted->value)
                ->whereDate('payment_date', '<', $dateFrom)
                ->sum('amount') ?? '0');

            $openingBalance = bcsub(bcadd($priorInvoiced, '0', 4), bcadd($priorPaid, '0', 4), 4);
        }

        $invoicesQuery = DB::table('purchase_invoices')
            ->where('merchant_id', $merchantId)
            ->where('supplier_id', $supplierId)
            ->where('status', DocumentStatus::Posted->value)
            ->whereNull('deleted_at');

        $paymentsQuery = DB::table('purchase_payments')
            ->where('merchant_id', $merchantId)
            ->where('supplier_id', $supplierId)
            ->where('status', DocumentStatus::Posted->value);

        if ($dateFrom) {
            $invoicesQuery->whereDate('invoice_date', '>=', $dateFrom);
            $paymentsQuery->whereDate('payment_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $invoicesQuery->whereDate('invoice_date', '<=', $dateTo);
            $paymentsQuery->whereDate('payment_date', '<=', $dateTo);
        }

        $invoices = $invoicesQuery->get([
            'id', 'document_number', 'supplier_invoice_number', 'invoice_date', 'due_date', 'grand_total', 'notes', 'created_at',
        ]);

        $payments = $paymentsQuery->get([
            'id', 'document_number', 'payment_date', 'payment_method', 'reference_number', 'amount', 'notes', 'created_at',
        ]);

        $rawEntries = [];
        foreach ($invoices as $inv) {
            $rawEntries[] = [
                'date' => (string) $inv->invoice_date,
                'sort_order' => 1,
                'id' => (int) $inv->id,
                'type' => 'invoice',
                'document_number' => $inv->document_number,
                'reference' => $inv->supplier_invoice_number,
                'due_date' => $inv->due_date,
                'description' => 'Faktur Pembelian' . ($inv->supplier_invoice_number ? " ({$inv->supplier_invoice_number})" : ''),
                'debit' => '0.0000',
                'credit' => bcadd((string) $inv->grand_total, '0', 4),
            ];
        }

        foreach ($payments as $pay) {
            $method = PaymentMethod::tryFrom((string) $pay->payment_method);
            $label = $method ? $method->label() : ucfirst((string) $pay->payment_method);
            $rawEntries[] = [
                'date' => (string) $pay->payment_date,
                'sort_order' => 2,
                'id' => (int) $pay->id,
                'type' => $method === PaymentMethod::DebitNote ? 'debit_note' : 'payment',
                'document_number' => $pay->document_number,
                'reference' => $pay->reference_number,
                'due_date' => null,
                'description' => ($method === PaymentMethod::DebitNote ? 'Potong Retur (Debit Note)' : "Pembayaran ({$label})")
                    . ($pay->reference_number ? " · Ref {$pay->reference_number}" : ''),
                'debit' => bcadd((string) $pay->amount, '0', 4),
                'credit' => '0.0000',
            ];
        }

        usort($rawEntries, static function (array $a, array $b): int {
            return [$a['date'], $a['sort_order'], $a['id']] <=> [$b['date'], $b['sort_order'], $b['id']];
        });

        $running = $openingBalance;
        $totalInvoiced = '0.0000';
        $totalPaid = '0.0000';
        $entries = [];

        foreach ($rawEntries as $row) {
            $running = bcsub(bcadd($running, $row['credit'], 4), $row['debit'], 4);
            $totalInvoiced = bcadd($totalInvoiced, $row['credit'], 4);
            $totalPaid = bcadd($totalPaid, $row['debit'], 4);
            unset($row['sort_order']);
            $row['running_balance'] = $running;
            $entries[] = $row;
        }

        return [
            'supplier' => [
                'id' => (int) $supplier->id,
                'name' => $supplier->name,
                'code' => $supplier->code,
                'phone' => $supplier->phone,
                'email' => $supplier->email,
                'payment_term_days' => $supplier->payment_term_days,
            ],
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'opening_balance' => $openingBalance,
            'total_invoiced' => $totalInvoiced,
            'total_paid' => $totalPaid,
            'closing_balance' => $running,
            'entries' => $entries,
        ];
    }

    private function emptyBuckets(): array
    {
        return [
            'current' => '0.0000',
            'days_1_30' => '0.0000',
            'days_31_60' => '0.0000',
            'days_61_90' => '0.0000',
            'over_90' => '0.0000',
            'overdue_total' => '0.0000',
            'total_payable' => '0.0000',
        ];
    }

    private function requireMerchant(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return (int) $merchantId;
    }

    private function merchantToday(): string
    {
        $merchant = MerchantContext::get();
        $timezone = data_get($merchant?->metadata ?? [], 'timezone')
            ?: ($merchant?->timezone ?? null)
            ?: config('app.timezone', 'Asia/Jakarta');

        return now($timezone)->toDateString();
    }
}
