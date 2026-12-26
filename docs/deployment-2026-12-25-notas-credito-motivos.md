# Despliegue 2026-12-25: notas de crédito por importe y por condiciones de pago

- **Release:** `notas-credito-motivos-20261226T003944Z`.
- **Commit publicado:** `237ce1acf55862dffedc37778ba3bc51cfaadd76` en `main` (merge del PR 14).
- **Autorización:** el operador («Sí, desplegar»), incluida la migración.
- **Base:** release `emision-idempotente-20261209T200603Z`. Antes de construir se comprobó que los archivos del host y de la imagen en ejecución eran iguales a `f3566`.

## Qué cambia

Motivos 04 y 09 por importe acordado y motivo 13 (contrato en `docs/contracts/credit-notes.md`). Migración aditiva `2026_12_25_000001`.

## Procedimiento

1. `pg_dump -Fc` en `pre-migration.dump`; imágenes anteriores etiquetadas `rollback-…`; `source-before.tar.gz`.
2. Migración con la imagen nueva **antes** del cambio de versión: el código anterior funciona con las columnas nuevas, pero el nuevo no funciona sin ellas.
3. `cutover.sh` → `cutover_verified`. La imagen web no cambia (reetiquetada).

## Comprobado

- Comprobantes, notas e ítems idénticos antes y después de migrar (54 comprobantes, 6 notas).
- Las 6 notas existentes generan su PDF y su respuesta de la API con el código nuevo.
- Salud interna y pública 200; rutas sin token 401; 0 errores y 0 reinicios al minuto del cambio.
- Suite completa: 267 pruebas pasan.
- Ambiente beta de SUNAT: 01, 04, 09 y 13 aceptadas. **El 06 no se pudo confirmar**: el servidor beta respondió «Unauthorized» en los dos intentos. El operador decidió continuar; su emisión no cambia en esta entrega.
- No se emitió ninguna nota real como prueba.

## Rollback

```sh
bash /opt/facturaya-ai/backups/releases/notas-credito-motivos-20261226T003944Z/rollback.sh
```

Las columnas quedan. Si ya se emitieron notas 04, 09 o 13 por la vía nueva, el código anterior informaría su línea como un producto devuelto en `issued-documents?with_items=1`, y una nota 13 volvería a bloquear 01, 02 y 06.

## Riesgo anterior, pendiente

Si SUNAT recibe una nota y se corta la respuesta, queda en `error` y no reserva saldo: un reintento con otra clave emite otra nota.
