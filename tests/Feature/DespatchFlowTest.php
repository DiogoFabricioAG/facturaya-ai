<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Despatch;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\InvoiceSequence;
use App\Services\CompanyApiTokenService;
use App\Services\CompanyCertificateStore;
use App\Services\GreenterDespatchGateway;
use App\Services\GreSendException;
use DOMDocument;
use DOMXPath;
use Greenter\Api;
use Greenter\Sunat\GRE\Api\CpeApiInterface;
use Greenter\Sunat\GRE\ApiException;
use Greenter\Sunat\GRE\Model\CpeResponse;
use Greenter\Model\Response\CdrResponse;
use Greenter\Model\Response\StatusResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DespatchFlowTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-05 10:00:00', 'America/Lima'));
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->company = Company::create(['ruc' => '20111111111', 'legal_name' => 'Empresa ficticia',
            'ubigeo' => '150101', 'department' => 'LIMA', 'province' => 'LIMA', 'district' => 'LIMA',
            'address' => 'Prueba 123', 'sunat_driver' => 'fake', 'sunat_environment' => 'beta', 'default_series' => 'F001', 'active' => true]);
        $this->withToken(app(CompanyApiTokenService::class)->create($this->company, 'Pruebas')['plain_text']);
        $draft = InvoiceDraft::create(['company_id' => $this->company->id, 'document_type' => '01',
            'customer_document_type' => '6', 'customer_ruc' => '20222222222', 'customer_name' => 'Cliente ficticio',
            'issue_date' => '2026-11-05', 'tax_mode' => 'included', 'currency' => 'PEN', 'status' => 'issued', 'ai_driver' => 'demo',
            'source_path' => 'fixture.txt', 'original_name' => 'fixture.txt', 'mime_type' => 'text/plain']);
        $this->invoice = Invoice::create(['company_id' => $this->company->id, 'invoice_draft_id' => $draft->id,
            'document_type' => '01', 'sunat_environment' => 'beta', 'series' => 'F001', 'correlative' => 1, 'status' => 'accepted']);
    }

    private function payload(string $key = 'guide-fixture-1'): array
    {
        return ['idempotency_key' => $key, 'invoice_id' => $this->invoice->id, 'issue_date' => '2026-11-05', 'transfer_date' => '2026-11-06',
            'origin' => ['ubigeo' => '150101', 'address' => 'Origen & prueba'],
            'destination' => ['ubigeo' => '150132', 'address' => 'Destino ficticio'],
            'weight_kg' => '25.500', 'vehicle' => ['plate' => 'ABC123'],
            'driver' => ['dni' => '12345678', 'first_name' => 'Nombre & prueba', 'last_name' => 'Apellido', 'license' => 'Q12345678'],
            'items' => [['description' => 'Bien ficticio ]]> seguro', 'quantity' => '4', 'unit' => 'NIU']]];
    }

    public function test_review_confirmation_pending_acceptance_and_idempotency_are_separate(): void
    {
        $data = $this->postJson('/api/despatches', $this->payload())->assertCreated()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.is_demo', true)->json('data');
        $this->assertSame(0, InvoiceSequence::count());
        $this->postJson('/api/despatches', $this->payload())->assertCreated()->assertJsonPath('data.id', $data['id']);
        $this->postJson('/api/despatches', [...$this->payload(), 'weight_kg' => '30'])->assertConflict();
        $path = '/api/despatches/'.$data['id'];
        $this->postJson($path.'/issue', ['confirmed' => true, 'confirmation_digest' => str_repeat('0', 64)])->assertConflict();
        $this->postJson($path.'/issue', ['confirmation_digest' => $data['confirmation_digest']])->assertUnprocessable();
        $confirm = ['confirmed' => true, 'confirmation_digest' => $data['confirmation_digest']];
        $this->postJson($path.'/issue', $confirm)->assertOk()->assertJsonPath('data.status', 'pending');
        $this->postJson($path.'/issue', $confirm)->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertSame(2, InvoiceSequence::firstOrFail()->next_number);
        $guide = Despatch::findOrFail($data['id']);
        $xml = Storage::disk('local')->get($guide->xml_path);
        $document = new DOMDocument;
        $this->assertTrue($document->loadXML($xml));
        $xp = new DOMXPath($document);
        $xp->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $this->assertSame('09', $xp->evaluate('string(//cbc:DespatchAdviceTypeCode)'));
        $this->assertSame('02', $xp->evaluate('string(//cbc:TransportModeCode)'));
        $this->assertSame('2026-11-06', $xp->evaluate('string(//cbc:StartDate)'));
        $this->assertStringContainsString('Nombre &amp; prueba', $xml);
        $this->postJson($path.'/status')->assertOk()->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.message', 'SIMULACIÓN local: no enviada a SUNAT.');
        $this->get($path.'/files/xml')->assertOk();
        $this->get($path.'/files/cdr')->assertOk();
        Http::assertNothingSent();
    }

    public function test_invalid_data_cross_company_and_changed_configuration_cannot_issue(): void
    {
        $invalid = $this->payload();
        unset($invalid['driver']['license']);
        $this->postJson('/api/despatches', $invalid)->assertUnprocessable();
        $this->postJson('/api/despatches', [...$this->payload(), 'transfer_date' => '2026-11-04'])->assertUnprocessable();
        $this->postJson('/api/despatches', [...$this->payload(), 'issue_date' => '2026-11-06'])->assertUnprocessable();
        $other = Company::create(['ruc' => '20333333333', 'legal_name' => 'Otra', 'ubigeo' => '150101',
            'department' => 'LIMA', 'province' => 'LIMA', 'district' => 'LIMA', 'address' => 'Otra dirección',
            'sunat_driver' => 'fake', 'sunat_environment' => 'beta', 'active' => true]);
        $this->invoice->update(['company_id' => $other->id]);
        $this->postJson('/api/despatches', $this->payload())->assertNotFound();
        $this->invoice->update(['company_id' => $this->company->id]);
        $data = $this->postJson('/api/despatches', $this->payload())->assertCreated()->json('data');
        $this->company->update(['gre_revision' => 1]);
        $this->postJson('/api/despatches/'.$data['id'].'/issue', ['confirmed' => true, 'confirmation_digest' => $data['confirmation_digest']])->assertConflict();
        $this->assertSame(0, InvoiceSequence::count());
        $this->withToken(app(CompanyApiTokenService::class)->create($other, 'Otra')['plain_text']);
        $this->getJson('/api/despatches/'.$data['id'])->assertNotFound();
    }

    public function test_m1_and_l_use_the_explicit_indicator_without_vehicle_or_driver_tags(): void
    {
        foreach (['M1', 'L'] as $category) {
            $payload = [...$this->payload('light-'.$category), 'vehicle_category' => $category];
            unset($payload['vehicle'], $payload['driver']);
            if ($category === 'L') {
                $payload['vehicle'] = null;
                $payload['driver'] = [];
            }
            $data = $this->postJson('/api/despatches', $payload)->assertCreated()
                ->assertJsonPath('data.payload.vehicle_category', $category)
                ->assertJsonMissingPath('data.payload.vehicle')->assertJsonMissingPath('data.payload.driver')->json('data');
            $this->postJson('/api/despatches/'.$data['id'].'/issue', ['confirmed' => true, 'confirmation_digest' => $data['confirmation_digest']])
                ->assertOk()->assertJsonPath('data.status', 'pending');
            $guide = Despatch::findOrFail($data['id']);
            $document = new DOMDocument;
            $this->assertTrue($document->loadXML(Storage::disk('local')->get($guide->xml_path)));
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $this->assertSame('SUNAT_Envio_IndicadorTrasladoVehiculoM1L', $xpath->evaluate('string(//cbc:SpecialInstructions)'));
            $this->assertSame(0.0, $xpath->evaluate('count(//cac:DriverPerson)'));
            $this->assertSame(0.0, $xpath->evaluate('count(//cac:TransportEquipment)'));
        }
        Http::assertNothingSent();
    }

    public function test_category_is_not_inferred_and_changing_it_invalidates_the_previous_confirmation(): void
    {
        $normal = [...$this->payload(), 'vehicle_category' => 'other'];
        $created = $this->postJson('/api/despatches', $normal)->assertCreated()->json('data');
        unset($normal['vehicle'], $normal['driver']);
        $this->postJson('/api/despatches', $normal)->assertUnprocessable();
        $this->postJson('/api/despatches', [...$normal, 'vehicle_category' => 'unknown'])->assertUnprocessable();
        $this->postJson('/api/despatches', [...$this->payload(), 'vehicle_category' => 'M1'])->assertUnprocessable();
        $this->postJson('/api/despatches', [...$normal, 'vehicle_category' => 'M1'])->assertConflict();
        $light = $this->postJson('/api/despatches', [...$normal, 'idempotency_key' => 'new-category', 'vehicle_category' => 'M1'])
            ->assertCreated()->json('data');
        $this->assertNotSame($created['confirmation_digest'], $light['confirmation_digest']);
        $this->postJson('/api/despatches/'.$light['id'].'/issue', ['confirmed' => true, 'confirmation_digest' => $created['confirmation_digest']])->assertConflict();
        $this->assertSame(0, InvoiceSequence::count());
    }

    public function test_unconfirmed_send_never_resends_and_query_failure_preserves_ticket(): void
    {
        $this->mock(GreenterDespatchGateway::class, function ($mock): void {
            $mock->shouldReceive('xml')->once()->andReturn('<DespatchAdvice/>');
            $mock->shouldReceive('send')->once()->andThrow(new \RuntimeException('fixture timeout'));
        });
        $data = $this->postJson('/api/despatches', $this->payload())->json('data');
        $confirm = ['confirmed' => true, 'confirmation_digest' => $data['confirmation_digest']];
        $path = '/api/despatches/'.$data['id'];
        $this->postJson($path.'/issue', $confirm)->assertOk()->assertJsonPath('data.status', 'unknown');
        $this->postJson($path.'/issue', $confirm)->assertOk()->assertJsonPath('data.status', 'unknown');
        Despatch::findOrFail($data['id'])->update(['status' => 'pending', 'ticket' => 'fixture-ticket']);
        $this->mock(GreenterDespatchGateway::class, fn ($mock) => $mock->shouldReceive('status')->once()->andThrow(new \RuntimeException('fixture query failure')));
        $this->postJson($path.'/status')->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.ticket', 'fixture-ticket');
    }

    public function test_gre_credentials_are_encrypted_hidden_and_cannot_send_beta_to_production(): void
    {
        config()->set('facturaya.platform.admin_token', 'fixture-admin');
        // Test model storage independently of the platform token deployment configuration.
        $this->company->update(['gre_client_id' => 'fixture-id', 'gre_client_secret' => 'fixture-secret', 'gre_enabled' => true]);
        $stored = DB::table('companies')->where('id', $this->company->id)->first();
        $this->assertNotSame('fixture-secret', $stored->gre_client_secret);
        $this->assertStringNotContainsString('fixture-secret', $this->company->fresh()->toJson());
        $this->assertStringNotContainsString('fixture-id', $this->company->fresh()->toJson());
        $this->company->update(['sunat_driver' => 'greenter']);
        $data = $this->postJson('/api/despatches', $this->payload())->assertCreated()->json('data');
        $this->postJson('/api/despatches/'.$data['id'].'/issue', ['confirmed' => true, 'confirmation_digest' => $data['confirmation_digest']])->assertUnprocessable();
        $this->assertSame(0, InvoiceSequence::count());
        Http::assertNothingSent();
    }

    public function test_only_admin_can_configure_credentials_and_response_never_contains_them(): void
    {
        config()->set('facturaya.platform.admin_token', 'fixture-admin');
        $path = '/api/admin/companies/'.$this->company->id.'/gre-credentials';
        $values = ['gre_enabled' => true, 'gre_client_id' => 'fixture-id', 'gre_client_secret' => 'fixture-secret', 'next_number' => 17];
        $this->putJson($path, $values)->assertUnauthorized();
        $response = $this->withToken('fixture-admin')->putJson($path, $values)->assertOk()
            ->assertJsonPath('data.gre_credentials_configured', true)->assertJsonPath('data.gre_enabled', true);
        $this->assertStringNotContainsString('fixture-id', $response->getContent());
        $this->assertStringNotContainsString('fixture-secret', $response->getContent());
        $this->assertSame(1, $this->company->fresh()->gre_revision);
        $this->putJson($path, ['gre_enabled' => true, 'next_number' => 16])->assertUnprocessable();
        $this->putJson($path, ['gre_enabled' => false, 'gre_client_id' => null, 'gre_client_secret' => null])->assertOk()
            ->assertJsonPath('data.gre_credentials_configured', false);
        $this->assertNull($this->company->fresh()->gre_client_secret);
    }

    public function test_real_gateway_requires_matching_complete_cdr_and_preserves_pending(): void
    {
        $api = \Mockery::mock(Api::class);
        $gateway = \Mockery::mock(GreenterDespatchGateway::class, [app(CompanyCertificateStore::class)])
            ->makePartial()->shouldAllowMockingProtectedMethods();
        $gateway->shouldReceive('api')->andReturn($api);
        $guide = new Despatch(['driver' => 'greenter', 'series' => 'T001', 'correlative' => 1, 'ticket' => 'fixture-ticket']);
        $api->shouldReceive('getStatus')->once()->andReturn((new StatusResult)->setCode('98'));
        $this->assertSame('pending', $gateway->status($this->company, $guide)['status']);
        $cdr = (new CdrResponse)->setId('T001-1')->setCode('0');
        $result = (new StatusResult)->setCode('0')->setSuccess(true)->setCdrResponse($cdr)->setCdrZip('fixture-cdr');
        $api->shouldReceive('getStatus')->once()->andReturn($result);
        $this->assertSame('accepted', $gateway->status($this->company, $guide)['status']);
        $cdr->setCode(null);
        $api->shouldReceive('getStatus')->once()->andReturn($result);
        try {
            $gateway->status($this->company, $guide);
            $this->fail('Missing CDR code must not become accepted by integer casting.');
        } catch (\RuntimeException $error) {
            $this->assertSame('gre_status_unconfirmed', $error->getMessage());
        }
        $cdr->setCode('0');
        $cdr->setId('T001-999');
        $api->shouldReceive('getStatus')->once()->andReturn($result);
        $this->expectException(\RuntimeException::class);
        $gateway->status($this->company, $guide);
    }

    public function test_sunat_rejection_without_ticket_is_recorded_as_not_sent_and_never_resent(): void
    {
        $this->mock(GreenterDespatchGateway::class, function ($mock): void {
            $mock->shouldReceive('xml')->once()->andReturn('<DespatchAdvice/>');
            $mock->shouldReceive('send')->once()->andThrow(new GreSendException(true, '2335', 'El ubigeo de llegada no es válido', 'send'));
        });
        $data = $this->postJson('/api/despatches', $this->payload())->json('data');
        $confirm = ['confirmed' => true, 'confirmation_digest' => $data['confirmation_digest']];
        $path = '/api/despatches/'.$data['id'];
        $this->postJson($path.'/issue', $confirm)->assertOk()->assertJsonPath('data.status', 'send_failed')
            ->assertJsonPath('data.message', 'SUNAT no recibió la guía (2335: El ubigeo de llegada no es válido). No quedó registrada: corrige el dato y prepara una nueva guía.');
        $this->assertSame('2335', Despatch::findOrFail($data['id'])->response_code);
        $this->postJson($path.'/issue', $confirm)->assertOk()->assertJsonPath('data.status', 'send_failed');
    }

    public function test_uncertain_sunat_failure_keeps_unknown_and_shows_the_reason(): void
    {
        $this->mock(GreenterDespatchGateway::class, function ($mock): void {
            $mock->shouldReceive('xml')->once()->andReturn('<DespatchAdvice/>');
            $mock->shouldReceive('send')->once()->andThrow(new GreSendException(false, 'HTTP_500', 'Error interno', 'send'));
        });
        $data = $this->postJson('/api/despatches', $this->payload())->json('data');
        $this->postJson('/api/despatches/'.$data['id'].'/issue', ['confirmed' => true, 'confirmation_digest' => $data['confirmation_digest']])
            ->assertOk()->assertJsonPath('data.status', 'unknown')
            ->assertJsonPath('data.message', 'No pudimos confirmar el envío (HTTP_500: Error interno). No vuelvas a emitir esta guía; requiere revisión.');
    }

    public function test_real_gateway_classifies_sunat_failures_and_hides_token_like_values(): void
    {
        $cpe = \Mockery::mock(CpeApiInterface::class);
        $gateway = \Mockery::mock(GreenterDespatchGateway::class, [app(CompanyCertificateStore::class)])
            ->makePartial()->shouldAllowMockingProtectedMethods();
        $gateway->shouldReceive('cpe')->andReturn($cpe);
        $guide = new Despatch(['driver' => 'greenter', 'series' => 'T001', 'correlative' => 1]);
        $attempt = function () use ($gateway, $guide): GreSendException {
            try {
                $gateway->send($this->company, $guide, '<DespatchAdvice/>');
            } catch (GreSendException $error) {
                return $error;
            }
            $this->fail('A send without ticket must raise GreSendException.');
        };

        $cpe->shouldReceive('enviarCpe')->once()->andThrow(new ApiException('[422] rejected', 422, [],
            '{"cod":"422","msg":"Validacion","errors":[{"cod":"2335","msg":"El ubigeo de llegada no es válido"}]}'));
        $error = $attempt();
        $this->assertTrue($error->definitive);
        $this->assertSame(['2335', 'El ubigeo de llegada no es válido', 'send'], [$error->sunatCode, $error->sunatMessage, $error->stage]);

        $cpe->shouldReceive('enviarCpe')->once()->andThrow(new ApiException('[500] server', 500, [], '{"cod":"500","msg":"Error interno"}'));
        $this->assertFalse($attempt()->definitive);

        $cpe->shouldReceive('enviarCpe')->once()->andThrow(new ApiException('[422] dup', 422, [],
            '{"errors":[{"cod":"1033","msg":"El comprobante fue registrado previamente con otros datos"}]}'));
        $this->assertFalse($attempt()->definitive);

        $cpe->shouldReceive('enviarCpe')->once()->andThrow(new ApiException('[0] connect', 0));
        $error = $attempt();
        $this->assertFalse($error->definitive);
        $this->assertSame('SIN_RESPUESTA', $error->sunatCode);

        $cpe->shouldReceive('enviarCpe')->once()->andReturn((new CpeResponse)->setNumTicket('ticket-123'));
        $this->assertSame('ticket-123', $gateway->send($this->company, $guide, '<DespatchAdvice/>'));

        $token = new ApiException('[401] token', 401, [], '{"error":"invalid_client","error_description":"Bearer abcdefghijklmnopqrstuvwxyz0123456789ABCDEF expirado"}');
        $this->assertSame(['invalid_client', 'Bearer […] expirado'], GreenterDespatchGateway::sunatError($token));
        $denied = \Mockery::mock(GreenterDespatchGateway::class, [app(CompanyCertificateStore::class)])
            ->makePartial()->shouldAllowMockingProtectedMethods();
        $denied->shouldReceive('cpe')->andThrow($token);
        try {
            $denied->send($this->company, $guide, '<DespatchAdvice/>');
            $this->fail('A failed token request must raise GreSendException.');
        } catch (GreSendException $error) {
            $this->assertTrue($error->definitive);
            $this->assertSame('auth', $error->stage);
        }
    }

    private function invoiceFor(Company $company, int $correlative, array $draft = [], array $invoice = []): Invoice
    {
        $stored = InvoiceDraft::create(['company_id' => $company->id, 'document_type' => '01', 'customer_document_type' => '6',
            'customer_ruc' => '20444444444', 'customer_name' => 'Otro cliente', 'issue_date' => '2026-11-05', 'tax_mode' => 'included',
            'currency' => 'PEN', 'status' => 'issued', 'ai_driver' => 'demo', 'source_path' => 'fixture.txt',
            'original_name' => 'fixture.txt', 'mime_type' => 'text/plain', ...$draft]);

        return Invoice::create(['company_id' => $company->id, 'invoice_draft_id' => $stored->id, 'document_type' => '01',
            'sunat_environment' => 'beta', 'series' => 'F001', 'correlative' => $correlative, 'status' => 'accepted', ...$invoice]);
    }

    public function test_web_page_lists_only_invoices_a_guide_can_reference_with_their_goods(): void
    {
        $this->withoutVite();
        $this->get('/guias')->assertOk()->assertSee('Guías de remisión')->assertSee('"PR":"Par"', false);
        foreach ([[1, '56.000', 'Cascos de seguridad'], [2, '7.250', 'Cinta']] as [$position, $quantity, $description]) {
            $this->invoice->draft->items()->create(['position' => $position, 'description' => $description, 'quantity' => $quantity,
                'entered_unit_price' => 1, 'unit_value' => 1, 'unit_price_with_igv' => 1, 'line_base' => 1, 'igv' => 0, 'line_total' => 1]);
        }
        $this->invoiceFor($this->company, 2, ['document_type' => '03', 'customer_document_type' => '1'], ['document_type' => '03', 'series' => 'B001']);
        $this->invoiceFor($this->company, 3, [], ['status' => 'rejected']);
        $this->invoiceFor($this->company, 4, ['customer_document_type' => '1']);
        $this->invoiceFor($this->company, 5, [], ['sunat_environment' => 'production']);
        $other = Company::create(['ruc' => '20333333333', 'legal_name' => 'Otra', 'ubigeo' => '150101', 'department' => 'LIMA',
            'province' => 'LIMA', 'district' => 'LIMA', 'address' => 'Otra dirección', 'sunat_driver' => 'fake', 'sunat_environment' => 'beta', 'active' => true]);
        $this->invoiceFor($other, 6);

        $this->getJson('/api/despatch-invoices')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.number', 'F001-00000001')->assertJsonPath('data.0.customer.ruc', '20222222222')
            ->assertJsonPath('data.0.items', [['description' => 'Cascos de seguridad', 'quantity' => '56'], ['description' => 'Cinta', 'quantity' => '7.25']])
            ->assertJsonPath('data.0.guides', []);

        $data = $this->postJson('/api/despatches', $this->payload())->assertCreated()->json('data');
        $this->postJson('/api/despatches/'.$data['id'].'/issue', ['confirmed' => true, 'confirmation_digest' => $data['confirmation_digest']])->assertOk();
        $this->getJson('/api/despatch-invoices')->assertJsonPath('data.0.guides', [['number' => 'T001-1', 'status' => 'pending']]);
        Http::assertNothingSent();
    }

    public function test_goods_accept_catalog_units_and_guides_show_their_invoice_and_recipient(): void
    {
        $payload = $this->payload();
        $payload['items'] = [['description' => 'Guantes', 'quantity' => '40', 'unit' => 'PR'], ['description' => 'Cemento', 'quantity' => '271', 'unit' => 'BG']];
        $this->postJson('/api/despatches', $payload)->assertCreated()->assertJsonPath('data.payload.items.0.unit', 'PR')
            ->assertJsonPath('data.invoice_number', 'F001-00000001')->assertJsonPath('data.customer.name', 'Cliente ficticio');
        $payload['idempotency_key'] = 'guide-fixture-unit';
        $payload['items'][0]['unit'] = 'PAR';
        $this->postJson('/api/despatches', $payload)->assertUnprocessable()->assertJsonValidationErrors('items.0.unit');

        $this->getJson('/api/despatches')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.invoice_number', 'F001-00000001')->assertJsonPath('data.0.customer.ruc', '20222222222')
            ->assertJsonMissingPath('data.0.invoice')->assertJsonMissingPath('data.0.xml_path');
    }

    /** Motivo 14 (venta sujeta a confirmación del comprador): no invoice, declared recipient. */
    private function payload14(string $key = 'guide-14-fixture-1', array $recipient = []): array
    {
        $payload = $this->payload($key);
        unset($payload['invoice_id']);

        return [...$payload, 'reason_code' => '14',
            'recipient' => [...['document_type' => '6', 'document_number' => '20555555555', 'name' => 'Comprador ficticio SAC'], ...$recipient]];
    }

    private function confirmation(array $guide): array
    {
        return ['confirmed' => true, 'confirmation_digest' => $guide['confirmation_digest']];
    }

    public function test_reason_14_draft_is_created_without_invoice_and_returns_reason_code_and_recipient(): void
    {
        $data = $this->postJson('/api/despatches', $this->payload14())->assertCreated()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.reason_code', '14')
            ->assertJsonPath('data.payload.reason_code', '14')
            ->assertJsonPath('data.payload.recipient', ['document_type' => '6', 'document_number' => '20555555555', 'name' => 'Comprador ficticio SAC'])
            ->assertJsonPath('data.invoice_number', null)->assertJsonPath('data.customer.name', 'Comprador ficticio SAC')
            ->assertJsonPath('data.document_type', '09')->assertJsonPath('data.transport_mode', '02')->json('data');
        $this->assertNull(Despatch::findOrFail($data['id'])->invoice_id);
        $this->postJson('/api/despatches', $this->payload14('guide-14-dni', ['document_type' => '1', 'document_number' => '12345678', 'name' => 'Persona ficticia']))
            ->assertCreated()->assertJsonPath('data.reason_code', '14')->assertJsonPath('data.customer.ruc', null)
            ->assertJsonPath('data.customer.document_number', '12345678');
        $this->postJson('/api/despatches', [...$this->payload('guide-01-explicit'), 'reason_code' => '01'])
            ->assertCreated()->assertJsonPath('data.reason_code', '01');
    }

    public function test_reason_14_rejects_invoice_id(): void
    {
        $this->postJson('/api/despatches', [...$this->payload14(), 'invoice_id' => $this->invoice->id])
            ->assertUnprocessable()->assertJsonValidationErrors('invoice_id');
        $this->assertSame(0, Despatch::count());
    }

    public function test_reason_14_requires_recipient(): void
    {
        $missing = $this->payload14();
        unset($missing['recipient']);
        $this->postJson('/api/despatches', $missing)->assertUnprocessable()->assertJsonValidationErrors('recipient');
        $cases = [
            'bad document type' => ['document_type' => '4', 'document_number' => '123456789'],
            'ruc with 8 digits' => ['document_type' => '6', 'document_number' => '12345678'],
            'dni with 11 digits' => ['document_type' => '1', 'document_number' => '20555555555'],
            'non numeric' => ['document_type' => '1', 'document_number' => '1234567A'],
            'empty name' => ['name' => ''],
            'long name' => ['name' => str_repeat('A', 256)],
        ];
        foreach ($cases as $label => $recipient) {
            $this->postJson('/api/despatches', $this->payload14('guide-14-'.md5($label), $recipient))->assertUnprocessable();
        }
        $extra = $this->payload14('guide-14-extra');
        $extra['recipient']['address'] = 'Otra dirección';
        $this->postJson('/api/despatches', $extra)->assertUnprocessable();
        $this->postJson('/api/despatches', [...$this->payload(), 'recipient' => $this->payload14()['recipient']])->assertUnprocessable();
        $this->assertSame(0, Despatch::count());
    }

    public function test_unknown_reason_code_is_rejected_and_reason_01_still_requires_invoice_id(): void
    {
        foreach (['02', '1', 'venta', '', null] as $code) {
            $response = $this->postJson('/api/despatches', [...$this->payload('guide-code-'.md5((string) $code)), 'reason_code' => $code]);
            $this->assertSame(422, $response->status(), 'reason_code '.var_export($code, true));
        }
        $without = $this->payload();
        unset($without['invoice_id']);
        $this->postJson('/api/despatches', $without)->assertUnprocessable()->assertJsonValidationErrors('invoice_id');
        $this->postJson('/api/despatches', [...$without, 'reason_code' => '01'])->assertUnprocessable()->assertJsonValidationErrors('invoice_id');
    }

    public function test_reason_14_xml_has_code_14_the_motivo_description_the_recipient_and_no_related_document(): void
    {
        $data = $this->postJson('/api/despatches', $this->payload14('guide-14-xml', ['name' => 'Comprador & ficticio']))->assertCreated()->json('data');
        $this->postJson('/api/despatches/'.$data['id'].'/issue', $this->confirmation($data))->assertOk()->assertJsonPath('data.status', 'pending');
        $xml = Storage::disk('local')->get(Despatch::findOrFail($data['id'])->xml_path);
        $document = new DOMDocument;
        $this->assertTrue($document->loadXML($xml));
        $xp = new DOMXPath($document);
        $xp->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xp->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $this->assertSame('09', $xp->evaluate('string(//cbc:DespatchAdviceTypeCode)'));
        $this->assertSame('14', $xp->evaluate('string(//cbc:HandlingCode)'));
        $this->assertSame('Venta sujeta a confirmación del comprador', $xp->evaluate('string(//cbc:HandlingInstructions)'));
        $this->assertSame('02', $xp->evaluate('string(//cbc:TransportModeCode)'));
        $this->assertStringContainsString('20555555555', $xml);
        $this->assertStringContainsString('Comprador & ficticio', $xml);
        $this->assertSame(0.0, $xp->evaluate('count(//cac:AdditionalDocumentReference)'));
        $this->assertStringNotContainsString('F001-', $xml);
        Http::assertNothingSent();
    }

    public function test_reason_14_issue_goes_through_confirmation_digest_and_cannot_be_issued_without_it(): void
    {
        $data = $this->postJson('/api/despatches', $this->payload14('guide-14-issue'))->assertCreated()->json('data');
        $path = '/api/despatches/'.$data['id'].'/issue';
        $this->postJson($path, ['confirmation_digest' => $data['confirmation_digest']])->assertUnprocessable();
        $this->postJson($path, ['confirmed' => true])->assertUnprocessable();
        $this->postJson($path, ['confirmed' => true, 'confirmation_digest' => str_repeat('0', 64)])->assertConflict();
        $this->assertSame(0, InvoiceSequence::count());
        $this->assertSame('draft', Despatch::findOrFail($data['id'])->status);
        $this->postJson($path, $this->confirmation($data))->assertOk()->assertJsonPath('data.status', 'pending');
        $this->postJson($path, $this->confirmation($data))->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertSame(2, InvoiceSequence::firstOrFail()->next_number);
        $this->postJson('/api/despatches/'.$data['id'].'/status')->assertOk()->assertJsonPath('data.status', 'accepted');
    }

    public function test_digest_changes_when_recipient_changes_and_same_key_and_same_data_returns_the_same_draft(): void
    {
        $first = $this->postJson('/api/despatches', $this->payload14('guide-14-digest'))->assertCreated()->json('data');
        $this->postJson('/api/despatches', $this->payload14('guide-14-digest'))->assertCreated()->assertJsonPath('data.id', $first['id']);
        $this->assertSame(1, Despatch::count());
        $this->postJson('/api/despatches', $this->payload14('guide-14-digest', ['name' => 'Otro comprador']))->assertConflict();
        $this->postJson('/api/despatches', $this->payload14('guide-14-digest', ['document_number' => '20666666666']))->assertConflict();
        $other = $this->postJson('/api/despatches', $this->payload14('guide-14-digest-2', ['name' => 'Otro comprador']))->assertCreated()->json('data');
        $this->assertNotSame($first['confirmation_digest'], $other['confirmation_digest']);
        $this->postJson('/api/despatches/'.$other['id'].'/issue', $this->confirmation($first))->assertConflict();
        $this->assertSame(0, InvoiceSequence::count());
    }

    public function test_other_company_cannot_read_or_issue_a_reason_14_guide(): void
    {
        $data = $this->postJson('/api/despatches', $this->payload14('guide-14-tenant'))->assertCreated()->json('data');
        $other = Company::create(['ruc' => '20333333333', 'legal_name' => 'Otra', 'ubigeo' => '150101', 'department' => 'LIMA',
            'province' => 'LIMA', 'district' => 'LIMA', 'address' => 'Otra dirección', 'sunat_driver' => 'fake', 'sunat_environment' => 'beta', 'active' => true]);
        $this->withToken(app(CompanyApiTokenService::class)->create($other, 'Otra')['plain_text']);
        $this->getJson('/api/despatches/'.$data['id'])->assertNotFound();
        $this->postJson('/api/despatches/'.$data['id'].'/issue', $this->confirmation($data))->assertNotFound();
        $this->postJson('/api/despatches/'.$data['id'].'/status')->assertNotFound();
        $this->getJson('/api/despatches')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame('draft', Despatch::findOrFail($data['id'])->status);
    }

    public function test_list_and_show_work_for_guides_without_invoice(): void
    {
        $data = $this->postJson('/api/despatches', $this->payload14('guide-14-list'))->assertCreated()->json('data');
        $this->postJson('/api/despatches', $this->payload('guide-01-list'))->assertCreated();
        $this->getJson('/api/despatches/'.$data['id'])->assertOk()->assertJsonPath('data.invoice_number', null)
            ->assertJsonPath('data.reason_code', '14')->assertJsonPath('data.customer.ruc', '20555555555')
            ->assertJsonPath('data.customer.name', 'Comprador ficticio SAC');
        $rows = collect($this->getJson('/api/despatches')->assertOk()->assertJsonCount(2, 'data')->json('data'));
        $without = $rows->firstWhere('reason_code', '14');
        $this->assertNull($without['invoice_number']);
        $this->assertSame('Comprador ficticio SAC', $without['customer']['name']);
        $this->assertSame('F001-00000001', $rows->firstWhere('reason_code', '01')['invoice_number']);
        $this->getJson('/api/despatch-invoices')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_reason_14_does_not_check_dates_against_an_invoice(): void
    {
        $this->postJson('/api/despatches', [...$this->payload14('guide-14-dates'), 'issue_date' => '2026-11-01', 'transfer_date' => '2026-11-02'])->assertCreated();
        $this->postJson('/api/despatches', [...$this->payload14('guide-14-dates-bad'), 'transfer_date' => '2026-11-04'])->assertUnprocessable();
    }

    public function test_invoice_id_migration_up_and_down(): void
    {
        $migration = require base_path('database/migrations/2026_11_30_000001_make_despatch_invoice_nullable.php');
        $nullable = fn (): bool => (bool) collect(Schema::getColumns('despatches'))->firstWhere('name', 'invoice_id')['nullable'];
        $this->assertTrue($nullable());
        $data = $this->postJson('/api/despatches', $this->payload14('guide-14-migration'))->assertCreated()->json('data');
        try {
            $migration->down();
            $this->fail('down() must refuse to run while guides without invoice exist.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('sin factura', $error->getMessage());
        }
        Despatch::findOrFail($data['id'])->delete();
        $migration->down();
        $this->assertFalse($nullable());
        $this->postJson('/api/despatches', $this->payload('guide-01-after-down'))->assertCreated();
        $migration->up();
        $this->assertTrue($nullable());
        $this->postJson('/api/despatches', $this->payload14('guide-14-after-up'))->assertCreated();
    }

    public function test_reason_code_must_be_exactly_01_or_14(): void
    {
        foreach ([14, true, [], '014', "14\n", '1 4'] as $position => $code) {
            $response = $this->postJson('/api/despatches', [...$this->payload14('guide-code-x'.$position), 'reason_code' => $code]);
            $this->assertSame(422, $response->status(), 'reason_code '.var_export($code, true));
        }
        // TrimStrings normalizes surrounding spaces before validation: the real outcome is a valid 14.
        $this->postJson('/api/despatches', [...$this->payload14('guide-code-trim'), 'reason_code' => ' 14'])
            ->assertCreated()->assertJsonPath('data.reason_code', '14');
    }

    public function test_recipient_and_description_reject_characters_xml_cannot_carry(): void
    {
        foreach (["Nombre\x0Bmalo", "Nombre\nmalo", "Nombre\rmalo", "Nombre\tmalo", "Nombre\x7Fmalo"] as $position => $name) {
            $this->postJson('/api/despatches', $this->payload14('guide-name-'.$position, ['name' => $name]))->assertUnprocessable();
        }
        $bad = $this->payload14('guide-desc-bad');
        $bad['items'][0]['description'] = "Bien\x0Bmalo";
        $this->postJson('/api/despatches', $bad)->assertUnprocessable()->assertJsonValidationErrors('items.0.description');
        $this->postJson('/api/despatches', [...$this->payload('guide-desc-bad-01'), 'items' => $bad['items']])->assertUnprocessable();
        $ok = $this->payload14('guide-desc-ok');
        $ok['items'][0]['description'] = "Bien con espacios\ny salto de línea";
        $this->postJson('/api/despatches', $ok)->assertCreated();
        $this->assertSame(0, InvoiceSequence::count());
    }

    public function test_reason_14_xml_uses_the_recipient_scheme_and_survives_cdata_terminator_in_name(): void
    {
        foreach ([['6', '20555555555', 'Comprador ]]> ficticio'], ['1', '12345678', 'Persona ficticia']] as [$type, $number, $name]) {
            $data = $this->postJson('/api/despatches', $this->payload14('guide-scheme-'.$type, ['document_type' => $type, 'document_number' => $number, 'name' => $name]))
                ->assertCreated()->json('data');
            $this->postJson('/api/despatches/'.$data['id'].'/issue', $this->confirmation($data))->assertOk()->assertJsonPath('data.status', 'pending');
            $document = new DOMDocument;
            $this->assertTrue($document->loadXML(Storage::disk('local')->get(Despatch::findOrFail($data['id'])->xml_path)));
            $xp = new DOMXPath($document);
            $xp->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            $xp->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $this->assertSame($type, $xp->evaluate('string(//cac:DeliveryCustomerParty//cbc:ID/@schemeID)'));
            $this->assertSame($number, $xp->evaluate('string(//cac:DeliveryCustomerParty//cbc:ID)'));
            $this->assertSame($name, $xp->evaluate('string(//cac:DeliveryCustomerParty//cbc:RegistrationName)'));
        }
    }

    public function test_other_company_cannot_download_files_of_a_reason_14_guide(): void
    {
        $data = $this->postJson('/api/despatches', $this->payload14('guide-14-files'))->assertCreated()->json('data');
        $this->postJson('/api/despatches/'.$data['id'].'/issue', $this->confirmation($data))->assertOk();
        $this->postJson('/api/despatches/'.$data['id'].'/status')->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->get('/api/despatches/'.$data['id'].'/files/xml')->assertOk();
        $other = Company::create(['ruc' => '20333333333', 'legal_name' => 'Otra', 'ubigeo' => '150101', 'department' => 'LIMA',
            'province' => 'LIMA', 'district' => 'LIMA', 'address' => 'Otra dirección', 'sunat_driver' => 'fake', 'sunat_environment' => 'beta', 'active' => true]);
        $this->withToken(app(CompanyApiTokenService::class)->create($other, 'Otra')['plain_text']);
        $this->get('/api/despatches/'.$data['id'].'/files/xml')->assertNotFound();
        $this->get('/api/despatches/'.$data['id'].'/files/cdr')->assertNotFound();
    }
}
