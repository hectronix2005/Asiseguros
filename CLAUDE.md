# Asiseguros

Sitio estático + PHP en Colombia Hosting (cPanel). Un cron del hosting ejecuta `scripts/desplegar.sh`, que hace `git reset --hard origin/main` y copia por lista blanca a `public_html`. Unir a `main` despliega solo (en el siguiente cron).

## Versiones y rollback

- **Etiqueta:** tras copiar y con la sonda (`https://www.asiseguros.com/`) en verde, `desplegar.sh` crea la etiqueta anotada `vAAAA.MM.DD-N` en el repo del hosting (`~/repos/asiseguros`) y la intenta subir a origin (casi seguro sin credenciales: queda solo en el hosting; no hay Release de GitHub).
- **Artefacto:** la etiqueta basta (el sitio es código sin compilar). No hay imágenes ni base de datos con migraciones. Los datos (`~/asiseguros-datos`) tienen copia diaria en `~/respaldos` (30 días) hecha por el propio despliegue.
- **Ver qué haría:** `sh ~/repos/asiseguros/scripts/rollback.sh --seco`
- **Volver atrás:** `sh scripts/rollback.sh` (versión anterior) o `sh scripts/rollback.sh v2026.12.20-1`. Fija la versión en `~/.version-fija`, así el cron no vuelve a main. Para volver a main: `sh scripts/rollback.sh --volver-a-main`.
- **Automático:** si la sonda falla tras un despliegue, `desplegar.sh` llama una sola vez a `rollback.sh` y termina con error. Queda constancia en `~/despliegue.log`.
- **NO hace:** restaurar datos (si la versión vieja los necesita, lo decide Héctor) ni revertir `main` en GitHub (hay que hacer revert por PR, o el siguiente despliegue tras `--volver-a-main` reinstala lo malo).
- Las etiquetas existen solo desde el primer despliegue con este cambio; el rollback no sirve para commits anteriores.
