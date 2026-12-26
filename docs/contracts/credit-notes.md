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

Pruebas: `tests/Feature/CreditNoteReasonsTest.php`. Construyen el XML real sin enviarlo a SUNAT.
