<?php

use Illuminate\Support\Facades\Route;
use Modules\Purchase\Http\Controllers\GoodsReceiptController;
use Modules\Purchase\Http\Controllers\PurchaseAnalyticsController;
use Modules\Purchase\Http\Controllers\PurchaseApAgingController;
use Modules\Purchase\Http\Controllers\PurchaseApprovalRuleController;
use Modules\Purchase\Http\Controllers\PurchaseAttachmentController;
use Modules\Purchase\Http\Controllers\PurchaseInvoiceController;
use Modules\Purchase\Http\Controllers\PurchaseOrderController;
use Modules\Purchase\Http\Controllers\PurchasePaymentController;
use Modules\Purchase\Http\Controllers\PurchaseReturnController;
use Modules\Purchase\Http\Controllers\PurchaseSettingsController;
use Modules\Purchase\Http\Controllers\SupplierCatalogController;
use Modules\Purchase\Http\Controllers\SupplierCreditController;

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
    'module:purchase',
])->prefix('goods-receipts')->name('goods-receipts.')->group(function () {
    Route::get('/options', [GoodsReceiptController::class, 'options'])
        ->middleware('role_or_permission:owner|purchase.receipt.view|purchase.receipt.create|purchase.receipt.update');
    Route::get('/product-units', [GoodsReceiptController::class, 'productUnits'])
        ->middleware('role_or_permission:owner|purchase.receipt.view|purchase.receipt.create|purchase.receipt.update|purchase.order.view|purchase.order.create|purchase.order.update');
    Route::get('/', [GoodsReceiptController::class, 'index'])
        ->middleware('role_or_permission:owner|purchase.receipt.view');
    Route::post('/', [GoodsReceiptController::class, 'store'])
        ->middleware('role_or_permission:owner|purchase.receipt.create');
    Route::get('/{goodsReceipt}', [GoodsReceiptController::class, 'show'])
        ->whereNumber('goodsReceipt')
        ->middleware('role_or_permission:owner|purchase.receipt.view');
    Route::patch('/{goodsReceipt}', [GoodsReceiptController::class, 'update'])
        ->whereNumber('goodsReceipt')
        ->middleware('role_or_permission:owner|purchase.receipt.update');
    Route::delete('/{goodsReceipt}', [GoodsReceiptController::class, 'destroy'])
        ->whereNumber('goodsReceipt')
        ->middleware('role_or_permission:owner|purchase.receipt.delete');
    Route::post('/{goodsReceipt}/post', [GoodsReceiptController::class, 'post'])
        ->whereNumber('goodsReceipt')
        ->middleware('role_or_permission:owner|purchase.receipt.post');
    Route::post('/{goodsReceipt}/void', [GoodsReceiptController::class, 'void'])
        ->whereNumber('goodsReceipt')
        ->middleware('role_or_permission:owner|purchase.receipt.void');
    Route::get('/{goodsReceipt}/pdf', [GoodsReceiptController::class, 'pdf'])
        ->whereNumber('goodsReceipt')
        ->middleware('role_or_permission:owner|purchase.receipt.view');
});



/*
 * Rute faktur pembelian. Muat file ini DI DALAM grup rute terproteksi yang sudah Anda punya
 * (auth guard merchant + ResolveMerchantContext), mis. di Routes/api.php module Purchase:
 *
 *     Route::middleware([...middleware terproteksi Anda...])->group(function () {
 *         require __DIR__.'/purchase_invoices.php';
 *     });
 *
 * Izin memakai pola middleware role_or_permission yang juga digunakan route modul Purchase lain,
 * dengan role owner sebagai akses penuh dan permission spesifik untuk tiap aksi.
 */
Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
    'module:purchase',
])->prefix('purchase')->group(function () {
    // Purchase Orders
    Route::get('orders/options', [PurchaseOrderController::class, 'options'])
        ->middleware('role_or_permission:owner|purchase.order.view|purchase.order.create|purchase.order.update');
    Route::get('orders/receivable', [PurchaseOrderController::class, 'receivable'])
        ->middleware('role_or_permission:owner|purchase.order.view|purchase.receipt.create');
    Route::get('orders', [PurchaseOrderController::class, 'index'])
        ->middleware('role_or_permission:owner|purchase.order.view');
    Route::post('orders', [PurchaseOrderController::class, 'store'])
        ->middleware('role_or_permission:owner|purchase.order.create');
    Route::get('orders/{id}', [PurchaseOrderController::class, 'show'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.order.view');
    Route::put('orders/{id}', [PurchaseOrderController::class, 'update'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.order.update');
    Route::delete('orders/{id}', [PurchaseOrderController::class, 'destroy'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.order.delete');
    Route::post('orders/{id}/submit', [PurchaseOrderController::class, 'submit'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.order.create|purchase.order.update|purchase.order.approve');
    Route::post('orders/{id}/approve', [PurchaseOrderController::class, 'approve'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.order.approve');
    Route::post('orders/{id}/reject', [PurchaseOrderController::class, 'reject'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.order.approve');
    Route::post('orders/{id}/request-revision', [PurchaseOrderController::class, 'requestRevision'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.order.approve');
    Route::post('orders/{id}/cancel', [PurchaseOrderController::class, 'cancel'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.order.cancel');
    Route::post('orders/{id}/close', [PurchaseOrderController::class, 'close'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.order.close');
    Route::get('orders/{id}/pdf', [PurchaseOrderController::class, 'pdf'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.order.view');

    // Didaftarkan lebih dulu agar tidak tertangkap oleh invoices/{id}.
    Route::get('goods-receipts/invoiceable', [PurchaseInvoiceController::class, 'invoiceable'])
        ->middleware('role_or_permission:owner|purchase.invoice.create');

    Route::get('invoices', [PurchaseInvoiceController::class, 'index'])
        ->middleware('role_or_permission:owner|purchase.invoice.view');
    Route::post('invoices', [PurchaseInvoiceController::class, 'store'])
        ->middleware('role_or_permission:owner|purchase.invoice.create');

    Route::get('invoices/{id}', [PurchaseInvoiceController::class, 'show'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.invoice.view');
    Route::put('invoices/{id}', [PurchaseInvoiceController::class, 'update'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.invoice.update');
    Route::delete('invoices/{id}', [PurchaseInvoiceController::class, 'destroy'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.invoice.delete');

    Route::post('invoices/{id}/post', [PurchaseInvoiceController::class, 'post'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.invoice.post');
    Route::post('invoices/{id}/void', [PurchaseInvoiceController::class, 'void'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.invoice.void');
    Route::get('invoices/{id}/pdf', [PurchaseInvoiceController::class, 'pdf'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.invoice.view');



    // Didaftarkan lebih dulu agar tidak tertangkap oleh payments/{id}.
    Route::get('payments/payable-invoices', [PurchasePaymentController::class, 'payableInvoices'])
        ->middleware('role_or_permission:owner|purchase.payment.create');

    Route::get('payments', [PurchasePaymentController::class, 'index'])
        ->middleware('role_or_permission:owner|purchase.payment.view');
    Route::post('payments', [PurchasePaymentController::class, 'store'])
        ->middleware('role_or_permission:owner|purchase.payment.create');

    Route::get('payments/{id}', [PurchasePaymentController::class, 'show'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.payment.view');
    Route::post('payments/{id}/void', [PurchasePaymentController::class, 'void'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.payment.void');
    Route::get('payments/{id}/pdf', [PurchasePaymentController::class, 'pdf'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.payment.view');

    // Purchase Returns (DEC-10)
    Route::get('returns/returnable-receipts', [PurchaseReturnController::class, 'returnableReceipts'])
        ->middleware('role_or_permission:owner|purchase.return.create');
    Route::get('returns/returnable-items/{receiptId}', [PurchaseReturnController::class, 'returnableItems'])
        ->whereNumber('receiptId')
        ->middleware('role_or_permission:owner|purchase.return.create');
    Route::get('returns', [PurchaseReturnController::class, 'index'])
        ->middleware('role_or_permission:owner|purchase.return.view');
    Route::post('returns', [PurchaseReturnController::class, 'store'])
        ->middleware('role_or_permission:owner|purchase.return.create');
    Route::get('returns/{id}', [PurchaseReturnController::class, 'show'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.return.view');
    Route::put('returns/{id}', [PurchaseReturnController::class, 'update'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.return.update');
    Route::delete('returns/{id}', [PurchaseReturnController::class, 'destroy'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.return.delete');
    Route::post('returns/{id}/post', [PurchaseReturnController::class, 'post'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.return.post');
    Route::post('returns/{id}/void', [PurchaseReturnController::class, 'void'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.return.void');
    Route::get('returns/{id}/pdf', [PurchaseReturnController::class, 'pdf'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.return.view');

    // Supplier Product Catalog (Purchasing Info Record)
    Route::get('suppliers/{supplierId}/catalog', [SupplierCatalogController::class, 'index'])
        ->whereNumber('supplierId')
        ->middleware('role_or_permission:owner|purchase.order.view|purchase.order.create|purchase.receipt.view');
    Route::put('suppliers/{supplierId}/catalog', [SupplierCatalogController::class, 'upsert'])
        ->whereNumber('supplierId')
        ->middleware('role_or_permission:owner|purchase.order.create|purchase.order.update');
    Route::delete('suppliers/{supplierId}/catalog/{productId}', [SupplierCatalogController::class, 'destroy'])
        ->whereNumber(['supplierId', 'productId'])
        ->middleware('role_or_permission:owner|purchase.order.update');

    // Accounts Payable Aging & Supplier Statement
    Route::get('ap-aging', [PurchaseApAgingController::class, 'summary'])
        ->middleware('role_or_permission:owner|purchase.invoice.view|purchase.payment.view');
    Route::get('ap-aging/suppliers/{supplierId}/statement', [PurchaseApAgingController::class, 'supplierStatement'])
        ->whereNumber('supplierId')
        ->middleware('role_or_permission:owner|purchase.invoice.view|purchase.payment.view');

    // Supplier Credit Balance / Deposit & Down Payment (GAP-PURCHASE-03)
    Route::get('supplier-credits', [SupplierCreditController::class, 'index'])
        ->middleware('role_or_permission:owner|purchase.payment.view|purchase.payment.create');
    Route::get('supplier-credits/{supplierId}', [SupplierCreditController::class, 'show'])
        ->whereNumber('supplierId')
        ->middleware('role_or_permission:owner|purchase.payment.view|purchase.payment.create');
    Route::post('supplier-credits/{supplierId}/down-payments', [SupplierCreditController::class, 'storeDownPayment'])
        ->whereNumber('supplierId')
        ->middleware('role_or_permission:owner|purchase.payment.create');

    // Document Attachments (Surat Jalan, Faktur Supplier, Bukti Transfer)
    Route::get('attachments', [PurchaseAttachmentController::class, 'index'])
        ->middleware('role_or_permission:owner|purchase.order.view|purchase.receipt.view|purchase.invoice.view|purchase.payment.view|purchase.return.view');
    Route::post('attachments', [PurchaseAttachmentController::class, 'store'])
        ->middleware('role_or_permission:owner|purchase.order.update|purchase.receipt.update|purchase.invoice.update|purchase.payment.create|purchase.return.update');
    Route::get('attachments/{id}/download', [PurchaseAttachmentController::class, 'download'])
        ->whereNumber('id')
        ->middleware('role_or_permission:owner|purchase.order.view|purchase.receipt.view|purchase.invoice.view|purchase.payment.view|purchase.return.view');
    Route::delete('attachments/{id}', [PurchaseAttachmentController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('role_or_permission:owner|purchase.order.update|purchase.receipt.update|purchase.invoice.update|purchase.payment.void|purchase.return.update');

    // Purchase Settings (Policy, 3-Way Matching, Print PDF)
    Route::get('settings', [PurchaseSettingsController::class, 'show'])
        ->middleware('role_or_permission:owner|purchase.order.view|purchase.order.approve|purchase.invoice.view');
    Route::put('settings', [PurchaseSettingsController::class, 'update'])
        ->middleware('role_or_permission:owner|purchase.order.approve');

    // Purchase Analytics & Vendor Performance Scorecard (Tahap 5A)
    Route::get('analytics/overview', [PurchaseAnalyticsController::class, 'overview'])
        ->middleware('role_or_permission:owner|purchase.order.view|purchase.invoice.view');

    // Multi-Level Approval Matrix Rules (Tahap 5B)
    Route::get('approval-rules/options', [PurchaseApprovalRuleController::class, 'options'])
        ->middleware('role_or_permission:owner|purchase.order.view|purchase.order.approve');
    Route::get('approval-rules', [PurchaseApprovalRuleController::class, 'index'])
        ->middleware('role_or_permission:owner|purchase.order.view|purchase.order.approve');
    Route::post('approval-rules', [PurchaseApprovalRuleController::class, 'store'])
        ->middleware('role_or_permission:owner|purchase.order.approve');
    Route::put('approval-rules/{id}', [PurchaseApprovalRuleController::class, 'update'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.order.approve');
    Route::delete('approval-rules/{id}', [PurchaseApprovalRuleController::class, 'destroy'])
        ->whereNumber('id')->middleware('role_or_permission:owner|purchase.order.approve');
});
