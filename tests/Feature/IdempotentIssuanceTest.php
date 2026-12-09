<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CreditNote;
use App\Models\IdempotencyKey;
use App\Models\Invoice;
use App\Services\CompanyApiTokenService;
use App\Support\CanonicalJson;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class IdempotentIssuanceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('facturaya.ai.driver', 'demo');
        Storage::fake('local');

        [$this->company, $this->token] = $this->createCompany('20111111111', 'Empresa Uno S.A.C.');
    }

    public function test_i1_retry_with_same_key_returns_same_response_without_issuing_twice(): void
    {
        $draftId = $this->createDraft($this->token);
        $url = '/api/invoice-drafts/'.$draftId.'/issue';

        $first = $this->withToken($this->token)->withHeader('Idempotency-Key', 'meow-op-0001')->postJson($url);
        $first->assertCreated()->assertJsonPath('data.number', 'F001-00000001');
        $first->assertHeaderMissing('Idempotent-Replayed');

        $second = $this->withToken($this->token)->withHeader('Idempotency-Key', 'meow-op-0001')->postJson($url);

        $second->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, IdempotencyKey::count());
        $this->assertSame('completed', IdempotencyKey::firstOrFail()->status);
    }

    public function test_i1_credit_note_retry_with_same_key_does_not_issue_a_second_note(): void
    {
        $draftId = $this->createDraft($this->token);
        $invoice = $this->withToken($this->token)->postJson('/api/invoice-drafts/'.$draftId.'/issue')
            ->assertCreated()->json('data');
        $body = ['issue_date' => '2026-08-15', 'reason_code' => '01', 'reason_description' => 'Operación anulada a solicitud del cliente.'];
        $url = '/api/invoices/'.$invoice['id'].'/credit-notes';

        $first = $this->withToken($this->token)->withHeader('Idempotency-Key', 'nc-0001')->postJson($url, $body)->assertCreated();
        $second = $this->withToken($this->token)->withHeader('Idempotency-Key', 'nc-0001')->postJson($url, $body)
            ->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertSame(1, CreditNote::count());
    }

    public function test_i2_same_key_with_different_body_or_resource_is_rejected(): void
    {
        $draftId = $this->createDraft($this->token);
        $invoice = $this->withToken($this->token)->postJson('/api/invoice-drafts/'.$draftId.'/issue')
            ->assertCreated()->json('data');
        $url = '/api/invoices/'.$invoice['id'].'/credit-notes';
        $body = ['issue_date' => '2026-08-15', 'reason_code' => '01', 'reason_description' => 'Operación anulada a solicitud del cliente.'];

        $this->withToken($this->token)->withHeader('Idempotency-Key', 'nc-0002')->postJson($url, $body)->assertCreated();

        $this->withToken($this->token)->withHeader('Idempotency-Key', 'nc-0002')
            ->postJson($url, [...$body, 'reason_description' => 'Otro motivo distinto para la nota.'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'idempotency_key_reused');

        $otherDraft = $this->createDraft($this->token);
        $this->withToken($this->token)->withHeader('Idempotency-Key', 'nc-0002')
            ->postJson('/api/invoice-drafts/'.$otherDraft.'/issue')
            ->assertStatus(422)
            ->assertJsonPath('code', 'idempotency_key_reused');

        $this->assertSame(1, CreditNote::count());
        $this->assertSame(1, Invoice::count());
    }

    public function test_i3_concurrent_attempt_while_first_is_in_progress_does_not_issue(): void
    {
        $draftId = $this->createDraft($this->token);
        $url = '/api/invoice-drafts/'.$draftId.'/issue';

        // Estado que dejaría el primer intento mientras aún no termina.
        IdempotencyKey::create([
            'company_id' => $this->company->id,
            'idempotency_key' => 'en-curso-1',
            'request_hash' => CanonicalJson::digest(['method' => 'POST', 'path' => ltrim($url, '/'), 'body' => []]),
            'method' => 'POST',
            'path' => ltrim($url, '/'),
            'status' => 'processing',
            'expires_at' => now()->addDay(),
        ]);

        $this->withToken($this->token)->withHeader('Idempotency-Key', 'en-curso-1')->postJson($url)
            ->assertStatus(409)
            ->assertJsonPath('code', 'idempotency_in_progress')
            ->assertHeader('Retry-After');

        $this->assertSame(0, Invoice::count());
    }

    public function test_database_enforces_one_key_per_company(): void
    {
        $row = [
            'company_id' => $this->company->id,
            'idempotency_key' => 'unica',
            'request_hash' => str_repeat('a', 64),
            'method' => 'POST',
            'path' => 'api/x',
            'status' => 'processing',
            'expires_at' => now()->addDay(),
        ];
        IdempotencyKey::create($row);

        $this->expectException(UniqueConstraintViolationException::class);
        IdempotencyKey::create($row);
    }

    public function test_i4_same_key_in_different_companies_does_not_collide(): void
    {
        [, $otherToken] = $this->createCompany('20222222222', 'Empresa Dos S.A.C.');
        $first = $this->createDraft($this->token);
        $second = $this->createDraft($otherToken);

        $a = $this->withToken($this->token)->withHeader('Idempotency-Key', 'compartida')
            ->postJson('/api/invoice-drafts/'.$first.'/issue')->assertCreated();
        $b = $this->withToken($otherToken)->withHeader('Idempotency-Key', 'compartida')
            ->postJson('/api/invoice-drafts/'.$second.'/issue')->assertCreated();

        $a->assertHeaderMissing('Idempotent-Replayed');
        $b->assertHeaderMissing('Idempotent-Replayed');
        $this->assertSame(2, Invoice::count());
        $this->assertSame(2, IdempotencyKey::count());
    }

    public function test_i5_without_the_header_behavior_is_unchanged(): void
    {
        $draftId = $this->createDraft($this->token);
        $url = '/api/invoice-drafts/'.$draftId.'/issue';

        $this->withToken($this->token)->postJson($url)->assertCreated();
        $this->withToken($this->token)->postJson($url)->assertOk()->assertJsonPath('data.number', 'F001-00000001');

        $this->assertSame(1, Invoice::count());
        $this->assertSame(0, IdempotencyKey::count());
    }

    public function test_failed_attempt_releases_the_key_so_it_can_be_retried(): void
    {
        $draftId = $this->createDraft($this->token);
        $url = '/api/invoice-drafts/'.$draftId.'/issue';

        // Borrador de otra empresa: 404, no se guarda ni se bloquea la clave.
        [, $otherToken] = $this->createCompany('20333333333', 'Empresa Tres S.A.C.');
        $this->withToken($otherToken)->withHeader('Idempotency-Key', 'reintento')->postJson($url)->assertNotFound();
        $this->assertSame(0, IdempotencyKey::count());

        $this->withToken($this->token)->withHeader('Idempotency-Key', 'reintento')->postJson($url)->assertCreated();
    }

    public function test_expired_key_can_be_reused(): void
    {
        $draftId = $this->createDraft($this->token);
        $url = '/api/invoice-drafts/'.$draftId.'/issue';
        $this->withToken($this->token)->withHeader('Idempotency-Key', 'caduca')->postJson($url)->assertCreated();
        IdempotencyKey::query()->update(['expires_at' => now()->subMinute()]);

        $this->withToken($this->token)->withHeader('Idempotency-Key', 'caduca')->postJson($url)
            ->assertOk()->assertHeaderMissing('Idempotent-Replayed');
        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, IdempotencyKey::query()->where('expires_at', '>', now())->count());
    }

    public function test_invalid_key_is_rejected(): void
    {
        $draftId = $this->createDraft($this->token);

        foreach (['con espacios', str_repeat('a', 129), 'ñandú'] as $bad) {
            $this->withToken($this->token)->withHeader('Idempotency-Key', $bad)
                ->postJson('/api/invoice-drafts/'.$draftId.'/issue')
                ->assertStatus(422)->assertJsonPath('code', 'idempotency_key_invalid');
        }
        $this->assertSame(0, Invoice::count());
    }

    private function createDraft(string $token): string
    {
        return $this->withToken($token)->post('/api/invoice-drafts/import', [
            'customer_ruc' => '20123456789',
            'customer_name' => 'Comercial Andina S.A.C.',
            'issue_date' => '2026-08-15',
            'tax_mode' => 'included',
            'file' => UploadedFile::fake()->createWithContent('cotizacion.pdf', "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n%%EOF"),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }

    /**
     * @return array{Company, string}
     */
    private function createCompany(string $ruc, string $legalName): array
    {
        $company = Company::create([
            'ruc' => $ruc,
            'legal_name' => $legalName,
            'trade_name' => $legalName,
            'ubigeo' => '150101',
            'department' => 'LIMA',
            'province' => 'LIMA',
            'district' => 'LIMA',
            'address' => 'Av. Prueba 123',
            'sunat_driver' => 'fake',
            'sunat_environment' => 'beta',
            'default_series' => 'F001',
            'default_boleta_series' => 'B001',
            'default_boleta_credit_note_series' => 'BC01',
            'active' => true,
        ]);
        $issued = app(CompanyApiTokenService::class)->create($company, 'Pruebas');

        return [$company, $issued['plain_text']];
    }
}
