<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCreditNoteRequest extends FormRequest
{
    public const FULL_REASON_CODES = ['01', '02', '06'];

    /** Reasons that may be issued for an agreed amount instead of item by item. */
    public const AMOUNT_REASON_CODES = ['04', '09'];

    /** Changes only the balance and due dates of a credit invoice; the note itself is for 0.00. */
    public const PAYMENT_TERMS_REASON = '13';

    public const REASONS = [
        '01' => 'Anulación de la operación',
        '02' => 'Anulación por error en el RUC',
        '03' => 'Corrección por error en la descripción',
        '04' => 'Descuento global',
        '05' => 'Descuento por ítem',
        '06' => 'Devolución total',
        '07' => 'Devolución por ítem',
        '09' => 'Disminución en el valor',
        '10' => 'Otros conceptos',
        '13' => 'Modificación de condiciones de pago',
    ];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'issue_date' => ['required', 'date', 'before_or_equal:today'],
            'reason_code' => ['required', 'string', Rule::in(array_keys(self::REASONS))],
            'reason_description' => ['required', 'string', 'max:250'],
            'items' => [
                Rule::requiredIf(fn (): bool => ! $this->isFull() && ! $this->isPaymentTerms()
                    && ! ($this->allowsAmount() && $this->filled('amount'))),
                Rule::prohibitedIf(fn (): bool => $this->isPaymentTerms() || $this->filled('amount')),
                'array',
                'min:1',
                'max:100',
            ],
            'items.*.invoice_draft_item_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'gt:0'],
            // Total credited, IGV included.
            'amount' => [Rule::prohibitedIf(fn (): bool => ! $this->allowsAmount()), 'nullable', 'string', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'outstanding_amount' => [
                Rule::requiredIf(fn (): bool => $this->isPaymentTerms()),
                Rule::prohibitedIf(fn (): bool => ! $this->isPaymentTerms()),
                'nullable', 'string', 'regex:/^\d{1,12}(\.\d{1,2})?$/',
            ],
            'installments' => [
                Rule::requiredIf(fn (): bool => $this->isPaymentTerms()),
                Rule::prohibitedIf(fn (): bool => ! $this->isPaymentTerms()),
                'nullable', 'array', 'min:1', 'max:12',
            ],
            'installments.*' => ['required', 'array:due_date,amount'],
            'installments.*.due_date' => ['required', 'date_format:Y-m-d'],
            'installments.*.amount' => ['required', 'string', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
        ];
    }

    private function isFull(): bool
    {
        return in_array($this->input('reason_code'), self::FULL_REASON_CODES, true);
    }

    private function allowsAmount(): bool
    {
        return in_array($this->input('reason_code'), self::AMOUNT_REASON_CODES, true);
    }

    private function isPaymentTerms(): bool
    {
        return $this->input('reason_code') === self::PAYMENT_TERMS_REASON;
    }
}
