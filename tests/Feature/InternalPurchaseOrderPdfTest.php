<?php

namespace Tests\Feature;

use Tests\TestCase;

final class InternalPurchaseOrderPdfTest extends TestCase
{
    private const TOKEN = 'profile-bridge-test-token';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'company_profile.enabled' => true,
            'company_profile.allow_local_http' => true,
            'company_profile.bridge_token' => self::TOKEN,
        ]);
    }

    /** @return array<string, mixed> */
    private function order(array $overrides = []): array
    {
        return array_replace([
            'company' => ['name' => 'CREACIONES J&D', 'legal_name' => 'CREACIONES J&D', 'ruc' => '10410461248', 'address' => 'RIMAC, LIMA'],
            'number' => 3,
            'issue_date' => '2026-11-15',
            'deliver_by' => '2026-11-20',
            'supplier' => ['name' => 'Textiles Lima S.A.C.', 'ruc' => '20207341241'],
            'lines' => [
                ['description' => 'Polo blanco M', 'quantity' => 50, 'unit_price_cents' => 1200],
                ['description' => 'Polo negro L', 'quantity' => 30, 'unit_price_cents' => 1300],
            ],
            'notes' => 'Entregar en el taller de Rímac.',
        ], $overrides);
    }

    public function test_it_draws_the_purchase_order_for_the_supplier(): void
    {
        $response = $this->postJson('/api/internal/purchase-orders/pdf', $this->order(), ['Authorization' => 'Bearer '.self::TOKEN]);

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $pdf = $response->getContent();
        $encoded = static fn (string $value): string => iconv('UTF-8', 'Windows-1252', $value);
        self::assertStringStartsWith('%PDF-1.4', $pdf);
        // 50 x 12.00 + 30 x 13.00 = 990.00 with IGV included: 838.98 + 151.02.
        foreach (['(OC-000003)', '(ORDEN DE COMPRA)', '(DATOS DEL PROVEEDOR)', '(20207341241)', '(20/11/2026)',
            '(S/ 600.00)', '(S/ 990.00)', '(S/ 838.98)', '(S/ 151.02)'] as $text) {
            self::assertStringContainsString($text, $pdf);
        }
        self::assertStringContainsString($encoded('Observaciones: Entregar en el taller de Rímac.'), $pdf);
        self::assertStringNotContainsString('SUNAT', $pdf);
    }

    public function test_lines_without_a_price_stay_to_be_confirmed(): void
    {
        $order = $this->order(['deliver_by' => null, 'lines' => [
            ['description' => 'Polo blanco M', 'quantity' => 50, 'unit_price_cents' => 1200],
            ['description' => 'Tela pique', 'quantity' => 10, 'unit_price_cents' => null],
        ]]);

        $pdf = $this->postJson('/api/internal/purchase-orders/pdf', $order, ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertOk()->getContent();

        foreach (['(Por confirmar)', '(A coordinar)', '(S/ 600.00)'] as $text) {
            self::assertStringContainsString($text, $pdf);
        }
        self::assertStringContainsString('(Monto por confirmar con el proveedor)', $pdf);
    }

    public function test_a_supplier_who_is_a_person_shows_the_dni(): void
    {
        $order = $this->order(['supplier' => ['name' => 'Nelson Carrera', 'ruc' => null, 'dni' => '12345678']]);

        $pdf = $this->postJson('/api/internal/purchase-orders/pdf', $order, ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertOk()->getContent();

        foreach (['(Tipo de documento)', '(DNI)', '(12345678)'] as $text) {
            self::assertStringContainsString($text, $pdf);
        }
        self::assertStringNotContainsString('(RUC)', $pdf);
    }

    public function test_the_ruc_wins_when_the_supplier_has_both(): void
    {
        $order = $this->order(['supplier' => ['name' => 'Textiles Lima S.A.C.', 'ruc' => '20207341241', 'dni' => '12345678']]);

        $pdf = $this->postJson('/api/internal/purchase-orders/pdf', $order, ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertOk()->getContent();

        self::assertStringContainsString('(20207341241)', $pdf);
        self::assertStringNotContainsString('(12345678)', $pdf);
    }

    public function test_a_supplier_without_a_document_keeps_the_dash(): void
    {
        $order = $this->order(['supplier' => ['name' => 'Sin documento']]);

        $pdf = $this->postJson('/api/internal/purchase-orders/pdf', $order, ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertOk()->getContent();

        self::assertStringContainsString('(Tipo de documento)', $pdf);
        self::assertStringNotContainsString('(DNI)', $pdf);
        self::assertStringNotContainsString('(RUC)', $pdf);
    }

    public const LOGO_GRAY = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAoHBwgHBgoICAgLCgoLDhgQDg0NDh0VFhEYIx8lJCIfIiEmKzcvJik0KSEiMEExNDk7Pj4+JS5ESUM8SDc9Pjv/wAALCAAeACgBAREA/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/9oACAEBAAA/APX4ovs3k21tbwxWkcRUBDt8vGAqqoGNuM9xjA4OeCKL7N5NtbW8MVpHEVAQ7fLxgKqqBjbjPcYwODngii+zeTbW1vDFaRxFQEO3y8YCqqgY24z3GMDg54Iovs3k21tbwxWkcRUBDt8vGAqqoGNuM9xjA4OeCKL7N5NtbW8MVpHEVAQ7fLxgKqqBjbjPcYwODngii+zeTbW1vDFaRxFQEO3y8YCqqgY24z3GMDg54Iovs3k21tbwxWkcRUBDt8vGAqqoGNuM9xjA4OeCKL7N5NtbW8MVpHEVAQ7fLxgKqqBjbjPcYwODngii+zeTbW1vDFaRxFQEO3y8YCqqgY24z3GMDg54Iovs3k21tbwxWkcRUBDt8vGAqqoGNuM9xjA4OeCKL7N5NtbW8MVpHEVAQ7fLxgKqqBjbjPcYwODngii+zeTbW1vDFaRxFQEO3y8YCqqgY24z3GMDg54Iovs3k21tbwxWkcRUBDt8vGAqqoGNuM9xjA4OeCKL7N5NtbW8MVpHEVAQ7fLxgKqqBjbjPcYwODngii+zeTbW1vDFaRxFQEO3y8YCqqgY24z3GMDg54Iovs3k21tbwxWkcRUBDt8vGAqqoGNuM9xjA4OeCKL7N5NtbW8MVpHEVAQ7fLxgKqqBjbjPcYwODngii+zeTbW1vDFaRxFQEO3y8YCqqgY24z3GMDg54Iovs3k21tbwxWkcRUBDt8vGAqqoGNuM9xjA4OeCKL7N5NtbW8MVpHEVAQ7fLxgKqqBjbjPcYwODnj//2Q==';

    private const LOGO_RGB = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAoHBwgHBgoICAgLCgoLDhgQDg0NDh0VFhEYIx8lJCIfIiEmKzcvJik0KSEiMEExNDk7Pj4+JS5ESUM8SDc9Pjv/2wBDAQoLCw4NDhwQEBw7KCIoOzs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozv/wAARCAAeACgDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwD2COP7P5NvbwRR2sce0BTt2YwFVVAxjGe4xgcHPBHH9n8m3t4Io7WOPaAp27MYCqqgYxjPcYwODngjj+z+Tb28EUdrHHtAU7dmMBVVQMYxnuMYHBzwRx/Z/Jt7eCKO1jj2gKduzGAqqoGMYz3GMDg54ACOP7P5NvbwRR2sce0BTt2YwFVVAxjGe4xgcHPBHH9n8m3t4Io7WOPaAp27MYCqqgYxjPcYwODngjj+z+Tb28EUdrHHtAU7dmMBVVQMYxnuMYHBzwRx/Z/Jt7eCKO1jj2gKduzGAqqoGMYz3GMDg54ACOP7P5NvbwRR2sce0BTt2YwFVVAxjGe4xgcHPBRHH9n8m3t4Io7WOPaAp27MYCqqgYxjPcYwODngoAI4/s/k29vBFHaxx7QFO3ZjAVVUDGMZ7jGBwc8Ecf2fybe3gijtY49oCnbsxgKqqBjGM9xjA4OeCOP7P5NvbwRR2sce0BTt2YwFVVAxjGe4xgcHPBHH9n8m3t4Io7WOPaAp27MYCqqgYxjPcYwODngAI4/s/k29vBFHaxx7QFO3ZjAVVUDGMZ7jGBwc8Ecf2fybe3gijtY49oCnbsxgKqqBjGM9xjA4OeCOP7P5NvbwRR2sce0BTt2YwFVVAxjGe4xgcHPBHH9n8m3t4Io7WOPaAp27MYCqqgYxjPcYwODngAI4/s/k29vBFHaxx7QFO3ZjAVVUDGMZ7jGBwc8FEcf2fybe3gijtY49oCnbsxgKqqBjGM9xjA4OeCgD/9k=';

    private const LOGO_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAADElEQVR4nGNgGB4AAADIAAGtQHYiAAAAAElFTkSuQmCC';

    /** @return array<string, mixed> */
    private function withLogo(string $base64, string $mime = 'image/jpeg'): array
    {
        $order = $this->order();
        $order['company']['logo'] = ['mime' => $mime, 'data_base64' => $base64];

        return $order;
    }

    /** @param array<string, mixed> $order */
    private function pdf(array $order): string
    {
        return $this->postJson('/api/internal/purchase-orders/pdf', $order, ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertOk()->getContent();
    }

    /** Every xref entry must point at its object: an image stream is binary and easy to miscount. */
    private function assertXrefIsConsistent(string $pdf): void
    {
        preg_match('/startxref\n(\d+)\n%%EOF$/', $pdf, $start);
        self::assertNotEmpty($start);
        self::assertStringStartsWith('xref', substr($pdf, (int) $start[1], 4));
        preg_match_all('/^(\d{10}) 00000 n $/m', substr($pdf, (int) $start[1]), $offsets);
        self::assertNotEmpty($offsets[1]);
        foreach ($offsets[1] as $index => $offset) {
            self::assertStringStartsWith(($index + 1).' 0 obj', substr($pdf, (int) $offset, 12));
        }
    }

    public function test_a_grey_jpeg_logo_is_drawn_in_the_header(): void
    {
        $pdf = $this->pdf($this->withLogo(self::LOGO_GRAY));

        foreach (['/Subtype /Image', '/Filter /DCTDecode', '/ColorSpace /DeviceGray', '/XObject << /Im1', '/Im1 Do', '/Width 40 /Height 30'] as $text) {
            self::assertStringContainsString($text, $pdf);
        }
        self::assertStringContainsString(base64_decode(self::LOGO_GRAY), $pdf);
        // The issuer's data still reads, now to the right of the logo.
        self::assertStringContainsString('(DATOS DEL EMISOR)', $pdf);
        self::assertStringContainsString('(OC-000003)', $pdf);
        $this->assertXrefIsConsistent($pdf);
    }

    public function test_an_rgb_jpeg_logo_uses_the_rgb_color_space(): void
    {
        $pdf = $this->pdf($this->withLogo(self::LOGO_RGB));

        self::assertStringContainsString('/ColorSpace /DeviceRGB', $pdf);
        $this->assertXrefIsConsistent($pdf);
    }

    public function test_without_a_logo_there_is_no_image_and_the_layout_is_unchanged(): void
    {
        $pdf = $this->pdf($this->order());

        self::assertStringNotContainsString('/Subtype /Image', $pdf);
        self::assertStringNotContainsString('/XObject', $pdf);
        self::assertStringNotContainsString('/Im1 Do', $pdf);
        $this->assertXrefIsConsistent($pdf);
    }

    public function test_a_logo_that_is_not_a_plain_jpeg_is_dropped_but_the_document_still_comes_out(): void
    {
        foreach ([self::LOGO_PNG, base64_encode('not an image at all'), base64_encode("\xFF\xD8\xFF".str_repeat('x', 40))] as $bad) {
            $pdf = $this->pdf($this->withLogo($bad));

            self::assertStringNotContainsString('/Subtype /Image', $pdf);
            self::assertStringContainsString('(ORDEN DE COMPRA)', $pdf);
        }
    }

    public function test_a_logo_with_another_mime_or_over_the_limit_is_rejected(): void
    {
        $headers = ['Authorization' => 'Bearer '.self::TOKEN];
        $this->postJson('/api/internal/purchase-orders/pdf', $this->withLogo(self::LOGO_GRAY, 'image/png'), $headers)->assertUnprocessable();
        $this->postJson('/api/internal/purchase-orders/pdf', $this->withLogo(str_repeat('A', 273_069)), $headers)->assertUnprocessable();
        $this->postJson('/api/internal/purchase-orders/pdf', $this->withLogo(''), $headers)->assertUnprocessable();
    }

    public function test_it_requires_the_internal_token_and_a_valid_order(): void
    {
        $this->postJson('/api/internal/purchase-orders/pdf', $this->order())->assertUnauthorized();
        $this->postJson('/api/internal/purchase-orders/pdf', $this->order(['lines' => []]), ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertUnprocessable();
        $this->postJson('/api/internal/purchase-orders/pdf', $this->order(['supplier' => ['name' => 'X', 'ruc' => '123']]), ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertUnprocessable();
        $this->postJson('/api/internal/purchase-orders/pdf', $this->order(['supplier' => ['name' => 'X', 'dni' => '1234567']]), ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertUnprocessable();
    }
}
