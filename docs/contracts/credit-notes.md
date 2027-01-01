# Notas de crédito por motivo

`POST /api/invoices/{id}/credit-notes`. Siempre: `issue_date`, `reason_code` y `reason_description`. El comprobante debe estar aceptado por SUNAT.

| Motivo (catálogo 09) | Campos adicionales | Efecto |
|---|---|---|
| `01` Anulación, `02` error en el RUC, `06` Devolución total | ninguno | Acredita el comprobante completo. No se admite si ya hay otra nota activa, salvo una de motivo 13 |
| `04` Descuento global, `09` Disminución en el valor | `amount`, o `items` | Acredita el importe acordado |
| `13` Modificación de condiciones de pago | `outstanding_amount` e `installments` | Cambia saldo, vencimientos y cuotas. La nota sale por 0.00 |
| `03`, `05`, `07`, `10` | `items` | Acredita los conceptos indicados |

- `amount`: cadena decimal con hasta dos decimales, **total con IGV incluido**, aunque la factura se haya registrado sin IGV. No puede superar lo que queda por acreditar.
- `04` no se admite sobre boletas (SUNAT lo observa, regla 4367): usar `09`.
- `13` solo sobre facturas (`01`) emitidas al crédito. Formato de `installments`: `[{ "due_date": "AAAA-MM-DD", "amount": "400.00" }]`, de 1 a 12, en orden, sin fechas repetidas y posteriores a la emisión **de la factura**. Deben sumar `outstanding_amount`, que no puede superar lo que queda por acreditar.
- Campos que no corresponden al motivo devuelven `422`; no se consume correlativo.

La nota, el borrador (`invoice.credit_notes`) y `GET /api/issued-documents` devuelven `outstanding_amount` e `installments`. Los términos originales de la factura no se modifican: los vigentes son los de la última nota 13 aceptada.

Reglas de SUNAT aplicadas para el motivo 13 (Excel de validaciones del 26/08/2026): 3257, 3259, 3260, 3315, 3319, 3320 y 3321.

## Cuando se pierde la respuesta de SUNAT

Una nota enviada sin respuesta clara (tiempo agotado, conexión caída, CDR ilegible, o un «no puedo responder» de SUNAT: 0100, 0109, 0130-0138, 02xx) queda en `status: unknown`. Reserva el saldo y, mientras siga así, no se emite **ninguna** otra nota sobre ese comprobante.

| Respuesta | Significado |
|---|---|
| `201` `accepted` / `rejected` | Resultado definitivo. Puede ser el de la nota anterior, recuperado: no se envió otra |
| `201` `error` | SUNAT no la registró (códigos 01xx de acceso, 03xx, 04xx y 1xxx sin CDR). Libera el saldo |
| `422` `credit_note_not_sent` | No se pudo preparar (certificado, credenciales, XML). No se envió nada; se puede reintentar |
| `503` `credit_note_pending_verification` | Por verificar, o hay otra en curso. No se emitió otra. Incluye `credit_note.id`, `number` y `status` |

Los errores `503` y `422` liberan la `Idempotency-Key`. En el `503`, `credit_note.status` puede ser `processing`, `unknown` o `error` (SUNAT dijo que no la tiene, pero aún puede llegar tarde).

Al pedir otra nota, primero se consulta la pendiente (`getStatusCdr`):

- **SUNAT la tiene**: queda `accepted` o `rejected` con su CDR, y `recovered: true` si fue aceptada.
- **SUNAT no la tiene**: queda `error` / `NOT_REGISTERED`.
  - El mismo pedido (motivo e importes, cuotas o conceptos; la fecha y la descripción no cuentan) reenvía **la misma nota**: serie, correlativo, fecha y descripción originales. Si se acepta, también lleva `recovered: true`.
  - Si su fecha de emisión tiene más de 3 días (`CREDIT_NOTE_RESEND_MAX_DAYS`), no se reenvía: sale una nota nueva con los datos del pedido.
  - Un número nuevo solo se da si SUNAT lo confirmó 5 minutos o más después del último envío.
- **SUNAT respondió a un reenvío que ya estaba registrada** (`1032`, `1033`): queda `unknown` y nunca se libera ni se reenvía. Solo la resuelve un CDR o un operador.
- **Cualquier otra respuesta**: sigue `unknown`. El log guarda el id de la nota, el código y el mensaje de SUNAT.

Repetir el pedido de una nota recuperada con la misma `Idempotency-Key` devuelve siempre esa nota. Con otra clave la devuelve (`201`, `recovered: true`) durante 1 hora y solo si es la última aceptada del comprobante; después es una nota nueva.

`php artisan credit-notes:verify` hace la misma consulta sin enviar nada, empezando por la que lleva más tiempo sin consultarse. Está programado cada 5 minutos, **pero necesita que corra `schedule:run`** (el VPS no lo ejecuta al 2026-12-09). Es lo que desbloquea a un cliente que, al ver la nota en curso, no vuelve a pedirla.

- **Beta**: SUNAT no ofrece la consulta. Se trata como no registrada y se reenvía el mismo número; no tiene efecto tributario.
- **Empresa pasada a modo `fake`**: sus notas de producción siguen `unknown`; no se consultan ni se liberan.
- **Notas antiguas en `error`**: si su código no prueba que SUNAT no la registró (`APPLICATION_ERROR`, `HTTP`, `CDR`...), se verifican igual antes de emitir otra. `credit-notes:verify` no las toca.
- **Notas de boletas (serie B) en producción**: según fuentes no oficiales, la consulta solo admite series F. Una nota así queda `unknown` hasta que un operador la revise en SUNAT.
- **Por confirmar**: se toma como «no la tiene» el código `0011` con el texto «no existe». El manual del programador de SUNAT no lo lista y falta verlo en una respuesta real. Si SUNAT usa otro, la nota sigue bloqueada, nunca liberada.

Columnas de `credit_notes` (NULL en las notas anteriores): `resent_at`, `last_checked_at`, `already_registered_at` y `recovered_at`.

Pruebas: `tests/Feature/CreditNoteLostResponseTest.php` y `tests/Feature/CreditNoteReasonsTest.php`. Construyen el XML real sin enviarlo a SUNAT.
