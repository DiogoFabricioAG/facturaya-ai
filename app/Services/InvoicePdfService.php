<?php

namespace App\Services;

use App\Models\Invoice;
use Illuminate\Support\Facades\Storage;

/**
 * Printed representation of an issued factura or boleta. The XML accepted by SUNAT remains the
 * document; this layout can change without touching its signature, numbering or CDR.
 */
final class InvoicePdfService
{
    private const PAGE_WIDTH = 595;

    private const PAGE_HEIGHT = 842;

    private const LEFT = 32;

    private const RIGHT = 563;

    private const WIDTH = self::RIGHT - self::LEFT;

    /** Lowest baseline for page content; the footer lives below it. */
    private const CONTENT_FLOOR = 66;

    /** With the SUNAT QR the footer grows to hold it at the bottom of the page (anexo N.° 6, 6.4.4). */
    private const CONTENT_FLOOR_WITH_QR = 122;

    /** QR side in points, quiet zone excluded: 66 pt is about 23 mm, well under the 6 cm limit. */
    private const QR_SIZE = 66.0;

    private const INK = [0.17, 0.21, 0.27];

    private const MUTED = [0.45, 0.50, 0.57];

    private const BORDER = [0.80, 0.83, 0.87];

    private const BAR = [0.93, 0.945, 0.96];

    private const ZEBRA = [0.976, 0.98, 0.988];

    private const FRAME = [0.24, 0.28, 0.35];

    /** The logo's box in the header, in points; the issuer's data starts to its right. */
    private const LOGO_BOX_WIDTH = 100.0;

    private const LOGO_BOX_HEIGHT = 76.0;

    /** A logo is a JPEG of at most 200 KB: the bridge validates it too, this is the last line. */
    private const LOGO_MAX_BYTES = 204800;

    /** Right edge of N.º, CANT., DESCRIPCIÓN and P. UNIT.; IMPORTE ends at RIGHT. */
    private const COLUMN_EDGES = [56, 112, 412, 480];

    /** Helvetica advance widths (1/1000 em) for ASCII 32..126, from the standard AFM metrics. */
    private const REGULAR_WIDTHS = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556,
        278, 278, 584, 584, 584, 556, 1015,
        667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611,
        278, 278, 278, 469, 556, 333,
        556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500,
        334, 260, 334, 584,
    ];

    /** Helvetica-Bold advance widths (1/1000 em) for ASCII 32..126. */
    private const BOLD_WIDTHS = [
        278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556,
        333, 333, 584, 584, 584, 611, 975,
        722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611,
        333, 278, 333, 584, 556, 333,
        556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500,
        389, 280, 389, 584,
    ];

    /** Base letter whose width matches each WinAnsi byte 0xC0..0xFF (accented letters keep the base width). */
    private const ACCENTED_BASES = 'AAAAAAACEEEEIIIIDNOOOOO+OUUUUYPbaaaaaaaceeeeiiiionooooo+ouuuuypy';

    public function __construct(private readonly AmountInWords $amountInWords = new AmountInWords) {}

    public function render(Invoice $invoice): string
    {
        $invoice->loadMissing(['company', 'draft.items']);
        $xml = $invoice->xml_path && Storage::disk('local')->exists($invoice->xml_path)
            ? (string) Storage::disk('local')->get($invoice->xml_path)
            : '';
        $company = $invoice->company;
        $draft = $invoice->draft;
        $issuer = self::issuerFromXml($xml);
        $documentType = (string) ($invoice->document_type ?: $draft->document_type ?: '01');
        $boleta = $documentType === '03';
        $customerDocumentType = $draft->customer_document_type !== null
            ? (string) $draft->customer_document_type
            : ($boleta ? '0' : '6');
        $anonymous = $boleta && $customerDocumentType === '0';
        $currency = (string) ($draft->currency ?: 'PEN');
        $money = fn (mixed $value): string => $this->money($value, $currency);
        $credit = ($draft->payment_method ?? 'contado') === 'credito';

        return $this->makePdf([
            'number' => $invoice->number,
            'document_name' => $boleta ? 'BOLETA DE VENTA ELECTRÓNICA' : 'FACTURA ELECTRÓNICA',
            'legend' => $boleta ? 'Boleta de Venta Electrónica' : 'Factura Electrónica',
            'customer_label' => self::customerLabel($anonymous ? '0' : $customerDocumentType, (string) $draft->customer_ruc),
            'accepted' => $invoice->status === 'accepted',
            'digest' => $this->extractDigest($xml),
            'qr' => SunatQrPayload::fromXml($xml),
            'company_name' => $issuer !== null
                ? $issuer['legal_name']
                : (trim((string) $company->legal_name) ?: 'Empresa emisora'),
            'company_trade_name' => $issuer !== null
                ? $issuer['trade_name']
                : self::tradeName($company->trade_name, $company->legal_name),
            'company_ruc' => (string) $company->ruc,
            'company_address' => $this->address($company),
            'customer_name' => trim((string) $draft->customer_name) ?: ($anonymous ? 'Consumidor final' : 'Cliente'),
            'customer_document_label' => $anonymous ? 'SIN DOCUMENTO' : ($customerDocumentType === '1' ? 'DNI' : 'RUC'),
            'customer_document_number' => $anonymous ? '—' : (string) $draft->customer_ruc,
            'issue_date' => $draft->issue_date?->format('d/m/Y') ?? '—',
            'currency_label' => match ($currency) {
                'PEN' => 'SOLES (PEN)',
                'USD' => 'DÓLARES (USD)',
                default => $currency,
            },
            'payment_method' => $credit ? 'CRÉDITO' : 'CONTADO',
            'outstanding' => $credit ? $money($draft->outstanding_amount) : null,
            'installments' => $credit ? array_map(fn (array $installment): array => [
                'due_date' => $this->date((string) $installment['due_date']),
                'amount' => $money($installment['amount']),
            ], array_values($draft->installments ?? [])) : [],
            'subtotal' => $money($draft->subtotal),
            'igv' => $money($draft->igv),
            'total' => $money($draft->total),
            'amount_in_words' => $this->amountInWords->currency($draft->total, $currency),
            'items' => $draft->items->map(fn ($item): array => [
                'description' => trim((string) $item->description) ?: 'Concepto',
                'quantity' => number_format((float) $item->quantity, 3, '.', ''),
                'unit_price' => $money($item->unit_price_with_igv ?: $item->entered_unit_price),
                'total' => $money($item->line_total),
            ])->values()->all(),
        ]);
    }

    /**
     * A Sales Cat quote drawn with the same layout (ADR-0013). It is not a comprobante:
     * no QR, no SUNAT legend, and the box says so. Amounts arrive in céntimos, IGV included.
     *
     * @param array<string, mixed> $quote see InternalQuotePdfController for the shape
     */
    public function renderQuote(array $quote): string
    {
        $money = fn (int $cents): string => $this->money($cents / 100, 'PEN');
        $total = (int) $quote['total_cents'];
        $taxable = (int) round($total / 1.18);
        $summary = [];
        if ((int) $quote['discount_cents'] > 0) {
            $summary[] = ['Subtotal', $money((int) $quote['subtotal_cents'])];
            $summary[] = ['Descuento', '-'.$money((int) $quote['discount_cents'])];
        }
        $summary[] = ['Valor de venta', $money($taxable)];
        $summary[] = ['IGV (18%)', $money($total - $taxable)];
        $customer = $quote['customer'];
        $documentNumber = trim((string) ($customer['document_number'] ?? ''));
        $number = 'COT-'.str_pad((string) $quote['number'], 6, '0', STR_PAD_LEFT);
        $validUntil = $this->date((string) $quote['valid_until']);
        $company = $quote['company'];

        return $this->makePdf([
            'number' => $number,
            'document_name' => 'COTIZACIÓN',
            'box_subtitle' => 'NO ES UN COMPROBANTE DE PAGO',
            'document_section' => 'DATOS DE LA COTIZACIÓN',
            'document_rows' => [
                [['Fecha de emisión', $this->date((string) $quote['issue_date'])], ['Moneda', 'SOLES (PEN)']],
                [['Válida hasta', $validUntil], ['Número', $number]],
            ],
            'customer_label' => 'Cliente',
            'customer_name' => trim((string) $customer['name']) ?: 'Cliente varios',
            'customer_document_label' => match ((string) ($customer['document_type'] ?? '')) {
                '6' => 'RUC', '1' => 'DNI', '4' => 'CARNÉ DE EXTRANJERÍA', '7' => 'PASAPORTE', default => '—',
            },
            'customer_document_number' => $documentNumber !== '' ? $documentNumber : '—',
            'company_name' => trim((string) ($company['legal_name'] ?? '')) ?: (trim((string) $company['name']) ?: 'Empresa'),
            'company_ruc' => (string) ($company['ruc'] ?? '') ?: '—',
            'company_address' => trim((string) ($company['address'] ?? '')),
            'logo' => $this->logo($company['logo'] ?? null),
            'conditions_title' => 'CONDICIONES',
            'condition_rows' => [['Validez', 'Hasta el '.$validUntil], ['Precios', 'En soles, IGV incluido']],
            'summary_rows' => $summary,
            'total' => $money($total),
            'amount_in_words' => $this->amountInWords->currency($total / 100, 'PEN'),
            'notes' => trim((string) ($quote['notes'] ?? '')),
            'footer_note' => 'Cotización preparada con Sales Cat de MeowLab · No es un comprobante de pago',
            'accepted' => false,
            'digest' => null,
            'items' => array_map(fn (array $line): array => [
                'description' => trim((string) $line['description']) ?: 'Concepto',
                'quantity' => number_format((float) $line['quantity'], 3, '.', ''),
                'unit_price' => $money((int) $line['unit_price_cents']),
                'total' => $money((int) $line['total_cents']),
            ], array_values($quote['lines'])),
        ]);
    }

    /**
     * A Reorder Cat purchase order with the same layout (ADR-0016 de MeowLab). It goes to the
     * supplier, so the party box says "Proveedor". A line without a price shows
     * "Por confirmar" and stays out of the total; the supplier confirms it.
     *
     * @param array<string, mixed> $order see InternalPurchaseOrderPdfController for the shape
     */
    public function renderPurchaseOrder(array $order): string
    {
        $money = fn (int $cents): string => $this->money($cents / 100, 'PEN');
        $priced = array_filter($order['lines'], static fn (array $line): bool => isset($line['unit_price_cents']));
        $total = array_sum(array_map(static fn (array $line): int => (int) round((float) $line['quantity'] * (int) $line['unit_price_cents']), $priced));
        $complete = count($priced) === count($order['lines']);
        $supplier = $order['supplier'];
        // A supplier is a company (RUC) or a person (DNI); the RUC wins when both are known.
        $ruc = trim((string) ($supplier['ruc'] ?? ''));
        $dni = trim((string) ($supplier['dni'] ?? ''));
        $documentLabel = $ruc !== '' ? 'RUC' : ($dni !== '' ? 'DNI' : '—');
        $documentNumber = $ruc !== '' ? $ruc : ($dni !== '' ? $dni : '');
        $number = 'OC-'.str_pad((string) $order['number'], 6, '0', STR_PAD_LEFT);
        $company = $order['company'];
        $deliver = isset($order['deliver_by']) && $order['deliver_by'] !== null ? $this->date((string) $order['deliver_by']) : 'A coordinar';
        $summary = [];
        if ($total > 0) {
            $taxable = (int) round($total / 1.18);
            $summary[] = ['Valor de compra', $money($taxable)];
            $summary[] = ['IGV (18%)', $money($total - $taxable)];
        }
        if (! $complete) {
            $summary[] = ['Precios', 'Por confirmar'];
        }

        return $this->makePdf([
            'number' => $number,
            'document_name' => 'ORDEN DE COMPRA',
            'box_subtitle' => 'NO ES UN COMPROBANTE DE PAGO',
            'document_section' => 'DATOS DEL PEDIDO',
            'document_rows' => [
                [['Fecha', $this->date((string) $order['issue_date'])], ['Moneda', 'SOLES (PEN)']],
                [['Entrega', $deliver], ['Número', $number]],
            ],
            'customer_section' => 'DATOS DEL PROVEEDOR',
            'customer_label' => 'Proveedor',
            'customer_name' => trim((string) $supplier['name']) ?: 'Proveedor',
            'customer_document_label' => $documentLabel,
            'customer_document_number' => $documentNumber !== '' ? $documentNumber : '—',
            'company_name' => trim((string) ($company['legal_name'] ?? '')) ?: (trim((string) $company['name']) ?: 'Empresa'),
            'company_ruc' => (string) ($company['ruc'] ?? '') ?: '—',
            'company_address' => trim((string) ($company['address'] ?? '')),
            'logo' => $this->logo($company['logo'] ?? null),
            'conditions_title' => 'CONDICIONES',
            'condition_rows' => [['Entrega', $deliver], ['Precios', $complete ? 'En soles, IGV incluido' : 'Por confirmar con el proveedor']],
            'summary_rows' => $summary,
            'total' => $total > 0 ? $money($total) : 'Por confirmar',
            'amount_in_words' => $total > 0 && $complete ? $this->amountInWords->currency($total / 100, 'PEN') : 'Monto por confirmar con el proveedor',
            'notes' => trim((string) ($order['notes'] ?? '')),
            'footer_note' => 'Orden de compra preparada con Reorder Cat de MeowLab · No es un comprobante de pago',
            'accepted' => false,
            'digest' => null,
            'items' => array_map(fn (array $line): array => [
                'description' => trim((string) $line['description']) ?: 'Producto',
                'quantity' => number_format((float) $line['quantity'], 3, '.', ''),
                'unit_price' => isset($line['unit_price_cents']) ? $money((int) $line['unit_price_cents']) : 'Por confirmar',
                'total' => isset($line['unit_price_cents']) ? $money((int) round((float) $line['quantity'] * (int) $line['unit_price_cents'])) : '—',
            ], array_values($order['lines'])),
        ]);
    }

    /**
     * A credit note laid out like SUNAT's own print: the document it modifies, the new credit terms (reason 13)
     * or the credited items, and the totals. See CreditNotePdfService for the shape.
     *
     * @param array<string, mixed> $note
     */
    public function renderCreditNote(array $note): string
    {
        $qr = ($note['qr'] ?? null) ? (new QrCodeEncoder)->encode((string) $note['qr']) : null;
        $floor = $qr ? self::CONTENT_FLOOR_WITH_QR : self::CONTENT_FLOOR;
        $note['plain_footer'] = true;
        $note['box_subtitle'] = 'RUC: '.$note['company_ruc'];
        $pages = [];
        $commands = [];
        $y = $this->drawModifiedDocument($commands, $note, $this->drawHeader($commands, $note));
        $break = function (string $title) use (&$pages, &$commands, $note): float {
            $pages[] = $commands;
            $commands = [];
            $y = $this->drawHeader($commands, $note);

            return $title === '' ? $y : $this->drawItemsHeader($commands, $this->drawSectionBar($commands, $y, $title, ''));
        };

        if (($note['outstanding'] ?? null) !== null) {
            $y = $this->drawCreditTerms($commands, $note, $y);
        } else {
            $y = $this->drawItemsHeader($commands, $this->drawSectionBar($commands, $y, 'DETALLE', ''));
            foreach ($note['items'] as $index => $item) {
                $lines = $this->wrap($item['description'], self::COLUMN_EDGES[2] - self::COLUMN_EDGES[1] - 16, 8.5);
                $height = max(23, count($lines) * 11 + 12);
                if ($y - $height < $floor) {
                    $y = $break('DETALLE (CONTINUACIÓN)');
                }
                $y = $this->drawItemRow($commands, $y, $index, $item, $lines, $height);
            }
        }
        $y -= 14;
        if ($y - count($note['total_rows']) * 17 - 30 < $floor) {
            $y = $break('');
        }
        $this->drawCreditNoteTotals($commands, $note, $y);
        $pages[] = $commands;

        $streams = [];
        foreach ($pages as $index => $page) {
            $this->drawFooter($page, $note, $index + 1, count($pages), $qr);
            $streams[] = implode("\n", $page);
        }

        return $this->assemble($streams);
    }

    /** @param array<int, string> $commands @param array<string, mixed> $note */
    private function drawModifiedDocument(array &$commands, array $note, float $y): float
    {
        $y = $this->drawSectionBar($commands, $y, 'DOCUMENTO QUE MODIFICA', '');
        $y = $this->drawPairRow($commands, $y, [$note['origin_label'], $note['origin_number']], ['Fecha de emisión', $note['issue_date']]);
        $y = $this->drawWideRow($commands, $y, 'Señor(es)', $note['customer_name'], true);
        $y = $this->drawPairRow($commands, $y, [$note['customer_document_label'], $note['customer_document_number']], ['Tipo de moneda', $note['currency_label']]);
        $y = $this->drawWideRow($commands, $y, 'Tipo de nota', $note['reason_label'], true);
        $y = $this->drawWideRow($commands, $y, 'Motivo o sustento', $note['reason_description'], false);

        return $y - 12;
    }

    /** One label and a value across the page, with as many lines as it needs. @param array<int, string> $commands */
    private function drawWideRow(array &$commands, float $top, string $label, string $value, bool $bold): float
    {
        $lines = $this->wrap($value, self::WIDTH - 118, 8.5, $bold);
        $height = max(20, count($lines) * 11 + 9);
        $this->strokeRect($commands, self::LEFT, $top - $height, self::WIDTH, $height, self::BORDER, 0.6);
        $this->text($commands, self::LEFT + 10, $top - 13.5, $label, 8, true, self::INK);
        foreach ($lines as $index => $line) {
            $this->text($commands, self::LEFT + 108, $top - 13.5 - $index * 11, $line, 8.5, $bold, self::INK);
        }

        return $top - $height;
    }

    /** The new balance and its installments, up to three per row. @param array<int, string> $commands @param array<string, mixed> $note */
    private function drawCreditTerms(array &$commands, array $note, float $y): float
    {
        $installments = $note['installments'];
        $y = $this->drawSectionBar($commands, $y, 'INFORMACIÓN DEL CRÉDITO', '');
        $y = $this->drawPairRow($commands, $y, ['Pendiente de pago', $note['outstanding']], ['Total de cuotas', (string) count($installments)]);
        $columns = min(3, max(1, count($installments)));
        $rows = (int) ceil(count($installments) / $columns);
        $width = self::WIDTH / 3;
        $bottom = $y - 20 - $rows * 17 - 3;
        for ($column = 0; $column < $columns; $column++) {
            $left = self::LEFT + $column * $width;
            $this->fillRect($commands, $left, $y - 20, $width, 20, self::BAR);
            $this->strokeRect($commands, $left, $bottom, $width, $y - $bottom, self::BORDER, 0.6);
            $this->text($commands, $left + 10, $y - 13, 'N.º Cuota', 7.5, true, self::INK);
            $this->text($commands, $left + 58, $y - 13, 'Fec. Venc.', 7.5, true, self::INK);
            $this->rightText($commands, $left + $width - 10, $y - 13, 'Monto', 7.5, true, self::INK);
        }
        foreach ($installments as $index => $installment) {
            $left = self::LEFT + ($index % $columns) * $width;
            $baseline = $y - 20 - intdiv($index, $columns) * 17 - 13;
            $this->text($commands, $left + 10, $baseline, (string) ($index + 1), 8.5, false, self::INK);
            $this->text($commands, $left + 58, $baseline, $installment['due_date'], 8.5, false, self::INK);
            $this->rightText($commands, $left + $width - 10, $baseline, $installment['amount'], 8.5, true, self::INK);
        }

        return $bottom;
    }

    /** @param array<int, string> $commands @param array<string, mixed> $note */
    private function drawCreditNoteTotals(array &$commands, array $note, float $top): void
    {
        $left = self::RIGHT - 230;
        $height = count($note['total_rows']) * 17 + 24;
        $this->strokeRect($commands, $left, $top - $height, 230, $height, self::BORDER, 0.6);
        $y = $top;
        foreach ($note['total_rows'] as [$label, $value]) {
            $this->text($commands, $left + 10, $y - 12, $label, 8.5, false, self::INK);
            $this->rightText($commands, self::RIGHT - 10, $y - 12, $value, 8.5, false, self::INK);
            $y -= 17;
        }
        $this->fillRect($commands, $left, $y - 24, 230, 24, self::BAR);
        $this->text($commands, $left + 10, $y - 16, 'Importe total', 10, true, self::INK);
        $this->rightText($commands, self::RIGHT - 10, $y - 16, $note['total'], 11, true, self::INK);
        if (($note['amount_in_words'] ?? '') !== '') {
            foreach ($this->wrap($note['amount_in_words'], $left - self::LEFT - 14, 8) as $index => $line) {
                $this->text($commands, self::LEFT, $top - 12 - $index * 11, $line, 8, true, self::INK);
            }
        }
    }

    private function money(mixed $value, string $currency): string
    {
        return ($currency === 'USD' ? 'US$ ' : 'S/ ').number_format((float) $value, 2, '.', ',');
    }

    private function date(string $value): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date ? $date->format('d/m/Y') : $value;
    }

    private function address(object $company): string
    {
        return implode(', ', array_filter(array_map('trim', [
            (string) $company->address, (string) $company->district, (string) $company->province, (string) $company->department,
        ]), static fn (string $value): bool => $value !== ''));
    }

    private function extractDigest(string $xml): ?string
    {
        return preg_match('~<(?:[A-Za-z0-9_]+:)?DigestValue>([^<]+)</~i', $xml, $matches) === 1
            ? trim($matches[1])
            : null;
    }

    /** @param array<string, mixed> $data */
    private function makePdf(array $data): string
    {
        $pages = [];
        $commands = [];
        $qr = ($data['qr'] ?? null) ? (new QrCodeEncoder)->encode((string) $data['qr']) : null;
        $floor = $qr ? self::CONTENT_FLOOR_WITH_QR : self::CONTENT_FLOOR;
        $y = $this->drawDocumentSections($commands, $data, $this->drawHeader($commands, $data));
        $count = count($data['items']);
        $y = $this->drawSectionBar($commands, $y, 'DETALLE DE PRODUCTOS', $count.' '.($count === 1 ? 'producto' : 'productos'));
        $y = $this->drawItemsHeader($commands, $y);

        foreach ($data['items'] as $index => $item) {
            $lines = $this->wrap($item['description'], self::COLUMN_EDGES[2] - self::COLUMN_EDGES[1] - 16, 8.5);
            $height = max(23, count($lines) * 11 + 12);
            if ($y - $height < $floor) {
                $pages[] = $commands;
                $commands = [];
                $y = $this->drawSectionBar($commands, $this->drawHeader($commands, $data), 'DETALLE DE PRODUCTOS (CONTINUACIÓN)', '');
                $y = $this->drawItemsHeader($commands, $y);
            }
            $y = $this->drawItemRow($commands, $y, $index, $item, $lines, $height);
        }

        $y -= 14;
        if ($y - $this->summaryHeight($data) < $floor) {
            $pages[] = $commands;
            $commands = [];
            $y = $this->drawHeader($commands, $data);
        }
        $this->drawSummary($commands, $y, $data);
        $pages[] = $commands;

        $streams = [];
        foreach ($pages as $index => $page) {
            $this->drawFooter($page, $data, $index + 1, count($pages), $qr);
            $streams[] = implode("\n", $page);
        }

        return $this->assemble($streams, $data['logo'] ?? null);
    }

    /**
     * SUNAT names a person (DNI, or a RUC that starts with 10, 15 or 17) by surnames and names, and
     * only a company (RUC 20) has a razón social.
     */
    public static function customerLabel(string $documentType, string $number): string
    {
        return $documentType === '6' && str_starts_with($number, '20') ? 'Razón social' : 'Nombre';
    }

    /** The trade name, when the company has one that is not its legal name. */
    public static function tradeName(mixed $tradeName, mixed $legalName): ?string
    {
        $trade = trim((string) $tradeName);

        return $trade !== '' && mb_strtoupper($trade) !== mb_strtoupper(trim((string) $legalName)) ? $trade : null;
    }

    /**
     * Reads the issuer legal name and trade name from a UBL 2.1 XML (Invoice or CreditNote).
     * Returns null when the XML is absent, malformed or lacks RegistrationName.
     *
     * @return array{legal_name: string, trade_name: ?string}|null
     */
    public static function issuerFromXml(string $xml): ?array
    {
        if (trim($xml) === '') {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument;
            if (! @$document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS)) {
                return null;
            }
            $xpath = new \DOMXPath($document);
            $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');

            $read = static function (string $query) use ($xpath): string {
                $nodes = $xpath->query($query);

                return $nodes !== false && $nodes->length > 0
                    ? trim((string) $nodes->item(0)?->textContent)
                    : '';
            };

            $base = '/*[1]/cac:AccountingSupplierParty/cac:Party';
            $legalName = $read($base.'/cac:PartyLegalEntity/cbc:RegistrationName');
            if ($legalName === '') {
                return null;
            }

            $rawTrade = $read($base.'/cac:PartyName/cbc:Name');

            return [
                'legal_name' => $legalName,
                'trade_name' => self::tradeName($rawTrade, $legalName),
            ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @param array<int, string> $commands @param array<string, mixed> $data */
    private function drawHeader(array &$commands, array $data): float
    {
        // With a logo, it sits on the left of the header and the issuer's data moves to its right.
        $logo = $data['logo'] ?? null;
        $x = self::LEFT;
        if ($logo !== null) {
            $scale = min(self::LOGO_BOX_WIDTH / $logo['width'], self::LOGO_BOX_HEIGHT / $logo['height']);
            $width = $logo['width'] * $scale;
            $height = $logo['height'] * $scale;
            $commands[] = sprintf('q %.2f 0 0 %.2f %.2f %.2f cm /Im1 Do Q', $width, $height, self::LEFT, 812 - $height - (self::LOGO_BOX_HEIGHT - $height) / 2);
            $x = self::LEFT + self::LOGO_BOX_WIDTH + 12;
        }
        $wrapWidth = 300 - ($x - self::LEFT);
        $this->text($commands, $x, 801, 'DATOS DEL EMISOR', 8.5, true, self::INK);
        $y = 783;
        $trade = trim((string) ($data['company_trade_name'] ?? ''));
        if ($trade !== '') {
            // The trade name leads, as the business is known; the legal name follows, as SUNAT requires.
            $this->text($commands, $x, $y, $this->wrap($trade, $wrapWidth, 11.5, true)[0], 11.5, true, self::INK);
            $y -= 13;
            $this->text($commands, $x, $y, $this->wrap($data['company_name'], $wrapWidth, 8.5, true)[0], 8.5, true, self::MUTED);
            $y -= 12;
        } else {
            foreach (array_slice($this->wrap($data['company_name'], $wrapWidth, 11.5, true), 0, 2) as $line) {
                $this->text($commands, $x, $y, $line, 11.5, true, self::INK);
                $y -= 14;
            }
        }
        $y -= 3;
        // A credit note already has the RUC in its box, as SUNAT prints it.
        if (! ($data['plain_footer'] ?? false)) {
            $this->text($commands, $x, $y, 'RUC  '.$data['company_ruc'], 9, false, self::INK);
            $y -= 16;
        }
        foreach (array_slice($this->wrap($data['company_address'] ?: 'Domicilio fiscal no registrado', $wrapWidth, 8.5), 0, 2) as $line) {
            $this->text($commands, $x, $y, $line, 8.5, false, self::MUTED);
            $y -= 11;
        }

        $boxLeft = 348;
        $center = $boxLeft + (self::RIGHT - $boxLeft) / 2;
        $this->strokeRect($commands, $boxLeft, 733, self::RIGHT - $boxLeft, 81, self::FRAME, 1.4);
        $titleSize = 12.0;
        while ($titleSize > 9 && $this->width($data['document_name'], $titleSize, true) > self::RIGHT - $boxLeft - 20) {
            $titleSize -= 0.5;
        }
        $this->centerText($commands, $center, 790, $data['document_name'], $titleSize, true, self::INK);
        $this->centerText($commands, $center, 775, $data['box_subtitle'] ?? 'COMPROBANTE DE PAGO', 8, false, self::MUTED);
        $this->centerText($commands, $center, 755, (string) $data['number'], 12.5, true, self::INK);

        return min(718, $y - 4);
    }

    /** @param array<int, string> $commands @param array<string, mixed> $data */
    private function drawDocumentSections(array &$commands, array $data, float $y): float
    {
        $y = $this->drawSectionBar($commands, $y, $data['document_section'] ?? 'DATOS DEL COMPROBANTE', '');
        $rows = $data['document_rows'] ?? [
            [['Fecha de emisión', $data['issue_date']], ['Moneda', $data['currency_label']]],
            [['Tipo de comprobante', $data['document_name']], ['Serie y número', (string) $data['number']]],
        ];
        foreach ($rows as [$left, $right]) {
            $y = $this->drawPairRow($commands, $y, $left, $right);
        }
        $y -= 12;

        $y = $this->drawSectionBar($commands, $y, $data['customer_section'] ?? 'DATOS DEL CLIENTE', '');
        $lines = $this->wrap($data['customer_name'], self::WIDTH - 118, 8.5);
        $height = max(20, count($lines) * 11 + 9);
        $this->strokeRect($commands, self::LEFT, $y - $height, self::WIDTH, $height, self::BORDER, 0.6);
        $this->text($commands, self::LEFT + 10, $y - 13.5, $data['customer_label'], 8, true, self::INK);
        foreach ($lines as $index => $line) {
            $this->text($commands, self::LEFT + 108, $y - 13.5 - ($index * 11), $line, 8.5, false, self::INK);
        }
        $y = $this->drawPairRow($commands, $y - $height,
            ['Tipo de documento', $data['customer_document_label']], ['Número', $data['customer_document_number']]);

        return $y - 12;
    }

    /**
     * Two label/value pairs side by side.
     *
     * @param array<int, string> $commands @param array{string, string} $left @param array{string, string} $right
     */
    private function drawPairRow(array &$commands, float $top, array $left, array $right): float
    {
        $bottom = $top - 20;
        $middle = self::LEFT + self::WIDTH / 2;
        $this->strokeRect($commands, self::LEFT, $bottom, self::WIDTH, 20, self::BORDER, 0.6);
        $this->line($commands, $middle, $bottom, $middle, $top, self::BORDER, 0.6);
        foreach ([[self::LEFT, $left], [$middle, $right]] as [$x, [$label, $value]]) {
            $this->text($commands, $x + 10, $top - 13.5, $label, 8, true, self::INK);
            $this->text($commands, $x + 108, $top - 13.5, $this->fit($value, self::WIDTH / 2 - 116, 8.5), 8.5, false, self::INK);
        }

        return $bottom;
    }

    /** @param array<int, string> $commands */
    private function drawSectionBar(array &$commands, float $top, string $title, string $note): float
    {
        $this->fillRect($commands, self::LEFT, $top - 18, self::WIDTH, 18, self::BAR);
        $this->text($commands, self::LEFT + 10, $top - 12.5, $title, 8.5, true, self::INK);
        if ($note !== '') {
            $this->rightText($commands, self::RIGHT - 10, $top - 12.5, $note, 7.5, false, self::MUTED);
        }

        return $top - 18;
    }

    /** @param array<int, string> $commands */
    private function drawItemsHeader(array &$commands, float $top): float
    {
        $bottom = $top - 22;
        [$number, $quantity, $description, $price] = self::COLUMN_EDGES;
        $this->fillRect($commands, self::LEFT, $bottom, self::WIDTH, 22, self::BAR);
        $this->strokeRect($commands, self::LEFT, $bottom, self::WIDTH, 22, self::BORDER, 0.6);
        foreach (self::COLUMN_EDGES as $edge) {
            $this->line($commands, $edge, $bottom, $edge, $top, self::BORDER, 0.6);
        }
        $baseline = $top - 14;
        $this->centerText($commands, (self::LEFT + $number) / 2, $baseline, 'N.º', 7.5, true, self::INK);
        $this->rightText($commands, $quantity - 8, $baseline, 'CANT.', 7.5, true, self::INK);
        $this->text($commands, $quantity + 8, $baseline, 'DESCRIPCIÓN', 7.5, true, self::INK);
        $this->rightText($commands, $price - 8, $baseline, 'P. UNIT.', 7.5, true, self::INK);
        $this->rightText($commands, self::RIGHT - 8, $baseline, 'IMPORTE', 7.5, true, self::INK);

        return $bottom;
    }

    /**
     * @param array<int, string> $commands @param array<string, string> $item @param array<int, string> $lines
     */
    private function drawItemRow(array &$commands, float $top, int $index, array $item, array $lines, float $height): float
    {
        $bottom = $top - $height;
        [$number, $quantity, $description, $price] = self::COLUMN_EDGES;
        if ($index % 2 === 1) {
            $this->fillRect($commands, self::LEFT, $bottom, self::WIDTH, $height, self::ZEBRA);
        }
        $this->line($commands, self::LEFT, $bottom, self::RIGHT, $bottom, self::BORDER, 0.5);
        foreach ([self::LEFT, ...self::COLUMN_EDGES, self::RIGHT] as $edge) {
            $this->line($commands, $edge, $bottom, $edge, $top, self::BORDER, 0.6);
        }
        $baseline = $top - 14.5;
        $this->centerText($commands, (self::LEFT + $number) / 2, $baseline, (string) ($index + 1), 8.5, false, self::INK);
        $this->rightText($commands, $quantity - 8, $baseline, $item['quantity'], 8.5, false, self::INK);
        foreach ($lines as $lineIndex => $line) {
            $this->text($commands, $quantity + 8, $baseline - ($lineIndex * 11), $line, 8.5, false, self::INK);
        }
        $this->rightText($commands, $price - 8, $baseline, $item['unit_price'], 8.5, false, self::INK);
        $this->rightText($commands, self::RIGHT - 8, $baseline, $item['total'], 8.5, false, self::INK);

        return $bottom;
    }

    /** @param array<string, mixed> $data */
    private function paymentRows(array $data): array
    {
        if (isset($data['condition_rows'])) {
            return $data['condition_rows'];
        }
        $rows = [['Forma de pago', $data['payment_method']]];
        if ($data['outstanding'] !== null) {
            $rows[] = ['Saldo pendiente', $data['outstanding']];
        }
        foreach ($data['installments'] as $index => $installment) {
            $rows[] = ['Cuota '.($index + 1).' - Vencimiento', $installment['due_date'].'  ·  '.$installment['amount']];
        }

        return $rows;
    }

    /** @param array<string, mixed> $data */
    private function summaryBodyHeight(array $data): float
    {
        return max(70, count($this->paymentRows($data)) * 16 + 12, 34 + count($this->summaryRows($data)) * 16);
    }

    /** @param array<string, mixed> $data @return array<int, array{string, string}> */
    private function summaryRows(array $data): array
    {
        return $data['summary_rows'] ?? [['Subtotal', $data['subtotal']], ['IGV (18%)', $data['igv']]];
    }

    /** @param array<string, mixed> $data @return array<int, string> */
    private function notesLines(array $data): array
    {
        $notes = trim((string) ($data['notes'] ?? ''));

        return $notes === '' ? [] : array_slice($this->wrap('Observaciones: '.$notes, self::WIDTH - 10, 8.5), 0, 8);
    }

    /** @param array<string, mixed> $data */
    private function summaryHeight(array $data): float
    {
        $notes = count($this->notesLines($data));

        return 18 + $this->summaryBodyHeight($data) + 16 + count($this->wordsLines($data)) * 11 + ($notes ? 6 + $notes * 11 : 0);
    }

    /** @param array<string, mixed> $data @return array<int, string> */
    private function wordsLines(array $data): array
    {
        return $this->wrap($data['amount_in_words'], self::WIDTH - 10, 8);
    }

    /** @param array<int, string> $commands @param array<string, mixed> $data */
    private function drawSummary(array &$commands, float $top, array $data): void
    {
        $body = $this->summaryBodyHeight($data);
        $bottom = $top - 18 - $body;
        $leftWidth = 293;
        $rightLeft = self::LEFT + $leftWidth + 9;
        $rightWidth = self::RIGHT - $rightLeft;

        foreach ([[self::LEFT, $leftWidth, $data['conditions_title'] ?? 'CONDICIONES DE PAGO'], [$rightLeft, $rightWidth, 'RESUMEN DE IMPORTES']] as [$x, $width, $title]) {
            $this->fillRect($commands, $x, $top - 18, $width, 18, self::BAR);
            $this->text($commands, $x + 10, $top - 12.5, $title, 8.5, true, self::INK);
            $this->strokeRect($commands, $x, $bottom, $width, $body + 18, self::BORDER, 0.6);
        }

        $y = $top - 18 - 16;
        foreach ($this->paymentRows($data) as [$label, $value]) {
            $this->text($commands, self::LEFT + 10, $y, $label, 8, true, self::INK);
            $this->text($commands, self::LEFT + 123, $y, $this->fit($value, $leftWidth - 133, 8.5), 8.5, false, self::INK);
            $y -= 16;
        }

        $y = $top - 18 - 16;
        $right = self::RIGHT - 10;
        foreach ($this->summaryRows($data) as [$label, $value]) {
            $this->text($commands, $rightLeft + 10, $y, $label, 8.5, false, self::INK);
            $this->rightText($commands, $right, $y, $value, 8.5, true, self::INK);
            $y -= 16;
        }
        $this->line($commands, $rightLeft + 10, $y + 8, $right, $y + 8, self::BORDER, 0.8);
        $this->text($commands, $rightLeft + 10, $y - 10, 'TOTAL', 10.5, true, self::INK);
        $this->rightText($commands, $right, $y - 10, $data['total'], 13, true, self::INK);

        $y = $bottom - 16;
        foreach ($this->wordsLines($data) as $line) {
            $this->text($commands, self::LEFT, $y, $line, 8, true, self::INK);
            $y -= 11;
        }
        $notes = $this->notesLines($data);
        if ($notes !== []) {
            $y -= 6;
            foreach ($notes as $line) {
                $this->text($commands, self::LEFT, $y, $line, 8.5, false, self::INK);
                $y -= 11;
            }
        }
    }

    /**
     * @param array<int, string> $commands @param array<string, mixed> $data
     * @param array<int, array<int, bool>>|null $qr
     */
    private function drawFooter(array &$commands, array $data, int $page, int $pages, ?array $qr = null): void
    {
        if ($data['plain_footer'] ?? false) {
            // The operator asked for a credit note without disclaimers; the QR is what SUNAT needs to check it.
            if ($pages > 1) {
                $this->text($commands, self::LEFT, 38, 'Página '.$page.' de '.$pages, 6.5, false, self::MUTED);
            }
            if ($qr !== null && $page === $pages) {
                $commands[] = QrCodeEncoder::pdfCommands($qr, self::RIGHT - self::QR_SIZE, 98, self::QR_SIZE / count($qr));
            }

            return;
        }
        if ($qr !== null) {
            $this->drawFooterWithQr($commands, $data, $page, $pages, $qr);

            return;
        }
        if (isset($data['footer_note'])) {
            $this->line($commands, self::LEFT, 54, self::RIGHT, 54, self::BORDER, 0.6);
            $this->text($commands, self::LEFT, 42, (string) $data['footer_note'], 7, false, self::MUTED);
            $this->rightText($commands, self::RIGHT, 42, 'Página '.$page.' de '.$pages, 7, false, self::MUTED);

            return;
        }
        $this->line($commands, self::LEFT, 54, self::RIGHT, 54, self::BORDER, 0.6);
        $status = $data['accepted'] ? ' · Aceptada por SUNAT' : '';
        $this->text($commands, self::LEFT, 42, 'Representación impresa de la '.$data['legend'].$status, 7, false, self::MUTED);
        $this->rightText($commands, self::RIGHT, 42, 'Página '.$page.' de '.$pages, 7, false, self::MUTED);
        $validation = 'Consulte su validez en SUNAT: ww3.sunat.gob.pe/ol-ti-itconsvalicpe';
        $this->text($commands, self::LEFT, 31, ($data['digest'] ? 'Valor resumen: '.$data['digest'].'  ·  ' : '').$validation, 6.5, false, self::MUTED);
    }

    /**
     * Footer of a document with QR: legal text on the left, the code at the bottom right of
     * the last page, in black over white with a quiet zone well above the 1 mm minimum.
     *
     * @param array<int, string> $commands @param array<string, mixed> $data @param array<int, array<int, bool>> $qr
     */
    private function drawFooterWithQr(array &$commands, array $data, int $page, int $pages, array $qr): void
    {
        $this->line($commands, self::LEFT, 106, self::RIGHT, 106, self::BORDER, 0.6);
        $textRight = self::RIGHT - self::QR_SIZE - 18;
        $status = $data['accepted'] ? ' · Aceptada por SUNAT' : '';
        $this->text($commands, self::LEFT, 88, 'Representación impresa de la '.$data['legend'].$status, 7.5, true, self::INK);
        $y = 75;
        if ($data['digest']) {
            $this->text($commands, self::LEFT, $y, $this->fit('Valor resumen: '.$data['digest'], $textRight - self::LEFT, 6.5), 6.5, false, self::MUTED);
            $y -= 11;
        }
        $this->text($commands, self::LEFT, $y, 'Consulte su validez en SUNAT: ww3.sunat.gob.pe/ol-ti-itconsvalicpe', 6.5, false, self::MUTED);
        $this->text($commands, self::LEFT, 38, 'Página '.$page.' de '.$pages, 7, false, self::MUTED);
        if ($page === $pages) {
            $module = self::QR_SIZE / count($qr);
            $commands[] = QrCodeEncoder::pdfCommands($qr, self::RIGHT - self::QR_SIZE, 98, $module);
        }
    }

    /**
     * Decodes the logo the bridge sends ({mime, data_base64}). Anything that is not a plain 8-bit
     * grey or RGB JPEG within the size limit is dropped: a document without a logo is better than
     * no document.
     *
     * @return array{bytes: string, width: int, height: int, components: int}|null
     */
    private function logo(mixed $logo): ?array
    {
        if (! is_array($logo) || ($logo['mime'] ?? null) !== 'image/jpeg' || ! is_string($logo['data_base64'] ?? null)) {
            return null;
        }
        $bytes = base64_decode($logo['data_base64'], true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::LOGO_MAX_BYTES || ! str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[2] !== IMAGETYPE_JPEG || ($info['bits'] ?? 8) !== 8 || ! in_array($info['channels'] ?? 0, [1, 3], true)
            || $info[0] < 1 || $info[1] < 1 || max($info[0], $info[1]) > 1200) {
            return null;
        }

        return ['bytes' => $bytes, 'width' => $info[0], 'height' => $info[1], 'components' => $info['channels']];
    }

    /**
     * @param array<int, string> $streams
     * @param array{bytes: string, width: int, height: int, components: int}|null $logo
     */
    private function assemble(array $streams, ?array $logo = null): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $references = [];
        $imageObject = 5 + (count($streams) * 2);
        $xObjects = $logo !== null ? sprintf(' /XObject << /Im1 %d 0 R >>', $imageObject) : '';
        foreach ($streams as $index => $stream) {
            $pageObject = 5 + ($index * 2);
            $references[] = $pageObject.' 0 R';
            $objects[$pageObject] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %d %d] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>%s >> /Contents %d 0 R >>',
                self::PAGE_WIDTH, self::PAGE_HEIGHT, $xObjects, $pageObject + 1);
            $objects[$pageObject + 1] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
        }
        if ($logo !== null) {
            $objects[$imageObject] = sprintf('<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /%s /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>',
                $logo['width'], $logo['height'], $logo['components'] === 1 ? 'DeviceGray' : 'DeviceRGB', strlen($logo['bytes']))."\nstream\n".$logo['bytes']."\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $references).'] /Count '.count($streams).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf."trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";
    }

    /** @param array<int, string> $commands */
    private function fillRect(array &$commands, float $x, float $y, float $width, float $height, array $color): void
    {
        $commands[] = $this->color($color, 'rg').sprintf(' %.2f %.2f %.2f %.2f re f', $x, $y, $width, $height);
    }

    /** @param array<int, string> $commands */
    private function strokeRect(array &$commands, float $x, float $y, float $width, float $height, array $color, float $lineWidth): void
    {
        $commands[] = $this->color($color, 'RG').sprintf(' %.2f w %.2f %.2f %.2f %.2f re S', $lineWidth, $x, $y, $width, $height);
    }

    /** @param array<int, string> $commands */
    private function line(array &$commands, float $x1, float $y1, float $x2, float $y2, array $color, float $lineWidth): void
    {
        $commands[] = $this->color($color, 'RG').sprintf(' %.2f w %.2f %.2f m %.2f %.2f l S', $lineWidth, $x1, $y1, $x2, $y2);
    }

    /** @param array<int, string> $commands */
    private function text(array &$commands, float $x, float $y, string $value, float $size, bool $bold, array $color): void
    {
        $escaped = strtr($this->winAnsi($value), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
        $commands[] = $this->color($color, 'rg').sprintf(' BT %s %.2f Tf 1 0 0 1 %.2f %.2f Tm (%s) Tj ET', $bold ? '/F2' : '/F1', $size, $x, $y, $escaped);
    }

    /** @param array<int, string> $commands */
    private function rightText(array &$commands, float $right, float $y, string $value, float $size, bool $bold, array $color): void
    {
        $this->text($commands, $right - $this->width($value, $size, $bold), $y, $value, $size, $bold, $color);
    }

    /** @param array<int, string> $commands */
    private function centerText(array &$commands, float $center, float $y, string $value, float $size, bool $bold, array $color): void
    {
        $this->text($commands, $center - $this->width($value, $size, $bold) / 2, $y, $value, $size, $bold, $color);
    }

    private function color(array $color, string $operator): string
    {
        return sprintf('%.3f %.3f %.3f %s', $color[0], $color[1], $color[2], $operator);
    }

    private function winAnsi(string $value): string
    {
        $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value);

        return $encoded === false ? (preg_replace('/[^\x20-\x7E]/', '?', $value) ?? '') : $encoded;
    }

    private function width(string $value, float $size, bool $bold): float
    {
        $table = $bold ? self::BOLD_WIDTHS : self::REGULAR_WIDTHS;
        $units = 0;
        foreach (unpack('C*', $this->winAnsi($value)) ?: [] as $byte) {
            $units += match (true) {
                $byte >= 32 && $byte <= 126 => $table[$byte - 32],
                $byte >= 0xC0 => $table[ord(self::ACCENTED_BASES[$byte - 0xC0]) - 32],
                $byte === 0x97 => 1000,
                $byte === 0xB7 => 278,
                $byte === 0xBA => 365,
                $byte === 0xB0 => 400,
                default => 556,
            };
        }

        return $units * $size / 1000;
    }

    /** Shortens a single-line value to the available width. */
    private function fit(string $value, float $maxWidth, float $size, bool $bold = false): string
    {
        if ($this->width($value, $size, $bold) <= $maxWidth) {
            return $value;
        }
        $characters = mb_str_split($value);
        while ($characters !== [] && $this->width(implode('', $characters).'...', $size, $bold) > $maxWidth) {
            array_pop($characters);
        }

        return rtrim(implode('', $characters)).'...';
    }

    /** @return array<int, string> */
    private function wrap(string $value, float $maxWidth, float $size, bool $bold = false): array
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if ($value === '') {
            return [''];
        }
        $lines = [];
        $line = '';
        foreach (explode(' ', $value) as $word) {
            while ($this->width($word, $size, $bold) > $maxWidth) {
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                $piece = '';
                foreach (mb_str_split($word) as $character) {
                    if ($piece !== '' && $this->width($piece.$character, $size, $bold) > $maxWidth) {
                        break;
                    }
                    $piece .= $character;
                }
                $lines[] = $piece;
                $word = mb_substr($word, mb_strlen($piece));
            }
            $candidate = $line === '' ? $word : $line.' '.$word;
            if ($line !== '' && $this->width($candidate, $size, $bold) > $maxWidth) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $candidate;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }
}
