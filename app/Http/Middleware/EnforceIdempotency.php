<?php

namespace App\Http\Middleware;

use App\Models\CreditNote;
use App\Models\IdempotencyKey;
use App\Services\CompanyContext;
use App\Support\CanonicalJson;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Cabecera opcional `Idempotency-Key` para las rutas que emiten comprobantes.
 *
 * Sin cabecera no hace nada. Con cabecera, la clave se reserva por empresa en
 * `idempotency_keys` (unicidad en BD) antes de ejecutar la emisión:
 *  - misma clave y mismo cuerpo/ruta: devuelve la respuesta guardada sin emitir otra vez;
 *  - misma clave y distinto cuerpo/ruta: 422 `idempotency_key_reused`;
 *  - primer intento aún en curso: 409 `idempotency_in_progress`; en notas de crédito, tras 10 minutos se puede reclamar.
 * Solo se guardan respuestas 2xx; un 4xx/5xx o una excepción libera la clave para
 * que el cliente pueda reintentar (la emisión ya es segura por sus propias guardas).
 */
class EnforceIdempotency
{
    public const HEADER = 'Idempotency-Key';

    public function __construct(private readonly CompanyContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header(self::HEADER);

        if ($key === null) {
            return $next($request);
        }

        $key = trim((string) $key);
        if ($key === '' || strlen($key) > 128 || ! preg_match('/^[A-Za-z0-9._:\-]+$/', $key)) {
            return $this->error(422, 'idempotency_key_invalid', 'Idempotency-Key debe tener entre 1 y 128 caracteres: letras, números, punto, guion, guion bajo o dos puntos.');
        }

        $company = $this->context->company();
        $hash = CanonicalJson::digest([
            'method' => $request->method(),
            'path' => $request->path(),
            'body' => $request->all(),
        ]);

        $record = $this->claim($company->id, $key, $hash, $request);

        if ($record instanceof Response) {
            return $record;
        }

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $record->delete();

            throw $exception;
        }

        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            $record->update([
                'status' => 'completed',
                'response_status' => $response->getStatusCode(),
                'response_body' => (string) $response->getContent(),
                'completed_at' => now(),
            ]);
        } else {
            $record->delete();
        }

        return $response;
    }

    private function claim(string $companyId, string $key, string $hash, Request $request): IdempotencyKey|Response
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                return IdempotencyKey::create([
                    'company_id' => $companyId,
                    'idempotency_key' => $key,
                    'request_hash' => $hash,
                    'method' => $request->method(),
                    'path' => substr($request->path(), 0, 255),
                    'status' => 'processing',
                    'expires_at' => now()->addHours((int) config('facturaya.idempotency.ttl_hours', 168)),
                ]);
            } catch (UniqueConstraintViolationException) {
                $existing = IdempotencyKey::query()
                    ->where('company_id', $companyId)
                    ->where('idempotency_key', $key)
                    ->first();

                if ($existing === null) {
                    continue; // liberada entre medias: reintenta la reserva
                }

                if ($existing->expires_at->isPast()) {
                    // Clave caducada: se borra solo si sigue siendo esa fila y se reserva de nuevo.
                    IdempotencyKey::query()->whereKey($existing->id)->delete();

                    continue;
                }

                if (! hash_equals($existing->request_hash, $hash)) {
                    return $this->error(422, 'idempotency_key_reused', 'Esta Idempotency-Key ya se usó con una solicitud distinta.');
                }

                if ($existing->status !== 'completed' && $this->isAbandonedCreditNote($request, $existing)) {
                    // Murió el proceso: se libera solo esa fila y se reserva de nuevo. El servicio verifica la nota.
                    IdempotencyKey::query()->whereKey($existing->id)->where('status', 'processing')->delete();

                    continue;
                }

                if ($existing->status !== 'completed') {
                    return $this->error(409, 'idempotency_in_progress', 'La solicitud original sigue en curso; no se emitió nada nuevo. Consulta el estado o reintenta en unos segundos.')
                        ->header('Retry-After', '5');
                }

                return response((string) $existing->response_body, (int) $existing->response_status, [
                    'Content-Type' => 'application/json',
                    'Idempotent-Replayed' => 'true',
                ]);
            }
        }

        return $this->error(409, 'idempotency_in_progress', 'No se pudo reservar la clave; reintenta.')->header('Retry-After', '5');
    }

    /** Solo notas de crédito: son las que comprueban con SUNAT el intento anterior antes de emitir. */
    private function isAbandonedCreditNote(Request $request, IdempotencyKey $key): bool
    {
        return $request->is('api/invoices/*/credit-notes')
            && $key->created_at->lt(now()->subMinutes(CreditNote::PROCESSING_MINUTES));
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code], $status);
    }
}
