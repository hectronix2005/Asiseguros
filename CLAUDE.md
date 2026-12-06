# Asiseguros

Sitio estático + panel PHP en Colombia Hosting. Un cron del hosting ejecuta `scripts/desplegar.sh`, que hace `git reset --hard origin/main` y copia los archivos: **unir a main = desplegar** (unos minutos después). Sonda: https://asiseguros.com/ (HTTP 200).

## Versiones y rollback
- **Etiquetas:** el workflow `docs/propuestas/etiqueta-version.yml` (hay que copiarlo a `.github/workflows/`: el token del agente no tiene scope `workflow`) crea `vAAAA.MM.DD-N` y su Release en cada unión a main. Si falla, solo avisa.
- **Copias de datos:** `scripts/desplegar.sh` guarda cada día `~/respaldos/datos-AAAAMMDD.tar.gz` en el hosting (30 días). No hay base de datos ni migraciones; no hay imágenes Docker.
- `bin/rollback --seco`: dice a qué versión volvería y comprueba la sonda, sin tocar nada.
- `bin/rollback [versión]`: abre y une un PR que deja main igual a esa versión (sin argumento, la anterior); el cron la publica. Avisa a Ultron.
- **NO hace:** restaurar los datos (`asiseguros-datos`); eso lo decide Héctor. Tampoco hay rollback automático: el despliegue corre en el hosting y no ve la sonda.
