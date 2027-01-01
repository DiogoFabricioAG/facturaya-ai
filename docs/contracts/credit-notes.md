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

Los errores `503` y `422` liberan la `Idempotency-Key`.

Al pedir otra nota, primero se consulta la pendiente (`getStatusCdr`):

- SUNAT la tiene: queda `accepted` o `rejected` con su CDR. Si el pedido es el mismo (motivo e importes, cuotas o conceptos; la fecha y la descripción no cuentan) se devuelve esa nota, también durante los 7 días siguientes.
- SUNAT no la tiene (`0011`, «no existe»): queda `error` / `NOT_REGISTERED`. El mismo pedido reenvía **la misma nota**: serie, correlativo, fecha y descripción originales. Un pedido distinto se emite aparte, solo si pasaron 5 minutos desde el envío.
- Cualquier otra respuesta: sigue `unknown`.

`php artisan credit-notes:verify` hace la misma consulta sin enviar nada. Está programado cada 5 minutos, **pero necesita que corra `schedule:run`** (el VPS no lo ejecuta al 2026-12-09). Es lo que desbloquea a un cliente que, al ver la nota en curso, no vuelve a pedirla.

- **Beta**: SUNAT no ofrece la consulta. Se trata como no registrada y se reenvía el mismo número; no tiene efecto tributario.
- **Notas antiguas en `error`**: si su código no prueba que SUNAT no la registró (`APPLICATION_ERROR`, `HTTP`, `CDR`...), se verifican igual antes de emitir otra. No hay migración. `credit-notes:verify` no las toca.
- **Notas de boletas (serie B) en producción**: la consulta solo admite series F. Una nota así queda `unknown` hasta que un operador la revise en SUNAT.
- El código `0011` sale del manual de SUNAT y no se ha comprobado en producción. Si SUNAT usa otro, la nota sigue bloqueada, nunca liberada.

Pruebas: `tests/Feature/CreditNoteLostResponseTest.php` y `tests/Feature/CreditNoteReasonsTest.php`. Construyen el XML real sin enviarlo a SUNAT.
