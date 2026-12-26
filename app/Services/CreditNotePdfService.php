<?php

namespace App\Services;

use App\Models\CreditNote;
use Illuminate\Support\Facades\Storage;

final class CreditNotePdfService
{
    private const PAGE_WIDTH = 595;

    private const PAGE_HEIGHT = 842;

    private const LAST_PAGE_CONTENT_FLOOR = 250;

    private const BLACK = [0.0, 0.0, 0.0];

    private const GRAY = [0.35, 0.35, 0.35];

    private const LINE = [0.65, 0.65, 0.65];

    /** QR side in points (about 23 mm); it sits at the bottom left of the last page, below the detail floor. */
    private const QR_SIZE = 66.0;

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

        $customerName = $draft ? trim((string) $draft->customer_name) : 'Cliente';
        $customerRuc = $draft ? (string) $draft->customer_ruc : '-';
        $customerDocLabel = ($draft?->customer_document_type === '1') ? 'DNI' : 'RUC';

        $data = [
            'number' => $creditNote->number,
            // SUNAT QR (anexo N.° 6, 6.4), from the signed XML.
            'qr' => SunatQrPayload::fromXml($xml),
            'document_type' => '07',
            'document_name' => 'NOTA DE CREDITO ELECTRONICA',
            'series' => (string) $creditNote->series,
            'status' => (string) $creditNote->status,
            'origin_number' => (string) ($invoice?->number ?: '-'),
            'reason_code' => (string) $creditNote->reason_code,
            'reason_description' => (string) $creditNote->reason_description,
            'company_name' => $issuer !== null
                ? $issuer['legal_name']
                : (trim((string) $company->legal_name) ?: 'Empresa emisora'),
            'company_trade_name' => $issuer !== null
                ? $issuer['trade_name']
                : InvoicePdfService::tradeName($company->trade_name ?? null, $company->legal_name),
            'company_ruc' => (string) $company->ruc,
            'company_address' => $this->address($company),
            'customer_name' => $customerName ?: 'Cliente',
            'customer_ruc' => $customerRuc ?: '-',
            'customer_document_label' => $customerDocLabel,
            'issue_date' => optional($creditNote->issue_date)->format('d/m/Y') ?: '-',
            'currency' => (string) ($creditNote->currency ?: 'PEN'),
            'currency_label' => ($creditNote->currency ?: 'PEN') === 'PEN' ? 'SOLES' : (string) ($creditNote->currency ?: 'PEN'),
            'subtotal' => $this->money($creditNote->subtotal),
            'igv' => $this->money($creditNote->igv),
            'total' => $this->money($creditNote->total),
            'items' => $creditNote->items->map(fn ($item): array => [
                'description' => trim(((string) $item->description ?: 'Concepto').$this->newTerms($creditNote)),
                'quantity' => number_format((float) $item->quantity, 3, '.', ''),
                'unit_price' => $this->money($item->unit_price_with_igv ?: $item->entered_unit_price),
                'total' => $this->money($item->line_total),
            ])->values()->all(),
        ];

        return $this->makePdf($data);
    }

    /** The balance and installments a reason 13 note sets; empty for any other reason. */
    private function newTerms(CreditNote $creditNote): string
    {
        if ($creditNote->outstanding_amount === null) {
            return '';
        }
        $text = '. Nuevo saldo pendiente: '.$this->money($creditNote->outstanding_amount).'.';
        foreach ($creditNote->installments ?? [] as $index => $installment) {
            $text .= ' Cuota '.($index + 1).': '.$this->money($installment['amount']).', vence el '
                .date('d/m/Y', strtotime((string) $installment['due_date'])).'.';
        }

        return $text;
    }

    private function money(mixed $value): string
    {
        return 'S/ '.number_format((float) $value, 2, '.', ',');
    }

    private function address(object $company): string
    {
        return trim(implode(', ', array_filter([
            $company->address ?? '',
            $company->district ?? '',
            $company->province ?? '',
            $company->department ?? '',
        ], static fn ($value): bool => trim((string) $value) !== '')));
    }

    /** @param array<string, mixed> $data */
    private function makePdf(array $data): string
    {
        $pages = [];
        $offset = 0;
        $pageIndex = 0;
        do {
            $commands = [];
            $tableTop = $this->drawHeader($commands, $data, $pageIndex === 0);
            [$cursor, $nextOffset] = $this->drawItemsTable(
                $commands,
                $data['items'],
                $tableTop,
                $offset,
                self::LAST_PAGE_CONTENT_FLOOR,
            );
            $lastPage = $nextOffset >= count($data['items']);

            if ($lastPage) {
                $this->drawTotals($commands, $data, $cursor);
                if ($data['qr'] ?? null) {
                    $matrix = (new QrCodeEncoder)->encode((string) $data['qr']);
                    $commands[] = QrCodeEncoder::pdfCommands($matrix, 42, 122, self::QR_SIZE / count($matrix));
                }
            } else {
                $this->text($commands, 42, 74, 'Continua en la siguiente pagina', 8, '/F1', self::GRAY);
            }

            $pages[] = implode("\n", $commands);
            if (! $lastPage && $nextOffset <= $offset) {
                throw new \RuntimeException('credit_note_pdf_item_does_not_fit_page');
            }
            $offset = $nextOffset;
            $pageIndex++;
        } while ($offset < count($data['items']) || $pages === []);

        $pageCount = count($pages);
        foreach ($pages as $index => &$page) {
            $commands = [$page];
            $this->drawFooter($commands, $index + 1, $pageCount);
            $page = implode("\n", $commands);
        }
        unset($page);

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $pageReferences = [];

        foreach ($pages as $index => $stream) {
            $pageObject = 5 + ($index * 2);
            $contentObject = $pageObject + 1;
            $pageReferences[] = $pageObject.' 0 R';
            $objects[$pageObject] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %d %d] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                self::PAGE_WIDTH,
                self::PAGE_HEIGHT,
                $contentObject,
            );
            $objects[$contentObject] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $pageReferences).'] /Count '.count($pages).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        $lastObject = max(array_keys($objects));

        for ($number = 1; $number <= $lastObject; $number++) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number." 0 obj\n".$objects[$number]."\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".($lastObject + 1)."\n0000000000 65535 f \n";

        for ($number = 1; $number <= $lastObject; $number++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$number]);
        }

        $pdf .= "trailer\n<< /Size ".($lastObject + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";

        return $pdf;
    }

    /** @param array<int, string> $commands @param array<string, mixed> $data */
    private function drawHeader(array &$commands, array $data, bool $firstPage): int
    {
        if (! $firstPage) {
            $this->text($commands, 42, 790, 'DETALLE DE LA NOTA - CONTINUACION', 9, '/F2', self::BLACK);

            return 760;
        }

        $this->centerText($commands, self::PAGE_WIDTH / 2, 803, 'NOTA DE CREDITO ELECTRONICA', 16, '/F2', self::BLACK);
        $this->line($commands, 42, 792, 553, 792, self::BLACK, 0.8);

        $this->text($commands, 42, 770, 'DATOS DEL COMPROBANTE:', 9, '/F2', self::BLACK);
        $this->text($commands, 50, 750, 'NUMERO: '.$data['number'], 9, '/F1', self::BLACK);
        $this->text($commands, 305, 750, 'DOC. AFECTADO: '.$data['origin_number'], 9, '/F1', self::BLACK);
        $this->text($commands, 50, 733, 'FECHA DE EMISION: '.$data['issue_date'], 9, '/F1', self::BLACK);
        $this->text($commands, 305, 733, 'MOTIVO: '.$this->shortText($data['reason_description'], 40), 9, '/F1', self::BLACK);

        $this->text($commands, 42, 705, 'DATOS DEL EMISOR:', 9, '/F2', self::BLACK);
        $this->text($commands, 50, 686, 'RUC: '.$data['company_ruc'], 9, '/F1', self::BLACK);
        $this->text($commands, 50, 669, 'NOMBRE O RAZON SOCIAL: '.$this->shortText($data['company_name'], 78), 9, '/F1', self::BLACK);
        $tradeName = trim((string) ($data['company_trade_name'] ?? ''));
        if ($tradeName !== '') {
            $this->text($commands, 50, 653, 'NOMBRE COMERCIAL: '.$this->shortText($tradeName, 80), 9, '/F1', self::BLACK);
            $this->text($commands, 50, 637, 'DOMICILIO FISCAL: '.$this->shortText($data['company_address'] ?: 'No registrado', 82), 9, '/F1', self::BLACK);
        } else {
            $this->text($commands, 50, 652, 'DOMICILIO FISCAL: '.$this->shortText($data['company_address'] ?: 'No registrado', 82), 9, '/F1', self::BLACK);
        }

        $this->text($commands, 42, 624, 'DATOS DEL CLIENTE:', 9, '/F2', self::BLACK);
        $this->text($commands, 50, 605, 'TIPO DE DOCUMENTO: '.$data['customer_document_label'], 9, '/F1', self::BLACK);
        $this->text($commands, 305, 605, 'NUMERO: '.$data['customer_ruc'], 9, '/F1', self::BLACK);
        $this->text($commands, 50, 588, 'NOMBRE / RAZON SOCIAL: '.$this->shortText($data['customer_name'], 74), 9, '/F1', self::BLACK);

        $this->text($commands, 42, 559, 'DETALLE:', 9, '/F2', self::BLACK);

        return 542;
    }

    /** @param array<int, string> $commands @param array<int, array<string, string>> $items
     * @return array{int, int} cursor and offset of the first item for the next page
     */
    private function drawItemsTable(array &$commands, array $items, int $top, int $offset, int $bottomFloor): array
    {
        $headerBottom = $top - 24;
        $this->strokeRect($commands, 42, $headerBottom, 511, 24, self::BLACK, 0.7);
        $this->line($commands, 98, $headerBottom, 98, $top, self::LINE, 0.6);
        $this->line($commands, 410, $headerBottom, 410, $top, self::LINE, 0.6);
        $this->line($commands, 480, $headerBottom, 480, $top, self::LINE, 0.6);
        $this->text($commands, 53, $top - 16, 'CANT.', 8, '/F2', self::BLACK);
        $this->text($commands, 112, $top - 16, 'DESCRIPCION', 8, '/F2', self::BLACK);
        $this->text($commands, 420, $top - 16, 'P. UNIT.', 8, '/F2', self::BLACK);
        $this->text($commands, 490, $top - 16, 'IMPORTE', 8, '/F2', self::BLACK);

        $cursor = $headerBottom - 18;

        $count = count($items);
        for ($index = $offset; $index < $count; $index++) {
            $item = $items[$index];
            $descriptionLines = $this->wrapWords($item['description'], 48);
            $rowHeight = max(24, count($descriptionLines) * 12 + 12);
            $bottom = $cursor - $rowHeight + 6;
            if ($bottom < $bottomFloor && $index > $offset) {
                break;
            }

            foreach ($descriptionLines as $lineIndex => $description) {
                $this->text($commands, 105, $cursor - ($lineIndex * 12), $description, 8, '/F1', self::BLACK);
            }
            $this->text($commands, 50, $cursor, $item['quantity'], 8, '/F1', self::BLACK);
            $this->rightText($commands, 470, $cursor, $item['unit_price'], 8, '/F1', self::BLACK);
            $this->rightText($commands, 545, $cursor, $item['total'], 8, '/F1', self::BLACK);
            $this->line($commands, 42, $bottom, 553, $bottom, self::LINE, 0.6);
            $cursor = $bottom - 1;
        }

        return [$cursor, $index];
    }

    /** @param array<int, string> $commands @param array<string, mixed> $data */
    private function drawTotals(array &$commands, array $data, int $cursor): void
    {
        $boxTop = max($cursor - 10, 140);
        $this->line($commands, 350, $boxTop, 553, $boxTop, self::BLACK, 0.8);
        $this->text($commands, 360, $boxTop - 18, 'OP. GRAVADA:', 9, '/F2', self::BLACK);
        $this->rightText($commands, 545, $boxTop - 18, $data['subtotal'], 9, '/F1', self::BLACK);
        $this->text($commands, 360, $boxTop - 36, 'I.G.V. (18%):', 9, '/F2', self::BLACK);
        $this->rightText($commands, 545, $boxTop - 36, $data['igv'], 9, '/F1', self::BLACK);
        $this->text($commands, 360, $boxTop - 54, 'IMPORTE TOTAL:', 9, '/F2', self::BLACK);
        $this->rightText($commands, 545, $boxTop - 54, $data['total'], 9, '/F2', self::BLACK);
    }

    /** @param array<int, string> $commands */
    private function drawFooter(array &$commands, int $page, int $total): void
    {
        $this->line($commands, 42, 45, 553, 45, self::LINE, 0.6);
        $this->text($commands, 42, 32, 'Representacion impresa de la Nota de Credito Electronica.', 8, '/F1', self::GRAY);
        $this->rightText($commands, 553, 32, sprintf('Pagina %d de %d', $page, $total), 8, '/F1', self::GRAY);
    }

    /**
     * @param  array<int, string>  $commands
     * @param  array<int, float>  $color
     */
    private function text(array &$commands, float $x, float $y, string $text, int $size, string $font, array $color): void
    {
        $commands[] = sprintf('%.2f %.2f %.2f rg', $color[0], $color[1], $color[2]);
        $commands[] = 'BT';
        $commands[] = sprintf('%s %d Tf', $font, $size);
        $commands[] = sprintf('%.2f %.2f Td', $x, $y);
        $commands[] = sprintf('(%s) Tj', $this->escapeText($text));
        $commands[] = 'ET';
    }

    /**
     * @param  array<int, string>  $commands
     * @param  array<int, float>  $color
     */
    private function centerText(array &$commands, float $centerX, float $y, string $text, int $size, string $font, array $color): void
    {
        $approxWidth = strlen($text) * $size * 0.52;
        $x = max(42.0, $centerX - ($approxWidth / 2));
        $this->text($commands, $x, $y, $text, $size, $font, $color);
    }

    /**
     * @param  array<int, string>  $commands
     * @param  array<int, float>  $color
     */
    private function rightText(array &$commands, float $rightX, float $y, string $text, int $size, string $font, array $color): void
    {
        $approxWidth = strlen($text) * $size * 0.52;
        $x = max(42.0, $rightX - $approxWidth);
        $this->text($commands, $x, $y, $text, $size, $font, $color);
    }

    /**
     * @param  array<int, string>  $commands
     * @param  array<int, float>  $color
     */
    private function line(array &$commands, float $x1, float $y1, float $x2, float $y2, array $color, float $width): void
    {
        $commands[] = sprintf('%.2f %.2f %.2f RG', $color[0], $color[1], $color[2]);
        $commands[] = sprintf('%.2f w', $width);
        $commands[] = sprintf('%.2f %.2f m', $x1, $y1);
        $commands[] = sprintf('%.2f %.2f l', $x2, $y2);
        $commands[] = 'S';
    }

    /**
     * @param  array<int, string>  $commands
     * @param  array<int, float>  $color
     */
    private function strokeRect(array &$commands, float $x, float $y, float $w, float $h, array $color, float $width): void
    {
        $commands[] = sprintf('%.2f %.2f %.2f RG', $color[0], $color[1], $color[2]);
        $commands[] = sprintf('%.2f w', $width);
        $commands[] = sprintf('%.2f %.2f %.2f %.2f re', $x, $y, $w, $h);
        $commands[] = 'S';
    }

    private function escapeText(string $text): string
    {
        $text = iconv('UTF-8', 'Windows-1252//TRANSLIT', $text) ?: $text;

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }

    private function shortText(string $text, int $max): string
    {
        return strlen($text) > $max ? substr($text, 0, $max - 3).'...' : $text;
    }

    /** @return array<int, string> */
    private function wrapWords(string $value, int $maxCharacters): array
    {
        $value = trim(preg_replace('/\\s+/u', ' ', $value) ?: '');
        if ($value === '') {
            return [''];
        }

        $words = preg_split('/\\s+/u', $value) ?: [];
        $lines = [];
        $line = '';
        foreach ($words as $word) {
            $characters = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY);
            if ($characters === false) {
                $characters = str_split(iconv('UTF-8', 'UTF-8//IGNORE', $word) ?: '');
            }
            while (count($characters) > $maxCharacters) {
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                $lines[] = implode('', array_slice($characters, 0, $maxCharacters));
                $characters = array_slice($characters, $maxCharacters);
            }
            $part = implode('', $characters);
            $lineCharacters = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($line !== '' && count($lineCharacters) + 1 + count($characters) > $maxCharacters) {
                $lines[] = $line;
                $line = '';
            }
            $line .= ($line === '' ? '' : ' ').$part;
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines === [] ? [''] : $lines;
    }
}
