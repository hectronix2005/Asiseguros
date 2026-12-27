#!/bin/sh
# Despliegue de asiseguros.com desde GitHub.
#
# Lo ejecuta una tarea cron del hosting. El plan de Colombia Hosting no incluye
# Git Version Control de cPanel, pero sí trae git (/usr/bin/git) y cron, que es
# todo lo que hace falta.
#
# Lista blanca deliberada. Tres archivos del repositorio NO se copian nunca:
#
#   politica-tratamiento-datos.html
#   terminos-y-condiciones.html
#   anexos-datos-personales.html
#
# Esas páginas las genera el panel a partir de los .docx que carga el área
# jurídica. La copia del repositorio es un reflejo de la última versión conocida
# y suele estar desactualizada: copiarlas revertiría el documento vigente, que es
# lo que ocurrió el 17 de septiembre de 2026.
#
# Tampoco se tocan admin/originales/ ni admin/versiones/ (los .docx cargados y su
# histórico), datos/ (registros de autorización) ni admin/.clave.php.
#
# De assets/img solo se publican las imágenes en uso. Entre las que quedan fuera
# está vaas.png, la pieza que anunciaba «Vacaciones así de seguras desde
# $25.000», retirada por publicitar el precio de un producto ajeno al portafolio.

set -e

REPO="$HOME/repos/asiseguros"
DESTINO="$HOME/public_html"
REGISTRO="$HOME/despliegue.log"

cd "$REPO"

# Versión fija: si existe ~/.version-fija (la escribe scripts/rollback.sh) se
# despliega esa etiqueta en lugar de origin/main, hasta que se libere con
# «scripts/rollback.sh --volver-a-main».
PIN="$HOME/.version-fija"
git fetch --quiet origin main
if [ -s "$PIN" ] && git rev-parse -q --verify "$(cat "$PIN")^{commit}" >/dev/null; then
  git reset --quiet --hard "$(cat "$PIN")"
else
  git reset --quiet --hard origin/main
fi

# El reset puede haber cambiado este mismo script, pero sh ya lo tiene cargado y
# seguiría con la versión vieja: así se quedaron sin copiar las tres guías nuevas
# el 25 de septiembre de 2026. Se vuelve a ejecutar una vez, ya actualizado.
if [ "${1:-}" != "--actualizado" ]; then
  exec /bin/sh "$0" --actualizado
fi

# Reporte diario de solicitudes (7:00 a. m.) a gerencia y al comercial. Va
# antes de la comparación de commits porque debe correr aunque no haya nada
# que desplegar. El propio script decide si ya es hora y si ya se envió hoy;
# un fallo aquí no detiene el despliegue.
PHP=""
for candidato in /opt/cpanel/ea-php81/root/usr/bin/php /usr/local/bin/php /usr/bin/php; do
  if [ -x "$candidato" ]; then PHP="$candidato"; break; fi
done
if [ -n "$PHP" ] && [ -f "$DESTINO/admin/lib/reporte-diario.php" ]; then
  "$PHP" "$DESTINO/admin/lib/reporte-diario.php" >> "$REGISTRO" 2>&1 || true
fi

# Respaldo diario de los datos (solicitudes, autorizaciones, seguimiento y CRM).
# Viven fuera de public_html y de git, así que sin esto no existe otra copia.
# Una por día, privada, y se conservan las de los últimos 30 días. Un fallo
# aquí no detiene el despliegue.
DATOS="$HOME/asiseguros-datos"
if [ -d "$DATOS" ]; then
  mkdir -p "$HOME/respaldos" && chmod 700 "$HOME/respaldos"
  COPIA="$HOME/respaldos/datos-$(date +%Y%m%d).tar.gz"
  if [ ! -f "$COPIA" ]; then
    (umask 077; tar -czf "$COPIA.tmp" -C "$HOME" asiseguros-datos && mv "$COPIA.tmp" "$COPIA") \
      || rm -f "$COPIA.tmp"
  fi
  find "$HOME/respaldos" -name 'datos-*.tar.gz' -mtime +30 -exec rm -f {} + 2>/dev/null || true
fi

AHORA=$(git rev-parse HEAD)

# Se compara contra el último commit DESPLEGADO, no contra el que había antes de
# traer. Comparar antes/después fallaba en la primera ejecución: el clon recién
# hecho ya venía al día, así que nunca llegaba a copiar nada.
MARCA="$HOME/.ultimo-desplegado"
ULTIMO=$(cat "$MARCA" 2>/dev/null || true)
if [ "$ULTIMO" = "$AHORA" ]; then
  exit 0
fi

# Páginas
cp -f index.html cotizar.html 404.html asesoria-juridica.html \
      poliza-de-cumplimiento.html todo-riesgo-contratista.html \
      responsabilidad-civil-extracontractual.html poliza-de-manejo.html \
      seguro-transporte-de-carga.html seguros.html \
      amparo-de-pago-de-salarios-y-prestaciones.html cuanto-cuesta-una-poliza-de-cumplimiento.html \
      poliza-de-cumplimiento-entre-particulares.html poliza-de-cumplimiento-prestacion-de-servicios.html \
      poliza-de-cumplimiento-secop-ii.html poliza-de-estabilidad-y-calidad-de-la-obra.html \
      poliza-de-seriedad-de-la-oferta.html poliza-dyo-directores-y-administradores.html \
      poliza-judicial.html poliza-responsabilidad-civil-medica.html \
      poliza-responsabilidad-civil-servidores-publicos.html poliza-responsabilidad-del-transportador.html \
      rce-para-contratos-estatales.html requisitos-poliza-de-cumplimiento.html \
      seguro-areas-comunes-propiedad-horizontal.html seguro-maquinaria-amarilla.html "$DESTINO/"

# Página de asistencias
mkdir -p "$DESTINO/asistencias"
cp -f asistencias/index.html "$DESTINO/asistencias/"

# Servidor e indexación
cp -f .htaccess robots.txt sitemap.xml "$DESTINO/"

# Iconos
cp -f favicon.ico favicon-32x32.png favicon-16x16.png apple-touch-icon.png "$DESTINO/"

# Estáticos
cp -Rf css js "$DESTINO/"

# Imágenes en uso
mkdir -p "$DESTINO/assets/img"
cp -f assets/img/logo.png assets/img/logo-web.png assets/img/og-asiseguros.jpg assets/img/banner2.jpg assets/img/site-11.png \
      assets/img/autos.jpg assets/img/nosotros.jpg assets/img/proceso.jpg \
      assets/img/card-personas.jpg assets/img/card-automoviles.jpg \
      assets/img/card-generales.jpg assets/img/card-empresariales.jpg \
      assets/img/banner2.webp assets/img/nosotros.webp assets/img/proceso.webp assets/img/autos.webp \
      assets/img/card-personas.webp assets/img/card-automoviles.webp \
      assets/img/card-generales.webp assets/img/card-empresariales.webp \
      assets/img/seguros-del-estado.png \
      assets/img/asistencias-hero.jpg assets/img/1mes.jpg assets/img/3meses.jpg assets/img/unano.jpg \
      "$DESTINO/assets/img/"

# Fuentes alojadas en el sitio: Montserrat y el subconjunto de íconos
mkdir -p "$DESTINO/assets/fonts"
cp -f assets/fonts/*.woff2 "$DESTINO/assets/fonts/"

# Portafolio en PDF para descargar desde la portada y el catálogo
mkdir -p "$DESTINO/assets/docs"
cp -f assets/docs/portafolio-asiseguros-2026.pdf "$DESTINO/assets/docs/"

# Formulario y correos
mkdir -p "$DESTINO/api"
cp -f api/.htaccess api/correo.php api/proteccion.php api/cotizacion.php "$DESTINO/api/"

# Anexos del manual de datos personales: son de uso interno y no se publican
# (área jurídica, 28-sep-2026). Si la página sigue en el servidor se aparta a
# un respaldo fuera de la web, y se quita su enlace del pie de las dos páginas
# legales que genera el panel. Solo se toca esa línea del pie, no el documento.
if [ -f "$DESTINO/anexos-datos-personales.html" ]; then
  mkdir -p "$HOME/respaldos"
  mv "$DESTINO/anexos-datos-personales.html" \
     "$HOME/respaldos/anexos-datos-personales-$(date +%Y%m%d-%H%M%S).html"
fi
for f in politica-tratamiento-datos.html terminos-y-condiciones.html; do
  if [ -f "$DESTINO/$f" ]; then
    sed -i '/^ *<a href="anexos-datos-personales.html">Anexos de Datos Personales<\/a> *$/d' "$DESTINO/$f"
  fi
done

# Panel: solo el código
mkdir -p "$DESTINO/admin/lib"
cp -f admin/.htaccess admin/index.php "$DESTINO/admin/"
cp -f admin/lib/.htaccess admin/lib/docx.php admin/lib/paginas.php \
      admin/lib/solicitudes.php admin/lib/zip.php \
      admin/lib/seguimiento.php admin/lib/reporte.php admin/lib/reporte-diario.php \
      admin/lib/crm.php admin/lib/crm-registro.php \
      "$DESTINO/admin/lib/"

# Modo comercial (CRM): solo el código; los datos viven fuera de public_html
mkdir -p "$DESTINO/comercial"
cp -f comercial/.htaccess comercial/index.php "$DESTINO/comercial/"

# Pruebas del sistema que se pasan a «Descartada» (idempotente; ver el script)
if [ -n "$PHP" ] && [ -f scripts/descartar-pruebas.php ]; then
  "$PHP" scripts/descartar-pruebas.php "$DESTINO" >> "$REGISTRO" 2>&1 || true
fi

echo "$AHORA" > "$MARCA"
echo "$(date '+%Y-%m-%d %H:%M:%S') desplegado $AHORA" >> "$REGISTRO"

# Sonda de salud y etiqueta de versión (vAAAA.MM.DD-N). Si la sonda falla y no
# estamos ya dentro de un rollback, se vuelve UNA vez a la versión anterior.
SONDA="${SONDA_URL:-https://www.asiseguros.com/}"
sonda_ok() {
  for _ in 1 2 3; do
    curl -fsS -m 20 -o /dev/null "$SONDA" 2>/dev/null && return 0
    sleep 5
  done
  return 1
}
if sonda_ok; then
  if [ -z "${EN_ROLLBACK:-}" ] && [ ! -s "$PIN" ]; then
    (
      HOY=$(date +%Y.%m.%d)
      N=$(git tag -l "v$HOY-*" | wc -l | tr -d ' ')
      N=$((N + 1))
      # Identidad propia: el hosting puede no tener una y la etiqueta anotada
      # fallaría. Con «&&» porque aquí dentro «set -e» no actúa (el «||» de abajo).
      GIT_COMMITTER_NAME="despliegue" GIT_COMMITTER_EMAIL="despliegue@localhost" \
        git tag -a "v$HOY-$N" -m "Despliegue $(date '+%Y-%m-%d %H:%M')" "$AHORA" &&
      echo "$(date '+%Y-%m-%d %H:%M:%S') etiqueta v$HOY-$N" >> "$REGISTRO" &&
      { GIT_TERMINAL_PROMPT=0 git push --quiet origin "v$HOY-$N" 2>/dev/null || true; }
    ) || echo "$(date '+%Y-%m-%d %H:%M:%S') AVISO: no se pudo etiquetar" >> "$REGISTRO"
  fi
elif [ -z "${EN_ROLLBACK:-}" ]; then
  echo "$(date '+%Y-%m-%d %H:%M:%S') SONDA FALLÓ tras desplegar $AHORA; rollback automático" >> "$REGISTRO"
  EN_ROLLBACK=1 /bin/sh "$REPO/scripts/rollback.sh" --auto >> "$REGISTRO" 2>&1 || true
  exit 1
else
  exit 1
fi
