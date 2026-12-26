<?php

namespace App\Services;

use App\Http\Requests\StoreCreditNoteRequest;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Services\Sunat\SunatGatewayManager;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class CreditNoteService
{
    public function __construct(
        private readonly IgvCalculator $calculator,
        private readonly InvoiceSequenceService $sequences,
        private readonly SunatGatewayManager $gateways,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function issue(Invoice $invoice, array $payload): CreditNote
    {
        $invoice->loadMissing(['company', 'draft.items']);

        if ($invoice->status !== 'accepted') {
            throw ValidationException::withMessages([
                'invoice' => 'Solo se puede emitir una nota de crédito sobre una factura aceptada por SUNAT.',
            ]);
        }

        if ($invoice->sunat_environment !== $invoice->company->sunat_environment) {
            throw ValidationException::withMessages([
                'invoice' => 'La factura fue emitida en SUNAT '.$invoice->sunat_environment.' y no puede modificarse desde '.$invoice->company->sunat_environment.'.',
            ]);
        }

        if ($payload['issue_date'] < $invoice->draft->issue_date->format('Y-m-d')) {
            throw ValidationException::withMessages([
                'issue_date' => 'La nota no puede tener una fecha anterior a la factura afectada.',
            ]);
        }

        $isPaymentTerms = $payload['reason_code'] === StoreCreditNoteRequest::PAYMENT_TERMS_REASON;
        $amount = $payload['amount'] ?? null;

        // SUNAT observes a global discount (04) on a receipt (rule 4367).
        if ($payload['reason_code'] === '04' && $invoice->document_type === '03') {
            throw ValidationException::withMessages([
                'reason_code' => 'El descuento global no corresponde a boletas; usa el motivo 09, disminución en el valor.',
            ]);
        }

        $isFull = in_array($payload['reason_code'], StoreCreditNoteRequest::FULL_REASON_CODES, true);
        $requestedItems = $isFull
            ? $invoice->draft->items->map(fn ($item) => [
                'invoice_draft_item_id' => $item->id,
                'quantity' => $item->quantity,
                'unit_price' => $item->entered_unit_price,
            ])->all()
            : ($payload['items'] ?? []);

        $creditNote = DB::transaction(function () use ($invoice, $payload, $requestedItems, $isFull, $isPaymentTerms, $amount): CreditNote {
            $lockedInvoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $activeNotes = $lockedInvoice->creditNotes()
                ->whereIn('status', ['processing', 'accepted'])
                ->with('items')
                ->get();

            // A payment terms note (13) is for 0.00: it does not credit anything nor blocks an annulment.
            if ($isFull && $activeNotes->contains(fn (CreditNote $note): bool => $note->reason_code !== StoreCreditNoteRequest::PAYMENT_TERMS_REASON)) {
                throw ValidationException::withMessages([
                    'reason_code' => 'La factura ya tiene una nota activa; no puede anularse o devolverse por completo.',
                ]);
            }

            $sourceItems = $invoice->draft->items->keyBy('id');
            $creditedQuantities = $activeNotes->flatMap->items
                ->whereNotNull('invoice_draft_item_id')
                ->groupBy('invoice_draft_item_id')
                ->map(fn ($items) => $items->reduce(
                    fn (BigDecimal $sum, $item) => $sum->plus((string) $item->quantity),
                    BigDecimal::zero(),
                ));
            $calculationInput = [];
            $normalizedItems = [];

            foreach ($requestedItems as $requested) {
                $source = $sourceItems->get((int) $requested['invoice_draft_item_id']);

                if (! $source) {
                    throw ValidationException::withMessages([
                        'items' => 'Uno de los conceptos no pertenece a la factura afectada.',
                    ]);
                }

                $quantity = BigDecimal::of((string) $requested['quantity']);
                $credited = $creditedQuantities->get($source->id, BigDecimal::zero());
                $available = BigDecimal::of((string) $source->quantity)->minus($credited);

                if ($quantity->isGreaterThan($available)) {
                    throw ValidationException::withMessages([
                        'items' => 'La cantidad indicada para "'.$source->description.'" supera la cantidad disponible ('.$available.').',
                    ]);
                }

                if (BigDecimal::of((string) $requested['unit_price'])->isGreaterThan(BigDecimal::of((string) $source->entered_unit_price))) {
                    throw ValidationException::withMessages([
                        'items' => 'El precio acreditado de "'.$source->description.'" no puede superar su precio original.',
                    ]);
                }

                $calculationInput[] = [
                    'quantity' => (string) $requested['quantity'],
                    'unit_price' => (string) $requested['unit_price'],
                ];
                $normalizedItems[] = ['source' => $source];
            }

            if ($isPaymentTerms) {
                $document = $this->zeroDocument();
                $normalizedItems[] = ['source' => null, 'description' => StoreCreditNoteRequest::REASONS[StoreCreditNoteRequest::PAYMENT_TERMS_REASON]];
            } elseif ($amount !== null) {
                if (BigDecimal::of($amount)->isLessThanOrEqualTo(0)) {
                    throw ValidationException::withMessages(['amount' => 'El importe de la nota debe ser mayor que cero.']);
                }
                // The agreed amount already includes IGV, whatever tax mode the invoice was typed in.
                $document = $this->calculator->calculateDocumentFromTotals([['quantity' => '1', 'total_price' => $amount]], 'included');
                $normalizedItems[] = ['source' => null, 'description' => StoreCreditNoteRequest::REASONS[$payload['reason_code']]];
            } else {
                $document = $this->calculator->calculateDocument($calculationInput, $invoice->draft->tax_mode);
            }
            $alreadyCredited = $activeNotes->reduce(
                fn (BigDecimal $sum, CreditNote $note) => $sum->plus((string) $note->total),
                BigDecimal::zero(),
            );
            $availableTotal = BigDecimal::of((string) $invoice->draft->total)->minus($alreadyCredited);

            if (BigDecimal::of($document['total'])->isGreaterThan($availableTotal)) {
                throw ValidationException::withMessages([
                    $amount !== null ? 'amount' : 'items' => 'El importe de la nota supera el saldo disponible de la factura ('.$availableTotal.').',
                ]);
            }

            if ($isPaymentTerms) {
                $this->validatePaymentTerms($invoice, $payload, $availableTotal);
            }

            $series = $invoice->document_type === '03'
                ? ($invoice->company->default_boleta_credit_note_series ?: 'BC01')
                : $invoice->company->default_credit_note_series;
            $creditNote = CreditNote::create([
                'company_id' => $invoice->company_id,
                'sunat_environment' => $invoice->sunat_environment,
                'invoice_id' => $invoice->id,
                'series' => $series,
                'correlative' => $this->sequences->next($invoice->company, $series, $invoice->sunat_environment),
                'issue_date' => $payload['issue_date'],
                'reason_code' => $payload['reason_code'],
                'reason_description' => trim($payload['reason_description']),
                'currency' => $invoice->draft->currency,
                'subtotal' => $document['subtotal'],
                'igv' => $document['igv'],
                'total' => $document['total'],
                'outstanding_amount' => $isPaymentTerms ? $payload['outstanding_amount'] : null,
                'installments' => $isPaymentTerms ? array_values($payload['installments']) : null,
                'status' => 'processing',
            ]);

            foreach ($normalizedItems as $index => $normalized) {
                $creditNote->items()->create([
                    'invoice_draft_item_id' => $normalized['source']?->id,
                    'position' => $index + 1,
                    'description' => $normalized['source']?->description ?? $normalized['description'],
                    ...$document['items'][$index],
                ]);
            }

            return $creditNote;
        });

        try {
            $result = $this->gateways->for($invoice->company)->issueCreditNote($creditNote);
            $creditNote->update([
                'status' => $result['status'],
                'sunat_code' => $result['code'],
                'sunat_message' => $result['message'],
                'sunat_notes' => $result['notes'],
                'xml_path' => $result['xml_path'],
                'cdr_path' => $result['cdr_path'],
                'issued_at' => $result['status'] === 'accepted' ? now() : null,
            ]);
        } catch (Throwable $exception) {
            report($exception);
            $creditNote->update([
                'status' => 'error',
                'sunat_code' => 'APPLICATION_ERROR',
                'sunat_message' => $exception->getMessage(),
            ]);
        }

        return $creditNote->fresh(['invoice', 'items']);
    }

    /**
     * SUNAT rules for reason 13: only a credit invoice (3259, 3260), a balance within the invoice (3320),
     * installments that add up to it (3319) and due after the invoice was issued (3321).
     *
     * @param  array<string, mixed>  $payload
     */
    private function validatePaymentTerms(Invoice $invoice, array $payload, BigDecimal $availableTotal): void
    {
        if (($invoice->document_type ?: '01') !== '01' || $invoice->draft->payment_method !== 'credito') {
            throw ValidationException::withMessages([
                'reason_code' => 'Las condiciones de pago solo se modifican en facturas emitidas al crédito.',
            ]);
        }

        $balance = BigDecimal::of($payload['outstanding_amount']);
        if ($balance->isLessThanOrEqualTo(0) || $balance->isGreaterThan($availableTotal)) {
            throw ValidationException::withMessages([
                'outstanding_amount' => 'El saldo pendiente debe ser mayor que cero y no superar el saldo de la factura ('.$availableTotal.').',
            ]);
        }

        $sum = BigDecimal::zero();
        $previousDate = $invoice->draft->issue_date->format('Y-m-d');
        foreach ($payload['installments'] as $installment) {
            if ($installment['due_date'] <= $previousDate) {
                throw ValidationException::withMessages([
                    'installments' => 'Los vencimientos deben ser posteriores a la emisión de la factura y estar en orden, sin fechas repetidas.',
                ]);
            }
            if (BigDecimal::of($installment['amount'])->isLessThanOrEqualTo(0)) {
                throw ValidationException::withMessages(['installments' => 'Cada cuota debe tener un importe mayor que cero.']);
            }
            $sum = $sum->plus($installment['amount']);
            $previousDate = $installment['due_date'];
        }
        if (! $sum->isEqualTo($balance)) {
            throw ValidationException::withMessages(['installments' => 'La suma de las cuotas debe coincidir exactamente con el saldo pendiente.']);
        }
    }

    /** @return array{subtotal: string, igv: string, total: string, items: array<int, array<string, string>>} */
    private function zeroDocument(): array
    {
        return [
            'subtotal' => '0.00', 'igv' => '0.00', 'total' => '0.00',
            'items' => [[
                'quantity' => '1.000', 'entered_unit_price' => '0.00', 'unit_value' => '0.000000', 'unit_price_with_igv' => '0.000000',
                'line_base' => '0.00', 'igv' => '0.00', 'line_total' => '0.00',
            ]],
        ];
    }
}
