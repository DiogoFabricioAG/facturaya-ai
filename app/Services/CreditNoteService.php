<?php

namespace App\Services;

use App\Http\Requests\StoreCreditNoteRequest;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Services\Sunat\CreditNoteNotSent;
use App\Services\Sunat\SunatGatewayManager;
use Brick\Math\BigDecimal;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class CreditNoteService
{
    /** How long a repeated request still gets the recovered note instead of a new one. */
    private const RECOVERED_MINUTES = 60;

    public function __construct(
        private readonly IgvCalculator $calculator,
        private readonly InvoiceSequenceService $sequences,
        private readonly SunatGatewayManager $gateways,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function issue(Invoice $invoice, array $payload, ?string $requestKey = null): CreditNote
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

        // Nothing new is issued while the outcome of an earlier note is not known.
        $resend = null;
        $accepted = [];
        foreach ($invoice->creditNotes()->orderBy('created_at')->orderBy('id')->get() as $earlier) {
            if ($earlier->isUnverified()) {
                $earlier = $this->verify($earlier);
            }
            if (in_array($earlier->status, ['processing', 'unknown'], true)) {
                $this->failPending($earlier);
            }
            if ($earlier->status === 'accepted') {
                $accepted[] = $earlier;
            }
            // Too old a date and SUNAT would refuse it: the request goes as a new note.
            if ($earlier->isMissingAtSunat() && $this->isSameNote($earlier, $payload)
                && $earlier->issue_date->toDateString() >= today('America/Lima')->subDays(config('facturaya.credit_notes.resend_max_days'))->toDateString()) {
                $resend = $earlier;
            }
        }

        // The very same request, repeated: its note is the answer, however long ago and however it was accepted.
        foreach ($requestKey === null ? [] : $accepted as $earlier) {
            if ($earlier->request_key === $requestKey && $this->isSameNote($earlier, $payload)) {
                return $earlier->load(['invoice', 'items']);
            }
        }

        // For another request only the note in force counts, the last one accepted: an earlier one may have been replaced.
        $lastAccepted = collect($accepted)->sortBy([['issued_at', 'asc'], ['id', 'asc']])->last();
        if ($lastAccepted?->recovered_at?->gt(now()->subMinutes(self::RECOVERED_MINUTES)) && $this->isSameNote($lastAccepted, $payload)) {
            return $lastAccepted->load(['invoice', 'items']);
        }

        $creditNote = DB::transaction(function () use ($invoice, $payload, $requestedItems, $isFull, $isPaymentTerms, $amount, $resend, $requestKey): CreditNote {
            $lockedInvoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            // Another request may have started since the check above.
            $notes = $lockedInvoice->creditNotes()->get();
            $resend = $resend ? $notes->find($resend->id) : null;
            $open = $notes->first(fn (CreditNote $note): bool => $note->status === 'processing'
                || ($note->is($resend) ? ! $note->isMissingAtSunat() : $note->isUnverified()));
            if ($open) {
                $this->failPending($open);
            }

            $activeNotes = $lockedInvoice->creditNotes()
                ->whereIn('status', CreditNote::ACTIVE_STATUSES)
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

            // SUNAT does not have this same note: it goes again with its own number, never with a new one.
            if ($resend) {
                $resend->update(['status' => 'processing', 'sunat_code' => null, 'sunat_message' => null, 'resent_at' => now(), 'request_key' => $requestKey]);

                return $resend;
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
                'request_key' => $requestKey,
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
            if ($resend && in_array($result['code'], ['1032', '1033'], true)) {
                // «Already registered» on a second delivery may be our own first one: only its CDR settles it.
                $creditNote->already_registered_at = now();
                $result['status'] = 'unknown';
            }
            $this->saveResult($creditNote, $result, recovered: $resend !== null);
        } catch (CreditNoteNotSent $exception) {
            report($exception);
            $creditNote->update([
                'status' => 'error',
                // A note that was sent before keeps its number, and the time of that delivery, for the next attempt.
                'sunat_code' => $resend ? CreditNote::NOT_REGISTERED : CreditNote::NOT_SENT,
                'resent_at' => $resend?->resent_at,
                'sunat_message' => $exception->getMessage(),
            ]);
            $this->fail(422, 'credit_note_not_sent', 'La nota de crédito no se envió a SUNAT: no se pudo preparar con el certificado y los datos de la empresa. No se emitió nada; corrígelo y vuelve a intentarlo.', $creditNote);
        } catch (Throwable $exception) {
            report($exception);
            $creditNote->update([
                'status' => 'unknown',
                'sunat_code' => 'APPLICATION_ERROR',
                'sunat_message' => $exception->getMessage(),
            ]);
        }

        if ($creditNote->status === 'unknown') {
            $this->failPending($creditNote);
        }

        return $creditNote->fresh(['invoice', 'items']);
    }

    /**
     * Learns from SUNAT what happened with a note whose answer was lost. It never sends the note: one that SUNAT does
     * not have is left in `error` / NOT_REGISTERED, and only a new request sends it again.
     */
    public function verify(CreditNote $note): CreditNote
    {
        $claimed = $note->isUnverified() && CreditNote::query()
            ->whereKey($note->id)
            ->where('status', $note->status)
            ->where('updated_at', $note->updated_at)
            ->update(['status' => 'processing', 'last_checked_at' => now()]) === 1;
        $note = $note->fresh();

        if (! $claimed) {
            return $note;
        }

        try {
            $result = $this->gateways->for($note->company)->consultCreditNote($note);
        } catch (Throwable $exception) {
            report($exception);
            $result = ['status' => 'unknown', 'code' => class_basename($exception)];
        }

        // A number that SUNAT once said it had is never free, whatever it answers now: only a CDR or an operator settles it.
        $settled = in_array($result['status'], ['accepted', 'rejected'], true)
            || ($note->already_registered_at === null && $result['status'] !== 'unknown');

        if (! $settled) {
            Log::warning('SUNAT did not settle a credit note', [
                'credit_note_id' => $note->id,
                'sunat_code' => $result['code'] ?? null,
                // A RUC, alone or with the SOL user after it, stays out of the log.
                'sunat_message' => mb_substr((string) preg_replace('/\d{11}\w*/u', '[RUC]', strip_tags((string) ($result['message'] ?? ''))), 0, 300),
            ]);
            $note->update(['status' => 'unknown']);
        } elseif ($result['status'] === 'not_registered') {
            $note->update([
                'status' => 'error',
                'sunat_code' => CreditNote::NOT_REGISTERED,
                'sunat_message' => 'SUNAT confirmó que no tiene esta nota de crédito.',
            ]);
        } else {
            $this->saveResult($note, $result, recovered: true);
        }

        return $note;
    }

    /** @param  array<string, mixed>  $result */
    private function saveResult(CreditNote $creditNote, array $result, bool $recovered): void
    {
        $accepted = $result['status'] === 'accepted';
        $creditNote->update([
            'status' => $result['status'],
            'sunat_code' => $result['code'],
            'sunat_message' => $result['message'],
            'sunat_notes' => $result['notes'],
            'xml_path' => $result['xml_path'],
            'cdr_path' => $result['cdr_path'],
            'issued_at' => $accepted ? now() : null,
            'recovered_at' => $accepted && $recovered ? now() : null,
        ]);
    }

    /**
     * Whether the request asks for what this note already says. The date and the wording do not make it another note.
     *
     * @param  array<string, mixed>  $payload
     */
    private function isSameNote(CreditNote $note, array $payload): bool
    {
        if ($note->reason_code !== $payload['reason_code']) {
            return false;
        }
        if (in_array($note->reason_code, StoreCreditNoteRequest::FULL_REASON_CODES, true)) {
            return true;
        }
        if ($note->reason_code === StoreCreditNoteRequest::PAYMENT_TERMS_REASON) {
            $terms = fn (array $installments): array => array_map(
                fn (array $item): array => [$item['due_date'], (string) BigDecimal::of($item['amount'])->toScale(2)],
                array_values($installments),
            );

            return BigDecimal::of((string) $note->outstanding_amount)->isEqualTo($payload['outstanding_amount'])
                && $terms($note->installments ?? []) === $terms($payload['installments']);
        }
        if (isset($payload['amount'])) {
            return $note->items->every(fn ($item): bool => $item->invoice_draft_item_id === null)
                && BigDecimal::of((string) $note->total)->isEqualTo($payload['amount']);
        }

        $requested = collect($payload['items'] ?? [])->keyBy(fn (array $item): int => (int) $item['invoice_draft_item_id']);

        return $note->items->count() === $requested->count()
            && $note->items->every(function ($item) use ($requested): bool {
                $wanted = $requested->get((int) $item->invoice_draft_item_id);

                return $wanted !== null
                    && BigDecimal::of((string) $item->quantity)->isEqualTo((string) $wanted['quantity'])
                    && BigDecimal::of((string) $item->entered_unit_price)->isEqualTo((string) $wanted['unit_price']);
            });
    }

    private function failPending(CreditNote $note): never
    {
        $this->fail(503, 'credit_note_pending_verification', 'La nota de crédito '.$note->number.' está por verificar con SUNAT. No se emitió otra; vuelve a consultar en unos minutos.', $note);
    }

    private function fail(int $status, string $code, string $message, CreditNote $note): never
    {
        throw new HttpResponseException(response()->json([
            'message' => $message,
            'code' => $code,
            'credit_note' => ['id' => $note->id, 'number' => $note->number, 'status' => $note->status],
        ], $status));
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
