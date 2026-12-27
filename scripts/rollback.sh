#!/bin/sh
# Vuelve a una versión anterior del sitio (etiquetas vAAAA.MM.DD-N que crea
# scripts/desplegar.sh). Se ejecuta en el hosting.
#
#   scripts/rollback.sh --seco            dice qué haría, sin tocar nada
#   scripts/rollback.sh                   versión anterior a la desplegada
#   scripts/rollback.sh v2026.12.20-1     esa versión
#   scripts/rollback.sh --volver-a-main   libera la versión fija y vuelve a main
#
# NO restaura datos (asiseguros-datos): si la versión anterior los necesitara,
# se restauran a mano desde ~/respaldos (decide Héctor).
# Mientras haya versión fija (~/.version-fija) el cron despliega esa y no main.

REPO="${REPO:-$HOME/repos/asiseguros}"
MARCA="${MARCA:-$HOME/.ultimo-desplegado}"
PIN="${PIN:-$HOME/.version-fija}"
REGISTRO="${REGISTRO:-$HOME/despliegue.log}"
SECO=0; LIBERAR=0; VERSION=""
for a in "$@"; do
  case "$a" in
    --seco) SECO=1 ;;
    --auto) ;;
    --volver-a-main) LIBERAR=1 ;;
    -h|--help) sed -n '2,13p' "$0"; exit 0 ;;
    -*) echo "Opción desconocida: $a"; exit 2 ;;
    *) VERSION="$a" ;;
  esac
done

avisar() { # título detalle: nunca rompe el rollback
  echo "$(date '+%Y-%m-%d %H:%M:%S') ROLLBACK: $1 - $2" >> "$REGISTRO" 2>/dev/null || true
  B="$HOME/RubymineProjects/Ultron/monitor/bandeja.sh"
  if [ -f "$B" ]; then
    printf '%s\n\n%s\n' "$1" "$2" | bash "$B" dejar-en air Ultron - >/dev/null 2>&1 || true
  fi
  return 0
}

cd "$REPO" || { echo "No existe $REPO"; exit 1; }

if [ "$LIBERAR" = 1 ]; then
  if [ "$SECO" = 1 ]; then echo "[seco] quitaría $PIN"; exit 0; fi
  rm -f "$PIN"; echo "Versión fija liberada; el próximo despliegue vuelve a main."; exit 0
fi

ACTUAL_COMMIT=$(cat "$MARCA" 2>/dev/null || git rev-parse HEAD)
ACTUAL=$(git tag --points-at "$ACTUAL_COMMIT" -l 'v[0-9]*' | sort -V | tail -1)
TAGS=$(git tag -l 'v[0-9]*' | sort -V)
echo "Desplegada: ${ACTUAL:-sin etiqueta} (${ACTUAL_COMMIT%"${ACTUAL_COMMIT#???????}"})"
echo "Versiones disponibles: $(echo "$TAGS" | tr '\n' ' ')"

if [ -z "$TAGS" ]; then
  echo "Aún no hay versiones etiquetadas (la primera se crea en el próximo despliegue con sonda verde)."
  [ "$SECO" = 1 ] && exit 0 || exit 1
fi

if [ -z "$VERSION" ]; then
  if [ -n "$ACTUAL" ]; then
    VERSION=$(echo "$TAGS" | awk -v a="$ACTUAL" '$0==a{print p; exit} {p=$0}')
  else
    VERSION=$(echo "$TAGS" | tail -1)
  fi
fi
if [ -z "$VERSION" ]; then echo "No hay versión anterior a ${ACTUAL}."; exit 1; fi
if ! git rev-parse -q --verify "refs/tags/$VERSION^{commit}" >/dev/null; then
  echo "La etiqueta $VERSION no existe."; exit 1
fi
echo "Destino: $VERSION"

if [ "$SECO" = 1 ]; then
  echo "[seco] fijaría $VERSION en $PIN, ejecutaría scripts/desplegar.sh y comprobaría la sonda. No se toca nada."
  echo "[seco] No restaura datos: si $VERSION los necesita, lo decide Héctor."
  exit 0
fi

echo "$VERSION" > "$PIN"
if EN_ROLLBACK=1 /bin/sh "$REPO/scripts/desplegar.sh"; then
  avisar "Rollback de asiseguros.com a $VERSION" "Desde ${ACTUAL:-?}. Sonda en verde. Versión fija en $PIN: liberar con scripts/rollback.sh --volver-a-main. No se restauraron datos."
else
  avisar "Rollback de asiseguros.com a $VERSION FALLÓ" "La sonda no respondió tras volver a $VERSION. Revisar el hosting."
  exit 1
fi
