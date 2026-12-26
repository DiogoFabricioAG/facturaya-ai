<?php

namespace Tests\Feature;

use App\Contracts\DocumentExtractor;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Services\CompanyApiTokenService;
use App\Services\CreditNotePdfService;
use App\Services\Sunat\GreenterSunatGateway;
use DOMDocument;
use DOMXPath;
use Greenter\Xml\Builder\NoteBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/** Credit notes for an amount (SUNAT reasons 04 and 09) and for new payment terms (reason 13). */
class CreditNoteReasonsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        $company = Company::create([
            'ruc' => '20111111111', 'legal_name' => 'Empresa ficticia', 'ubigeo' => '150101',
            'department' => 'LIMA', 'province' => 'LIMA', 'district' => 'LIMA', 'address' => 'Prueba 123',
            'sunat_driver' => 'fake', 'sunat_environment' => 'beta', 'default_series' => 'F001',
            'default_boleta_series' => 'B001', 'default_boleta_credit_note_series' => 'BC01', 'active' => true,
        ]);
        $this->withToken(app(CompanyApiTokenService::class)->create($company, 'Pruebas')['plain_text']);
        $this->mock(DocumentExtractor::class, function ($mock): void {
            $mock->shouldReceive('extract')->andReturn([
                'currency' => 'PEN', 'items' => [['description' => 'Servicio ficticio', 'quantity' => '1', 'unit_price' => '1180.00']], 'warnings' => [],
            ]);
        });
    }

    private function invoice(array $changes = []): string
    {
        $id = $this->postJson('/api/invoice-drafts/import', [
            'document_type' => '01', 'customer_document_type' => '6', 'customer_ruc' => '20222222222',
            'customer_name' => 'Cliente ficticio', 'issue_date' => '2026-11-05', 'tax_mode' => 'included',
            'products_text' => 'Servicio ficticio 1180 soles', 'payment_method' => 'credito',
            'outstanding_amount' => '1180.00', 'installments' => [['due_date' => '2026-12-05', 'amount' => '1180.00']],
            ...$changes,
        ])->assertCreated()->json('data.id');

        return $this->postJson('/api/invoice-drafts/'.$id.'/issue')->assertCreated()->json('data.id');
    }

    private function cashInvoice(array $changes = []): string
    {
        return $this->invoice(['payment_method' => 'contado', 'outstanding_amount' => null, 'installments' => [], ...$changes]);
    }

    private function note(string $invoice, string $reason, array $extra = [])
    {
        return $this->postJson('/api/invoices/'.$invoice.'/credit-notes', [
            'issue_date' => '2026-11-10', 'reason_code' => $reason, 'reason_description' => 'Acuerdo con el cliente', ...$extra,
        ]);
    }

    private const TERMS = ['outstanding_amount' => '1000.00', 'installments' => [
        ['due_date' => '2027-01-15', 'amount' => '400.00'], ['due_date' => '2027-02-15', 'amount' => '600.00'],
    ]];

    private function xml(CreditNote $note): DOMXPath
    {
        $note->load(['items', 'invoice.draft', 'company']);
        $model = (new ReflectionMethod(GreenterSunatGateway::class, 'makeCreditNote'))
            ->invoke(app(GreenterSunatGateway::class), $note, $note->company);
        $doc = new DOMDocument;
        $this->assertTrue($doc->loadXML((new NoteBuilder)->build($model)));
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');

        return $xpath;
    }

    #[DataProvider('amountReasons')]
    public function test_an_amount_note_credits_exactly_the_agreed_total_with_igv(string $reason, string $taxMode): void
    {
        $invoice = $this->cashInvoice(['tax_mode' => $taxMode]);
        $this->note($invoice, $reason, ['amount' => '118.00'])->assertCreated()
            ->assertJsonPath('data.status', 'accepted')
            ->assertJsonPath('data.totals', ['subtotal' => '100.00', 'igv' => '18.00', 'total' => '118.00'])
            ->assertJsonPath('data.outstanding_amount', null);

        $xpath = $this->xml(CreditNote::firstOrFail());
        $this->assertSame($reason, $xpath->evaluate('string(//cac:DiscrepancyResponse/cbc:ResponseCode)'));
        $this->assertSame('118.00', $xpath->evaluate('string(//cac:LegalMonetaryTotal/cbc:PayableAmount)'));
        $this->assertSame('100.00', $xpath->evaluate('string(//cac:CreditNoteLine/cbc:LineExtensionAmount)'));
        $this->assertSame(0.0, $xpath->evaluate('count(//cac:PaymentTerms)'));
    }

    public static function amountReasons(): iterable
    {
        yield 'global discount' => ['04', 'included'];
        yield 'lower value' => ['09', 'included'];
        yield 'lower value on an invoice typed without IGV' => ['09', 'excluded'];
    }

    public function test_amount_notes_never_add_up_to_more_than_the_invoice(): void
    {
        $invoice = $this->cashInvoice();
        $this->note($invoice, '09', ['amount' => '1000.00'])->assertCreated();
        $this->note($invoice, '09', ['amount' => '180.01'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->note($invoice, '01')->assertUnprocessable()->assertJsonValidationErrors('reason_code');
        $this->note($invoice, '09', ['amount' => '180.00'])->assertCreated();
        $this->assertSame(2, CreditNote::count());
    }

    #[DataProvider('invalidAmounts')]
    public function test_invalid_amount_requests_are_rejected_without_a_note(string $reason, array $extra): void
    {
        $this->note($this->cashInvoice(), $reason, $extra)->assertUnprocessable();
        $this->assertSame(0, CreditNote::count());
    }

    public static function invalidAmounts(): iterable
    {
        yield 'no amount and no items' => ['04', []];
        yield 'zero' => ['04', ['amount' => '0.00']];
        yield 'negative' => ['09', ['amount' => '-5.00']];
        yield 'three decimals' => ['09', ['amount' => '5.001']];
        yield 'numeric JSON' => ['09', ['amount' => 5]];
        yield 'amount in an annulment' => ['01', ['amount' => '5.00']];
        yield 'amount in a return by item' => ['07', ['amount' => '5.00']];
        yield 'terms in a discount' => ['04', ['amount' => '5.00', ...self::TERMS]];
        yield 'reason 13 as a JSON number' => ['', ['reason_code' => 13, 'items' => [['invoice_draft_item_id' => 1, 'quantity' => 1, 'unit_price' => 1180]]]];
        yield 'terms on a cash invoice' => ['13', self::TERMS];
    }

    public function test_a_receipt_takes_reason_09_but_not_04(): void
    {
        $receipt = $this->cashInvoice(['document_type' => '03', 'customer_document_type' => '1', 'customer_ruc' => '12345678']);
        $this->note($receipt, '04', ['amount' => '118.00'])->assertUnprocessable()->assertJsonValidationErrors('reason_code');
        $this->note($receipt, '13', self::TERMS)->assertUnprocessable()->assertJsonValidationErrors('reason_code');
        $this->note($receipt, '09', ['amount' => '118.00'])->assertCreated()->assertJsonPath('data.number', 'BC01-00000001');
    }

    public function test_payment_terms_note_follows_the_sunat_rules_of_reason_13(): void
    {
        $invoice = $this->invoice();
        $this->note($invoice, '13', self::TERMS)->assertCreated()
            ->assertJsonPath('data.totals.total', '0.00')
            ->assertJsonPath('data.outstanding_amount', '1000.00')
            ->assertJsonPath('data.installments', self::TERMS['installments']);

        $note = CreditNote::firstOrFail();
        $xpath = $this->xml($note);
        // 3315: the total is zero; 3257 and 3319: the terms are there and add up; 3321: due after the invoice.
        $this->assertSame('0.00', $xpath->evaluate('string(//cac:LegalMonetaryTotal/cbc:PayableAmount)'));
        $this->assertSame('01', $xpath->evaluate('string(//cac:InvoiceDocumentReference/cbc:DocumentTypeCode)'));
        $this->assertSame('Credito', $xpath->evaluate('string(//cac:PaymentTerms[1]/cbc:PaymentMeansID)'));
        $this->assertSame('1000.00', $xpath->evaluate('string(//cac:PaymentTerms[1]/cbc:Amount)'));
        $this->assertSame('Cuota001', $xpath->evaluate('string(//cac:PaymentTerms[2]/cbc:PaymentMeansID)'));
        $this->assertSame('400.00', $xpath->evaluate('string(//cac:PaymentTerms[2]/cbc:Amount)'));
        $this->assertSame('2027-01-15', $xpath->evaluate('string(//cac:PaymentTerms[2]/cbc:PaymentDueDate)'));
        $this->assertSame('Cuota002', $xpath->evaluate('string(//cac:PaymentTerms[3]/cbc:PaymentMeansID)'));
        $this->assertSame(3.0, $xpath->evaluate('count(//cac:PaymentTerms)'));
        $this->assertSame(1.0, $xpath->evaluate('count(//cac:CreditNoteLine)'));
        $this->assertSame('0.00', $xpath->evaluate('string(//cac:CreditNoteLine/cbc:LineExtensionAmount)'));

        $pdf = app(CreditNotePdfService::class)->render($note);
        $this->assertStringContainsString('1,000.00', $pdf);
        $this->assertStringContainsString('15/02/2027', $pdf);
        $this->assertStringContainsString('Ajustes - montos y/o fechas de pago', $pdf);
        $this->assertDoesNotMatchRegularExpression('/Representaci|SUNAT|validez/i', $pdf);
    }

    public function test_the_pdf_is_downloaded_only_for_an_accepted_note_of_the_company(): void
    {
        $data = $this->note($this->invoice(), '04', ['amount' => '118.00'])->assertCreated()->json('data');
        $this->assertStringEndsWith('/api/credit-notes/'.$data['id'].'/files/pdf', $data['files']['pdf']);
        $response = $this->get($data['files']['pdf'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', $response->getContent());
        $this->assertStringContainsString('Descuento global', $response->getContent());

        $note = CreditNote::firstOrFail();
        $other = Company::create([...$note->company->only(['legal_name', 'ubigeo', 'department', 'province', 'district', 'address', 'sunat_driver', 'sunat_environment']), 'ruc' => '20333333333', 'active' => true]);
        $note->update(['status' => 'rejected']);
        $this->get($data['files']['pdf'])->assertNotFound();
        $note->update(['status' => 'accepted']);
        $note->forceFill(['company_id' => $other->id])->save();
        $this->get($data['files']['pdf'])->assertNotFound();
    }

    public function test_new_terms_neither_credit_the_invoice_nor_block_its_annulment(): void
    {
        $invoice = $this->invoice();
        $this->note($invoice, '13', self::TERMS)->assertCreated();
        $this->note($invoice, '13', ['outstanding_amount' => '1180.00', 'installments' => [['due_date' => '2027-03-01', 'amount' => '1180.00']]])->assertCreated();
        $this->note($invoice, '01')->assertCreated()->assertJsonPath('data.totals.total', '1180.00');
        $this->note($invoice, '13', self::TERMS)->assertUnprocessable()->assertJsonValidationErrors('outstanding_amount');
    }

    #[DataProvider('invalidTerms')]
    public function test_invalid_terms_are_rejected_without_a_note(array $changes): void
    {
        $this->note($this->invoice(), '13', [...self::TERMS, ...$changes])->assertUnprocessable();
        $this->assertSame(0, CreditNote::count());
    }

    public static function invalidTerms(): iterable
    {
        yield 'no installments' => [['installments' => []]];
        yield 'wrong sum' => [['outstanding_amount' => '999.99']];
        yield 'more than the invoice' => [['outstanding_amount' => '1180.01', 'installments' => [['due_date' => '2027-01-15', 'amount' => '1180.01']]]];
        yield 'due on the invoice date' => [['installments' => [['due_date' => '2026-11-05', 'amount' => '1000.00']]]];
        yield 'out of order' => [['installments' => [['due_date' => '2027-02-15', 'amount' => '400.00'], ['due_date' => '2027-01-15', 'amount' => '600.00']]]];
        yield 'zero installment' => [['installments' => [['due_date' => '2027-01-15', 'amount' => '0.00'], ['due_date' => '2027-02-15', 'amount' => '1000.00']]]];
        yield 'with an amount' => [['amount' => '5.00']];
        yield 'with items' => [['items' => [['invoice_draft_item_id' => 1, 'quantity' => 1, 'unit_price' => 1]]]];
    }

    public function test_issued_documents_expose_the_new_terms_and_no_returned_products(): void
    {
        $invoice = $this->invoice();
        $this->note($invoice, '13', self::TERMS)->assertCreated();
        $this->note($invoice, '09', ['amount' => '118.00'])->assertCreated();
        $rows = collect($this->getJson('/api/issued-documents?type=07&with_items=1')->assertOk()->json('data'))->keyBy('reason_code');
        $this->assertSame('1000.00', $rows['13']['outstanding_amount']);
        $this->assertSame(self::TERMS['installments'], $rows['13']['installments']);
        $this->assertNull($rows['09']['outstanding_amount']);
        // Neither note returns goods: they must not move stock.
        $this->assertSame([[], []], [$rows['13']['items'], $rows['09']['items']]);
        $this->assertSame('accepted', Invoice::firstOrFail()->status);
    }
}
