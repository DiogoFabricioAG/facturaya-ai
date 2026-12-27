# Despliegue 2026-12-26: PDF de la nota de crédito

- **Release:** `nota-credito-pdf-20261227T020746Z`.
- **Commit publicado:** `a0ab7efa4a2803d10cd542c0238e54fd785f7f68` en `main` (merge del PR 16).
- **Autorización:** el operador («Sí, publicar»). Sin migración.
- **Base:** release `notas-credito-motivos-20261226T003944Z`; host e imagen en ejecución iguales a `237ce1ac` antes de construir.

## Qué cambia

`GET /api/credit-notes/{id}/files/pdf` y `files.pdf` para notas aceptadas, con el formato que imprime SUNAT y sin leyendas al pie, a pedido del operador. Las notas anteriores salen con el formato nuevo por esa ruta.

## Comprobado

- Imagen igual al commit (sha256 de los 5 archivos); `cutover_verified`; respaldo `pre-release.dump`.
- 54 comprobantes y 8 notas idénticos antes y después; las 8 notas generan su PDF.
- El PDF de una nota real sin token responde 401. Salud interna y pública 200, 0 errores y 0 reinicios justo después del cambio.
- Unit (89) y los 15 archivos de Feature en verde.

## Rollback

```sh
bash /opt/facturaya-ai/backups/releases/nota-credito-pdf-20261227T020746Z/rollback.sh
```
