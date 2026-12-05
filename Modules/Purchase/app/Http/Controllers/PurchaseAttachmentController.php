<?php

namespace Modules\Purchase\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Core\Abstracts\BaseController;
use Modules\Purchase\Services\PurchaseAttachmentService;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PurchaseAttachmentController extends BaseController
{
    public function __construct(private readonly PurchaseAttachmentService $attachments) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'document_type' => ['required', Rule::in(array_keys(PurchaseAttachmentService::DOCUMENT_TABLES))],
            'document_id' => ['required', 'integer', 'min:1'],
        ]);

        return $this->success(
            $this->attachments->list($validated['document_type'], (int) $validated['document_id'])
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'document_type' => ['required', Rule::in(array_keys(PurchaseAttachmentService::DOCUMENT_TABLES))],
            'document_id' => ['required', 'integer', 'min:1'],
            'label' => ['nullable', 'string', 'max:120'],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $record = $this->attachments->upload(
            $validated['document_type'],
            (int) $validated['document_id'],
            $request->file('file'),
            $validated['label'] ?? null,
        );

        return $this->created($record, 'Lampiran berhasil diunggah.');
    }

    public function download(int $id): StreamedResponse
    {
        return $this->attachments->download($id);
    }

    public function destroy(int $id): JsonResponse
    {
        $this->attachments->delete($id);

        return $this->noContent();
    }
}
