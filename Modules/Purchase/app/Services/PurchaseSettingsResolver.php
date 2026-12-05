<?php

namespace Modules\Purchase\Services;

use Modules\Core\Helpers\MerchantContext;
use Modules\Purchase\Support\Numeric;
use Modules\Purchase\Support\PurchaseSettings;

/**
 * Titik TUNGGAL pembacaan setting merchant untuk module Purchase.
 *
 * Setting disimpan di metadata merchant (MerchantContext::get()->metadata, JSON bersarang),
 * sama seperti 'inventory.allow_negative_stock' pada StockService. Key (notasi titik):
 *   purchase.default_tax_rate   persen, default 11
 *   purchase.tax_in_cost        true = pajak ikut HPP (non-PKP), default false
 *   purchase.prices_include_tax true = harga satuan inklusif pajak, default false
 *   purchase.request_enabled    true = fitur Purchase Request aktif, default false
 *   purchase.separate_approver  true = penyetuju PR/PO tidak boleh pembuatnya, default false
 * Key yang belum diatur memakai DEFAULTS di bawah.
 *
 * Catatan: MerchantContext ber-cache (+- 1 jam). Perubahan setting baru terbaca setelah cache
 * merchant diperbarui; pastikan proses menyimpan setting membersihkan cache tersebut.
 *
 * Tidak ada cache di properti service ini: ia hidup lintas request (mis. Octane) dan cache di
 * sini akan bocor antar merchant.
 */
class PurchaseSettingsResolver
{
    /** Key setting => nilai default bila merchant belum mengatur. */
    public const PR_PRODUCT_SCOPES = ['all', 'branch_soft', 'branch_strict', 'warehouse_type'];

    private const DEFAULTS = [
        'purchase.default_tax_rate' => '11',
        'purchase.tax_in_cost' => false,
        'purchase.prices_include_tax' => false,
        'purchase.request_enabled' => false,
        'purchase.separate_approver' => false,
        'purchase.require_po' => false,
        'purchase.price_variance_tolerance_percent' => '5',
        'purchase.block_invoice_on_variance_exceeded' => false,
        'purchase.pr_product_scope' => 'branch_soft',
    ];

    public function get(): PurchaseSettings
    {
        $rawScope = (string) $this->read('purchase.pr_product_scope');
        $prProductScope = in_array($rawScope, self::PR_PRODUCT_SCOPES, true)
            ? $rawScope
            : self::DEFAULTS['purchase.pr_product_scope'];

        return new PurchaseSettings(
            defaultTaxRate: Numeric::string($this->read('purchase.default_tax_rate'), self::DEFAULTS['purchase.default_tax_rate']),
            taxInCost: $this->bool($this->read('purchase.tax_in_cost')),
            pricesIncludeTax: $this->bool($this->read('purchase.prices_include_tax')),
            requestEnabled: $this->bool($this->read('purchase.request_enabled')),
            separateApprover: $this->bool($this->read('purchase.separate_approver')),
            requirePo: $this->bool($this->read('purchase.require_po')),
            priceVarianceTolerancePercent: Numeric::string(
                $this->read('purchase.price_variance_tolerance_percent'),
                self::DEFAULTS['purchase.price_variance_tolerance_percent']
            ),
            blockInvoiceOnVarianceExceeded: $this->bool($this->read('purchase.block_invoice_on_variance_exceeded')),
            prProductScope: $prProductScope,
        );
    }

    private function read(string $key): mixed
    {
        return $this->value($key) ?? self::DEFAULTS[$key];
    }

    /** Nilai setting merchant aktif (notasi titik), atau null bila belum diatur. */
    protected function value(string $key): mixed
    {
        return data_get(MerchantContext::get()?->metadata ?? [], $key);
    }

    /** "false"/"0"/"off" dari JSON dibaca sebagai false (cast (bool) biasa menganggap "false" = true). */
    private function bool(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}