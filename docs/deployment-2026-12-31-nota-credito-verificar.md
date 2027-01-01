# Despliegue 2026-12-31: nota de crédito cuya respuesta de SUNAT se pierde

- **Release:** `nota-credito-verificar-20270101T034751Z`.
- **Commit publicado:** `c1bd3117fd26c59f7a58066243d34fe3c4fa9013` en `main` (merge del PR 18).
- **Autorización:** el operador («Sí, desplegar»), con la migración y la tarea de cada 5 minutos.
- **Base:** release `nota-credito-pdf-20261227T020746Z`; host e imagen en ejecución iguales a `a0ab7efa` antes de construir.
- **Orden:** respaldo, migración con la imagen nueva, código, tarea de systemd.

## Qué cambia

Una nota sin respuesta queda en `unknown`, bloquea otra nota de esa factura y se consulta a SUNAT antes de reenviarla. Repetir el mismo pedido nunca emite otra. Contrato: `docs/contracts/credit-notes.md`.

- Migración `2026_12_31_000001_add_credit_note_verification`: cinco columnas nuevas que admiten NULL.
- `facturaya-credit-notes-verify.timer`: consulta cada 5 minutos y nunca envía.

## Comprobado

- Imagen igual al commit (sha256); `cutover_verified`; respaldo `pre-release.dump`.
- 54 comprobantes y 11 notas idénticos antes y después.
- La tarea terminó bien al lanzarla a mano; no había notas por verificar.
- El PDF de una nota real sin token responde 401. Salud interna y pública 200, 0 errores y 0 reinicios.

## Por confirmar

El código con el que SUNAT dice que una nota no existe (se espera `0011`). Con otro código la nota sigue bloqueada y el log «SUNAT did not settle a credit note» lo registra.

## Rollback

```sh
bash /opt/facturaya-ai/backups/releases/nota-credito-verificar-20270101T034751Z/rollback.sh
```

Se niega si hay notas en `unknown`: la versión anterior no las cuenta y permitiría emitir otra. Detiene la tarea y conserva las columnas nuevas.
