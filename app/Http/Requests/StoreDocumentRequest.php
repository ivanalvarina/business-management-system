<?php

namespace App\Http\Requests;

use App\Models\ReceivingReceipt;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreDocumentRequest extends FormRequest
{
    /**
     * Receiving receipts hold proof of delivery: at most this many files, each up to 5 MB.
     */
    public const RECEIVING_RECEIPT_MAX_FILES = 2;

    public const RECEIVING_RECEIPT_MAX_KILOBYTES = 5120;

    public const ALLOWED_MIMES = 'mimes:pdf,doc,docx,xls,xlsx,csv,txt,jpg,jpeg,png';

    public function authorize(): bool
    {
        return $this->user()?->can('documents.upload') ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'documentable_type' => ['required', 'string'],
            'documentable_id' => ['required', 'integer'],
            'document_type' => ['required', 'string', 'max:100'],
            'expiration_date' => ['nullable', 'date'],
            'file' => [
                'required',
                'file',
                'max:'.($this->isForReceivingReceipt() ? self::RECEIVING_RECEIPT_MAX_KILOBYTES : 10240),
                self::ALLOWED_MIMES,
            ],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->isForReceivingReceipt() || $validator->errors()->isNotEmpty()) {
                    return;
                }

                $receipt = ReceivingReceipt::query()->withCount('documents')->find($this->integer('documentable_id'));

                if ($receipt === null) {
                    return;
                }

                if ($receipt->status === ReceivingReceipt::STATUS_CANCELLED) {
                    $validator->errors()->add('file', __('A cancelled receiving receipt cannot get new attachments.'));
                } elseif ($receipt->documents_count >= self::RECEIVING_RECEIPT_MAX_FILES) {
                    // shortcut: two uploads at the same moment can both pass this count; lock the receipt row if that happens.
                    $validator->errors()->add('file', __('This receiving receipt already has :max attachments. Delete one first.', [
                        'max' => self::RECEIVING_RECEIPT_MAX_FILES,
                    ]));
                }
            },
        ];
    }

    private function isForReceivingReceipt(): bool
    {
        return $this->input('documentable_type') === 'receiving_receipt';
    }
}
