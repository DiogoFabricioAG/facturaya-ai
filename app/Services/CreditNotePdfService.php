<?php

namespace App\Services;

use App\Models\CreditNote;
use Illuminate\Support\Facades\Storage;

/** Data of the printed credit note; InvoicePdfService draws it. */
final class CreditNotePdfService
{
    /** SUNAT catalog 09, as SUNAT prints them. */
    private const REASONS = [
        '01' => 'Anulación de la operación', '02' => 'Anulación por error en el RUC', '03' => 'Corrección por error en la descripción',
        '04' => 'Descuento global', '05' => 'Descuento por ítem', '06' => 'Devolución total', '07' => 'Devolución por ítem',
        '09' => 'Disminución en el valor', '10' => 'Otros conceptos', '13' => 'Ajustes - montos y/o fechas de pago',
    ];

    public function __construct(
        private readonly InvoicePdfService $pdf = new InvoicePdfService,
        private readonly AmountInWords $amountInWords = new AmountInWords,
    ) {}

    public function render(CreditNote $creditNote): string
    {
        $creditNote->loadMissing(['company', 'invoice.draft', 'items']);
        $company = $creditNote->company;
        $invoice = $creditNote->invoice;
        $draft = $invoice?->draft;
        $xml = $creditNote->xml_path && Storage::disk('local')->exists($creditNote->xml_path)
            ? (string) Storage::disk('local')->get($creditNote->xml_path)
            : '';
        $issuer = InvoicePdfService::issuerFromXml($xml);
        $receipt = ($invoice?->document_type ?: $draft?->document_type) === '03';
        $documentType = (string) ($draft?->customer_document_type ?? ($receipt ? '0' : '6'));
        $anonymous = $receipt && $documentType === '0';
        $currency = (string) ($creditNote->currency ?: 'PEN');
        $money = fn (mixed $value): string => ($currency === 'USD' ? 'US$ ' : 'S/ ').number_format((float) $value, 2, '.', ',');

        return $this->pdf->renderCreditNote([
            'number' => (string) $creditNote->number,
            'document_name' => 'NOTA DE CRÉDITO ELECTRÓNICA',
            // SUNAT QR (anexo N.° 6, 6.4), from the signed XML.
            'qr' => SunatQrPayload::fromXml($xml),
            'company_name' => $issuer['legal_name'] ?? (trim((string) $company->legal_name) ?: 'Empresa emisora'),
            'company_trade_name' => $issuer !== null
                ? $issuer['trade_name']
                : InvoicePdfService::tradeName($company->trade_name ?? null, $company->legal_name),
            'company_ruc' => (string) $company->ruc,
            'company_address' => implode(', ', array_filter(
                [$company->address, $company->district, $company->province, $company->department],
                static fn ($value): bool => trim((string) $value) !== '',
            )),
            'origin_label' => $receipt ? 'Boleta electrónica' : 'Factura electrónica',
            'origin_number' => (string) ($invoice?->number ?: '—'),
            'issue_date' => $creditNote->issue_date?->format('d/m/Y') ?? '—',
            'customer_name' => trim((string) $draft?->customer_name) ?: ($anonymous ? 'Consumidor final' : 'Cliente'),
            'customer_document_label' => $anonymous ? 'Documento' : ($documentType === '1' ? 'DNI' : 'RUC'),
            'customer_document_number' => $anonymous ? '—' : ((string) $draft?->customer_ruc ?: '—'),
            'currency_label' => match ($currency) {
                'PEN' => 'SOLES', 'USD' => 'DÓLARES', default => $currency
            },
            'reason_label' => self::REASONS[$creditNote->reason_code] ?? 'Otros conceptos',
            'reason_description' => trim((string) $creditNote->reason_description) ?: '—',
            'outstanding' => $creditNote->outstanding_amount === null ? null : $money($creditNote->outstanding_amount),
            'installments' => array_map(fn (array $item): array => [
                'due_date' => date('d/m/Y', strtotime((string) $item['due_date'])), 'amount' => $money($item['amount']),
            ], array_values($creditNote->installments ?? [])),
            'items' => $creditNote->items->map(fn ($item): array => [
                'description' => trim((string) $item->description) ?: 'Concepto',
                'quantity' => number_format((float) $item->quantity, 3, '.', ''),
                'unit_price' => $money($item->unit_price_with_igv ?: $item->entered_unit_price),
                'total' => $money($item->line_total),
            ])->values()->all(),
            // The same rows SUNAT prints; the notes issued here never carry the ones fixed at zero.
            'total_rows' => [
                ['Sub total ventas', $money($creditNote->subtotal)], ['Anticipos', $money(0)], ['Descuentos', $money(0)],
                ['Valor venta', $money($creditNote->subtotal)], ['ISC', $money(0)], ['IGV', $money($creditNote->igv)],
                ['Otros cargos', $money(0)], ['Otros tributos', $money(0)],
            ],
            'total' => $money($creditNote->total),
            'amount_in_words' => (float) $creditNote->total > 0 ? $this->amountInWords->currency($creditNote->total, $currency) : '',
        ]);
    }
}
