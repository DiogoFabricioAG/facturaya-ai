<?php

namespace Tests\Feature;

use App\Contracts\DocumentExtractor;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoiceSequence;
use App\Services\CompanyApiTokenService;
use App\Services\Sunat\DiagnosticSoapClient;
use Greenter\Zip\ZipFly;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use SoapFault;
use Tests\TestCase;

/** SUNAT's answer to a credit note is lost: never a second note until it is known what happened with the first one. */
class CreditNoteLostResponseTest extends TestCase
{
    use RefreshDatabase;

    private static ?string $certificate = null;

    private FakeSunatWire $wire;

    private Company $company;

    private string $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->mock(DocumentExtractor::class, function ($mock): void {
            $mock->shouldReceive('extract')->andReturn([
                'currency' => 'PEN', 'items' => [['description' => 'Servicio ficticio', 'quantity' => '1', 'unit_price' => '1180.00']], 'warnings' => [],
            ]);
        });
        // Everything up to the SOAP call is the real code; nothing leaves the test.
        $this->wire = new FakeSunatWire;
        $this->app->bind(DiagnosticSoapClient::class, fn ($app, array $with) => new FakeSunatSoapClient($this->wire, $with['wsdl'] ?? ''));
        $this->company = $this->company('20111111111');
        $this->invoice = $this->invoiceFor($this->company);
    }

    private function company(string $ruc): Company
    {
        $company = Company::create([
            'ruc' => $ruc, 'legal_name' => 'Empresa ficticia', 'ubigeo' => '150101',
            'department' => 'LIMA', 'province' => 'LIMA', 'district' => 'LIMA', 'address' => 'Prueba 123',
            'sunat_driver' => 'fake', 'sunat_environment' => 'production', 'default_series' => 'F001',
            'default_credit_note_series' => 'FC01', 'sol_user' => 'FICTICIO', 'sol_password' => 'ficticia',
            'certificate_path' => 'certificates/'.$ruc.'.pem', 'active' => true,
        ]);
        Storage::disk('local')->put($company->certificate_path, Crypt::encryptString(self::$certificate ??= $this->certificate()));

        return $company;
    }

    private function certificate(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $x509 = openssl_csr_sign(openssl_csr_new(['commonName' => 'Ficticia'], $key), null, $key, 30);
        openssl_x509_export($x509, $public);
        openssl_pkey_export($key, $private);

        return $private.$public;
    }

    /** An invoice accepted in demo mode; from then on the company sends to (the fake) SUNAT. */
    private function invoiceFor(Company $company): string
    {
        $this->as($company);
        $draft = $this->postJson('/api/invoice-drafts/import', [
            'document_type' => '01', 'customer_document_type' => '6', 'customer_ruc' => '20222222222',
            'customer_name' => 'Cliente ficticio', 'issue_date' => '2026-11-05', 'tax_mode' => 'included',
            'products_text' => 'Servicio ficticio 1180 soles', 'payment_method' => 'contado',
        ])->assertCreated()->json('data.id');
        $invoice = $this->postJson('/api/invoice-drafts/'.$draft.'/issue')->assertCreated()->json('data.id');
        $company->update(['sunat_driver' => 'greenter']);

        return $invoice;
    }

    private function as(Company $company): void
    {
        $this->flushHeaders()->withToken(app(CompanyApiTokenService::class)->create($company, 'Pruebas')['plain_text']);
    }

    private function note(string $key, string $amount = '118.00', array $changes = [])
    {
        return $this->withHeader('Idempotency-Key', $key)->postJson('/api/invoices/'.$this->invoice.'/credit-notes', [
            'issue_date' => '2026-11-10', 'reason_code' => '09', 'reason_description' => 'Acuerdo con el cliente',
            ...($amount === '' ? [] : ['amount' => $amount]), ...$changes,
        ]);
    }

    private function loseFirstNote(): CreditNote
    {
        $this->wire->sendBill[] = new SoapFault('HTTP', 'Error Fetching http headers');
        $this->note('clave-1')->assertStatus(503)
            ->assertJsonPath('code', 'credit_note_pending_verification')
            ->assertJsonPath('credit_note.number', 'FC01-00000001')
            ->assertJsonPath('credit_note.status', 'unknown');

        return CreditNote::firstOrFail();
    }

    private static function cdr(string $code): string
    {
        return (new ZipFly)->compress('R-ficticio.xml', '<?xml version="1.0"?><ar:ApplicationResponse xmlns:ar="urn:oasis:names:specification:ubl:schema:xsd:ApplicationResponse-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"><cac:DocumentResponse><cac:Response><cbc:ReferenceID>FC01-1</cbc:ReferenceID><cbc:ResponseCode>'.$code.'</cbc:ResponseCode><cbc:Description>Respuesta ficticia</cbc:Description></cac:Response></cac:DocumentResponse></ar:ApplicationResponse>');
    }

    private static function bill(string $code = '0'): object
    {
        return (object) ['applicationResponse' => self::cdr($code)];
    }

    private static function answer(string $code, string $message, ?string $cdr = null): object
    {
        return (object) ['statusCdr' => (object) array_filter(['statusCode' => $code, 'statusMessage' => $message, 'content' => $cdr])];
    }

    private static function missing(): object
    {
        return self::answer('0011', 'El comprobante de pago electrónico no existe');
    }

    #[DataProvider('ambiguousAnswers')]
    public function test_timeout_after_sending_another_key_neither_creates_nor_sends_a_second_note(mixed $answer): void
    {
        $this->wire->sendBill[] = $answer;
        $this->note('clave-1')->assertStatus(503)->assertJsonPath('code', 'credit_note_pending_verification');

        foreach (['clave-1', 'clave-2'] as $key) {
            $this->wire->getStatusCdr[] = new SoapFault('HTTP', 'Could not connect to host');
            $this->note($key)->assertStatus(503)->assertJsonPath('code', 'credit_note_pending_verification')->assertHeader('Content-Type', 'application/json');
        }
        // Not even for the balance that is left, or the whole invoice.
        $this->wire->getStatusCdr = [self::answer('0100', 'El sistema no puede responder'), self::answer('0100', 'El sistema no puede responder')];
        $this->note('clave-3', '50.00')->assertStatus(503);
        $this->note('clave-4', '', ['reason_code' => '01'])->assertStatus(503);

        $this->assertSame(['FC01-1'], $this->wire->sent());
        $this->assertSame('unknown', CreditNote::sole()->status);
        $this->assertContains('unknown', CreditNote::ACTIVE_STATUSES);
        $this->assertSame(2, (int) InvoiceSequence::where('series', 'FC01')->value('next_number'));
    }

    public static function ambiguousAnswers(): iterable
    {
        yield 'timeout' => [new SoapFault('HTTP', 'Error Fetching http headers')];
        yield 'HTTP 503 with digits' => [new SoapFault('HTTP', '503 Service Unavailable')];
        yield 'SUNAT cannot answer' => [new SoapFault('soap-env:Server.0130', 'El sistema no puede responder su solicitud')];
        yield 'answer without CDR' => [(object) ['applicationResponse' => '']];
        yield 'unreadable CDR' => [(object) ['applicationResponse' => 'no es un zip']];
        yield 'CDR without a code' => [self::bill('')];
    }

    public function test_sunat_confirms_it_was_accepted_and_it_is_not_sent_again(): void
    {
        $first = $this->loseFirstNote();
        $this->wire->getStatusCdr[] = self::answer('0004', 'La constancia existe', self::cdr('0'));

        $this->note('clave-2')->assertCreated()
            ->assertJsonPath('data.id', $first->id)
            ->assertJsonPath('data.status', 'accepted');
        $this->assertSame(['FC01-1'], $this->wire->sent());
        $this->assertSame([['rucComprobante' => '20111111111', 'tipoComprobante' => '07', 'serieComprobante' => 'FC01', 'numeroComprobante' => 1]], $this->wire->consulted());
        $first->refresh();
        Storage::disk('local')->assertExists($first->cdr_path);
        Storage::disk('local')->assertExists($first->xml_path);
        // A late retry of the same request gets the same note, and another one is now possible.
        $this->note('clave-3')->assertCreated()->assertJsonPath('data.id', $first->id);
        $this->wire->sendBill[] = self::bill();
        $this->note('clave-4', '100.00')->assertCreated()->assertJsonPath('data.number', 'FC01-00000002');
    }

    public function test_sunat_confirms_it_does_not_exist_and_the_same_number_is_sent_again(): void
    {
        $first = $this->loseFirstNote();
        $this->wire->getStatusCdr[] = self::missing();
        $this->wire->sendBill[] = self::bill();

        $this->note('clave-2', changes: ['issue_date' => '2026-11-11'])->assertCreated()
            ->assertJsonPath('data.id', $first->id)
            ->assertJsonPath('data.number', 'FC01-00000001')
            ->assertJsonPath('data.issue_date', '2026-11-10')
            ->assertJsonPath('data.status', 'accepted');
        $this->assertSame(['FC01-1', 'FC01-1'], $this->wire->sent());
        $this->assertSame(1, CreditNote::count());
    }

    public function test_the_second_delivery_answered_as_already_registered_stays_blocked(): void
    {
        $this->loseFirstNote();
        $this->wire->getStatusCdr[] = self::missing();
        $this->wire->sendBill[] = new SoapFault('soap-env:Client.1033', 'El comprobante fue registrado previamente con otros datos');
        $this->note('clave-2')->assertStatus(503);

        $this->wire->getStatusCdr[] = self::answer('0004', 'La constancia existe', self::cdr('0'));
        $this->note('clave-3')->assertCreated()->assertJsonPath('data.number', 'FC01-00000001');
        $this->assertSame(1, CreditNote::count());
    }

    public function test_a_different_note_waits_until_the_lost_one_cannot_arrive_late(): void
    {
        $this->loseFirstNote();
        $this->wire->getStatusCdr = [self::missing(), self::missing()];
        $this->note('clave-2', '50.00')->assertStatus(503);

        $this->travel(6)->minutes();
        $this->wire->sendBill[] = self::bill();
        $this->note('clave-3', '50.00')->assertCreated()->assertJsonPath('data.number', 'FC01-00000002');
        $this->assertSame(['error', 'accepted'], CreditNote::orderBy('correlative')->pluck('status')->all());
    }

    #[DataProvider('uselessConsultations')]
    public function test_the_consultation_fails_and_the_note_stays_blocked(mixed $answer): void
    {
        $this->loseFirstNote();
        $this->travel(1)->hours();
        $this->wire->getStatusCdr[] = $answer;

        $this->note('clave-2')->assertStatus(503)->assertJsonPath('code', 'credit_note_pending_verification');
        $this->assertSame(['FC01-1'], $this->wire->sent());
        $this->assertSame('unknown', CreditNote::sole()->status);
    }

    public static function uselessConsultations(): iterable
    {
        yield 'no connection' => [new SoapFault('HTTP', 'Could not connect to host')];
        yield 'wrong password' => [new SoapFault('ns0:0103', 'El Usuario ingresado no existe')];
        yield 'another code' => [self::answer('0010', 'Solo se puede consultar series que empiezan con F')];
        yield 'accepted without its CDR' => [self::answer('0001', 'El comprobante existe y está aceptado')];
        yield 'unreadable CDR' => [self::answer('0004', 'La constancia existe', 'no es un zip')];
        yield 'empty' => [(object) []];
    }

    #[DataProvider('definitiveRejections')]
    public function test_a_definitive_rejection_frees_the_balance_for_another_note(mixed $answer, string $status): void
    {
        $this->wire->sendBill = [$answer, self::bill()];
        $this->note('clave-1', '', ['reason_code' => '01'])->assertCreated()->assertJsonPath('data.status', $status);
        $this->note('clave-2', '', ['reason_code' => '01'])->assertCreated()
            ->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.number', 'FC01-00000002');
        $this->assertSame([], $this->wire->consulted());
    }

    public static function definitiveRejections(): iterable
    {
        yield 'CDR' => [self::bill('2335'), 'rejected'];
        yield 'no permission' => [new SoapFault('soap-env:Client.0111', 'No tiene el perfil para enviar'), 'error'];
        yield 'number taken by another document' => [new SoapFault('soap-env:Client.1033', 'Registrado previamente con otros datos'), 'error'];
    }

    public function test_the_consultation_finds_a_rejection_and_frees_the_balance(): void
    {
        $this->loseFirstNote();
        $this->wire->getStatusCdr[] = self::answer('0004', 'La constancia existe', self::cdr('2335'));
        $this->wire->sendBill[] = self::bill();
        $this->note('clave-2')->assertCreated()->assertJsonPath('data.number', 'FC01-00000002');
        $this->assertSame(['rejected', 'accepted'], CreditNote::orderBy('correlative')->pluck('status')->all());
    }

    public function test_a_failure_before_sending_allows_a_retry(): void
    {
        $path = $this->company->certificate_path;
        $this->company->update(['certificate_path' => null]);
        $this->note('clave-1')->assertStatus(422)->assertJsonPath('code', 'credit_note_not_sent');
        $this->company->update(['certificate_path' => $path]);
        Storage::disk('local')->put($path, Crypt::encryptString('no es un certificado'));
        $this->note('clave-1')->assertStatus(422)->assertJsonPath('code', 'credit_note_not_sent');
        $this->assertSame([], $this->wire->sent());

        Storage::disk('local')->put($path, Crypt::encryptString(self::$certificate));
        $this->wire->sendBill[] = self::bill();
        $this->note('clave-1')->assertCreated()->assertJsonPath('data.status', 'accepted');
        $this->assertSame([], $this->wire->consulted());
    }

    public function test_notes_already_in_error_are_verified_before_issuing_another_one(): void
    {
        $old = $this->loseFirstNote();
        // As the previous version stored it, days ago.
        $legacy = fn (string $code) => CreditNote::query()->whereKey($old->id)
            ->update(['status' => 'error', 'sunat_code' => $code, 'updated_at' => now()->subDays(3)]);

        foreach (['HTTP', 'APPLICATION_ERROR', 'CDR', '0130'] as $code) {
            $legacy($code);
            $this->note('bloqueada-'.$code)->assertStatus(503);
            $this->assertSame('unknown', $old->fresh()->status);
        }
        $legacy('HTTP');
        $this->wire->getStatusCdr[] = self::answer('0004', 'La constancia existe', self::cdr('0'));
        $this->note('recuperada')->assertCreated()->assertJsonPath('data.id', $old->id);

        $legacy('0111');
        $this->wire->sendBill[] = self::bill();
        $this->note('rechazada-antes')->assertCreated()->assertJsonPath('data.number', 'FC01-00000002');
    }

    public function test_an_old_lost_note_is_not_sent_again_over_an_accepted_one(): void
    {
        $old = $this->loseFirstNote();
        $old->update(['reason_code' => '01', 'total' => '1180.00', 'status' => 'error', 'sunat_code' => CreditNote::NOT_REGISTERED]);
        $this->wire->sendBill[] = self::bill();
        $this->note('clave-2', '50.00')->assertCreated();
        $this->note('clave-3', '', ['reason_code' => '01'])->assertUnprocessable()->assertJsonValidationErrors('reason_code');
        $this->assertSame(['FC01-1', 'FC01-2'], $this->wire->sent());
    }

    public function test_two_simultaneous_requests_issue_a_single_note(): void
    {
        $second = null;
        $this->wire->sendBill[] = function () use (&$second) {
            // The other request arrives while SUNAT is still answering the first one.
            $second = $this->note('clave-2');

            return self::bill();
        };
        $this->note('clave-1')->assertCreated()->assertJsonPath('data.status', 'accepted');

        $second->assertStatus(503)->assertJsonPath('code', 'credit_note_pending_verification')->assertJsonPath('credit_note.status', 'processing');
        $this->assertSame(['FC01-1'], $this->wire->sent());
        $this->assertSame([], $this->wire->consulted());
        $this->assertSame(1, CreditNote::count());
    }

    public function test_two_simultaneous_retries_send_the_lost_note_once(): void
    {
        $this->loseFirstNote();
        $second = null;
        $this->wire->getStatusCdr[] = function () use (&$second) {
            $second = $this->note('clave-3');

            return self::missing();
        };
        $this->wire->sendBill[] = self::bill();
        $this->note('clave-2')->assertCreated();
        $second->assertStatus(503);
        $this->assertSame(['FC01-1', 'FC01-1'], $this->wire->sent());
    }

    public function test_a_lost_note_of_one_company_does_not_affect_another(): void
    {
        $mine = $this->invoice;
        $this->loseFirstNote();
        $other = $this->company('20333333333');
        $this->invoice = $this->invoiceFor($other);
        $this->wire->sendBill[] = self::bill();
        $this->note('clave-1')->assertCreated()->assertJsonPath('data.number', 'FC01-00000001');

        // The other company can neither see, verify nor retry it.
        $this->invoice = $mine;
        $this->note('clave-2')->assertNotFound();
        $this->assertSame([], $this->wire->consulted());
        $this->assertSame('unknown', Invoice::findOrFail($mine)->creditNotes()->sole()->status);
    }

    public function test_beta_has_no_consultation_and_sends_the_same_number_again(): void
    {
        $this->company->update(['sunat_environment' => 'beta']);
        Invoice::query()->update(['sunat_environment' => 'beta']);
        $this->loseFirstNote();
        $this->wire->sendBill[] = self::bill();
        $this->note('clave-2')->assertCreated()->assertJsonPath('data.number', 'FC01-00000001');
        $this->assertSame([], $this->wire->consulted());
        $this->assertSame(['FC01-1', 'FC01-1'], $this->wire->sent());
    }

    public function test_the_command_verifies_lost_and_abandoned_notes_without_sending_them(): void
    {
        $note = $this->loseFirstNote();
        $this->travel(11)->minutes();
        $this->wire->getStatusCdr[] = self::missing();
        $this->artisan('credit-notes:verify')->assertSuccessful();
        $this->assertSame(['error', CreditNote::NOT_REGISTERED], [$note->fresh()->status, $note->fresh()->sunat_code]);

        // The process died while sending: it is not stuck for ever.
        $note->fresh()->update(['status' => 'processing']);
        $this->artisan('credit-notes:verify')->assertSuccessful();
        $this->assertSame('processing', $note->fresh()->status);
        $this->travel(11)->minutes();
        $this->wire->getStatusCdr[] = self::answer('0004', 'La constancia existe', self::cdr('0'));
        $this->artisan('credit-notes:verify')->assertSuccessful();
        $this->assertSame('accepted', $note->fresh()->status);

        // The one who asked for it retries afterwards: same note.
        $this->note('clave-1')->assertCreated()->assertJsonPath('data.id', $note->id);
        $this->assertSame(['FC01-1'], $this->wire->sent());
    }
}

/** What SUNAT answers, in order: a response, a SoapFault to throw or a callback. */
final class FakeSunatWire
{
    public array $sendBill = [];

    public array $getStatusCdr = [];

    public array $calls = [];

    /** @return list<string> */
    public function sent(): array
    {
        return array_values(array_map(
            fn (array $call): string => preg_replace('/^\d{11}-07-(.+)\.zip$/', '$1', $call[1]['fileName']),
            array_filter($this->calls, fn (array $call): bool => $call[0] === 'sendBill'),
        ));
    }

    public function consulted(): array
    {
        return array_column(array_filter($this->calls, fn (array $call): bool => $call[0] === 'getStatusCdr'), 1);
    }
}

final class FakeSunatSoapClient extends DiagnosticSoapClient
{
    public function __construct(private readonly FakeSunatWire $wire, string $wsdl)
    {
        parent::__construct($wsdl);
    }

    public function call($function, $arguments)
    {
        $this->wire->calls[] = [$function, $arguments['parameters']];
        $answer = array_shift($this->wire->{$function}) ?? new SoapFault('HTTP', 'Unexpected call');
        if ($answer instanceof \Closure) {
            $answer = $answer();
        }

        return $answer instanceof SoapFault ? throw $answer : $answer;
    }
}
