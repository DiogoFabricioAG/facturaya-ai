# Despliegue 2026-12-09: emisión idempotente con `Idempotency-Key`

- **Release:** `emision-idempotente-20261209T200603Z`.
- **Commit publicado:** `f78bf28ff6dae3b9689681f58c2da598a513b264` en `main` (merge del PR 12).
- **Autorización:** el operador («dale, cuando terminen todos despliega»).
- **Base:** release `gre-sin-factura-20261130T214334Z`, commit `1fc08b8`. Entre ambos commits solo está el PR 12. Los archivos modificados del host coincidían por sha256 con `1fc08b8`.

## Qué cambia

- Middleware `idempotent` en `invoice-drafts/{id}/issue`, `invoices/{id}/credit-notes`, `despatches/{id}/issue` y `fiscal-operations/issue` (contrato en `docs/contracts/idempotency-key.md`).
- Tabla nueva `idempotency_keys` (migración `2026_12_09_000001`).
- Sin el encabezado el comportamiento es el anterior. MeowLab todavía no lo envía.

## Procedimiento

1. `stage/` con los siete archivos del commit (`scoped-files.txt`, `stage.sha256`); `source-before.tar.gz` con la copia del host; imágenes en ejecución etiquetadas `rollback-…`.
2. `Dockerfile.release` sobre la imagen anterior copia `app`, `bootstrap/app.php`, `config/facturaya.php`, `database` y `routes`, y regenera el autoload. La imagen web no cambia (reetiquetada).
3. Prueba previa en la imagen: las clases `EnforceIdempotency` e `IdempotencyKey` cargan y `routes/api.php` aplica `idempotent` en las cuatro rutas.
4. `pg_dump -Fc` completo en `pre-migration.dump`.
5. `cutover.sh`: salud interna y pública 200, `invoice-drafts` e `issued-documents` sin token 401, índice 200, PDF internos sin token 401 → `cutover_verified`.
6. `php artisan migrate --force`: `2026_12_09_000001_create_idempotency_keys` DONE. `route:list` muestra las rutas de emisión. 0 errores en el log.

## Pruebas

- `tests/Feature/IdempotentIssuanceTest.php` (I1–I5 y casos de borde). Suite completa en PHP 8.4 con Docker: 238 pasan.
- La CI de GitHub no corrió: Actions no se usa por facturación.

## Pendiente

- El VPS no corre el scheduler de Laravel, así que el `model:prune` diario de `idempotency_keys` no se ejecuta.

## Rollback

```sh
bash /opt/facturaya-ai/backups/releases/emision-idempotente-20261209T200603Z/rollback.sh
```

La tabla `idempotency_keys` es aditiva y queda; el código anterior la ignora.
