<?php

namespace Modules\Purchase\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Core\Helpers\MerchantContext;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Mengelola lampiran bukti transaksi pembelian (Surat Jalan, Faktur Supplier, Bukti Transfer).
 * File disimpan di disk privat (`local`) dan seluruh akses diproteksi oleh MerchantContext.
 */
class PurchaseAttachmentService
{
    /** @var array<string, string> */
    public const DOCUMENT_TABLES = [
        'purchase_order' => 'purchase_orders',
        'goods_receipt' => 'goods_receipts',
        'purchase_invoice' => 'purchase_invoices',
        'purchase_payment' => 'purchase_payments',
        'purchase_return' => 'purchase_returns',
    ];

    private const DISK = 'local';

    public function list(string $documentType, int $documentId): Collection
    {
        $merchantId = $this->requireMerchant();
        $this->assertDocumentBelongsToMerchant($documentType, $documentId, $merchantId);

        return DB::table('purchase_attachments')
            ->where('merchant_id', $merchantId)
            ->where('document_type', $documentType)
            ->where('document_id', $documentId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get([
                'id',
                'document_type',
                'document_id',
                'label',
                'original_name',
                'mime_type',
                'size_bytes',
                'uploaded_by',
                'created_at',
            ]);
    }

    public function upload(string $documentType, int $documentId, UploadedFile $file, ?string $label = null): object
    {
        $merchantId = $this->requireMerchant();
        $this->assertDocumentBelongsToMerchant($documentType, $documentId, $merchantId);

        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $directory = "purchase-attachments/merchant-{$merchantId}/{$documentType}/{$documentId}";
        $storedName = Str::uuid()->toString() . '.' . $extension;
        $path = $file->storeAs($directory, $storedName, self::DISK);

        if (! $path) {
            throw new PurchaseRuleException('Gagal menyimpan file lampiran.');
        }

        $id = DB::table('purchase_attachments')->insertGetId([
            'merchant_id' => $merchantId,
            'document_type' => $documentType,
            'document_id' => $documentId,
            'label' => $label ? trim($label) : null,
            'original_name' => $file->getClientOriginalName(),
            'disk' => self::DISK,
            'path' => $path,
            'mime_type' => $file->getClientMimeType() ?: 'application/octet-stream',
            'size_bytes' => (int) $file->getSize(),
            'uploaded_by' => auth('merchant')->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('purchase_attachments')
            ->where('id', $id)
            ->first([
                'id',
                'document_type',
                'document_id',
                'label',
                'original_name',
                'mime_type',
                'size_bytes',
                'uploaded_by',
                'created_at',
            ]);
    }

    public function download(int $attachmentId): StreamedResponse
    {
        $merchantId = $this->requireMerchant();

        $attachment = DB::table('purchase_attachments')
            ->where('merchant_id', $merchantId)
            ->where('id', $attachmentId)
            ->first();

        abort_unless($attachment, 404, 'Lampiran tidak ditemukan.');
        abort_unless(Storage::disk($attachment->disk)->exists($attachment->path), 404, 'File lampiran tidak ditemukan di penyimpanan.');

        return Storage::disk($attachment->disk)->download(
            $attachment->path,
            $attachment->original_name,
            ['Content-Type' => $attachment->mime_type]
        );
    }

    public function delete(int $attachmentId): void
    {
        $merchantId = $this->requireMerchant();

        $attachment = DB::table('purchase_attachments')
            ->where('merchant_id', $merchantId)
            ->where('id', $attachmentId)
            ->first();

        abort_unless($attachment, 404, 'Lampiran tidak ditemukan.');

        if (Storage::disk($attachment->disk)->exists($attachment->path)) {
            Storage::disk($attachment->disk)->delete($attachment->path);
        }

        DB::table('purchase_attachments')
            ->where('merchant_id', $merchantId)
            ->where('id', $attachmentId)
            ->delete();
    }

    private function assertDocumentBelongsToMerchant(string $documentType, int $documentId, int $merchantId): void
    {
        $table = self::DOCUMENT_TABLES[$documentType] ?? null;
        if (! $table) {
            throw new PurchaseRuleException('Jenis dokumen lampiran tidak valid.');
        }

        $query = DB::table($table)
            ->where('merchant_id', $merchantId)
            ->where('id', $documentId);

        if ($table !== 'purchase_payments') {
            $query->whereNull('deleted_at');
        }

        abort_unless($query->exists(), 404, 'Dokumen pembelian tidak ditemukan.');
    }

    private function requireMerchant(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return (int) $merchantId;
    }
}
