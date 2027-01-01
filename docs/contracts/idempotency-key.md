# Idempotencia de emisión (`Idempotency-Key`)

Los reintentos (tiempo de espera agotado, doble clic, reenvío del Worker) no deben emitir dos comprobantes. Las rutas de emisión aceptan el encabezado opcional `Idempotency-Key`.

## Rutas cubiertas

| Ruta | Documento |
|---|---|
| `POST /api/invoice-drafts/{id}/issue` | Factura / boleta |
| `POST /api/invoices/{id}/credit-notes` | Nota de crédito |
| `POST /api/despatches/{id}/issue` | Guía de remisión |
| `POST /api/fiscal-operations/issue` | Operación fiscal (ya tiene `idempotency_key` en el cuerpo; el encabezado se suma, no la reemplaza) |

## Contrato

- Encabezado `Idempotency-Key`: 1 a 128 caracteres entre letras, números, `.`, `_`, `-` y `:`. Se recomienda un UUID o un identificador estable de la operación del cliente. Inválido: `422` `idempotency_key_invalid`.
- La clave es **por empresa** (token): dos empresas pueden usar la misma clave sin colisionar.
- Se compara una huella del método, la ruta y el cuerpo canónico de la solicitud.

| Situación | Respuesta |
|---|---|
| Primera vez | Se emite normalmente y, si la respuesta es 2xx, se guarda. |
| Misma clave, misma solicitud, primer intento terminado | Se devuelve la **misma** respuesta (mismo estado y cuerpo) con `Idempotent-Replayed: true`. No se emite ni se envía a SUNAT otra vez. |
| Misma clave, distinto cuerpo o ruta | `422` `idempotency_key_reused`. |
| Misma clave mientras el primer intento sigue en curso | `409` `idempotency_in_progress` con `Retry-After: 5`. No se emite nada. |
| Sin encabezado | Comportamiento anterior, sin cambios. |

Solo se guardan respuestas 2xx. Un 4xx/5xx o una excepción libera la clave para poder reintentar (las rutas ya protegen por sí mismas contra duplicar el comprobante). Una nota de crédito sin respuesta de SUNAT responde `503` y se verifica antes de emitir otra: ver [credit-notes.md](credit-notes.md). Una respuesta 2xx con `status: error` o `processing` se repite tal cual al reutilizar la clave: consulta el estado del documento o usa una clave nueva para reintentar el envío.

## Almacenamiento y caducidad

Tabla `idempotency_keys` (`company_id`, `idempotency_key`, `request_hash`, `method`, `path`, `status` `processing|completed`, `response_status`, `response_body`, `completed_at`, `expires_at`). La unicidad `(company_id, idempotency_key)` en base de datos es lo que evita la doble emisión concurrente.

Las claves caducan a las **168 horas (7 días)** (`IDEMPOTENCY_TTL_HOURS`). Una clave caducada se descarta al volver a usarse; el comando `model:prune` diario las elimina. Si un proceso muere a mitad de una emisión, la clave queda `processing` hasta caducar: usa una clave nueva tras comprobar el estado del documento. Excepción: en `POST /api/invoices/{id}/credit-notes`, pasados 10 minutos la misma solicitud puede reclamar su clave, porque esa ruta verifica con SUNAT la nota anterior antes de emitir.
