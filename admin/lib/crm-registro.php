<?php
/**
 * Perfiles del CRM y constancia de quién hace qué.
 *
 *   crm-seguridad.csv     entradas, intentos fallidos, cambios de clave y acciones del admin
 *   crm-aperturas.csv     quién abrió cada solicitud y cuándo
 *   crm-correcciones.csv  datos del cliente corregidos: valor anterior y nuevo
 *
 * En los tres solo se agregan filas: la aplicación no las edita ni las borra.
 * Nunca se guardan contraseñas. La prueba de autorización (autorizaciones.csv)
 * no se toca: las correcciones se aplican al leer.
 *
 * Se carga desde crm.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../api/proteccion.php';   // mismas validaciones del formulario público

const CRM_PERFILES = ['comercial' => 'Comercial', 'operaciones' => 'Operaciones'];
const CRM_APERTURA_SEG = 3600;   // aperturas repetidas de la misma persona se anotan una vez por hora

const CRM_EVENTOS = [
    'entrada'           => 'Entró',
    'entrada_fallida'   => 'Intento de entrada fallido',
    'entrada_bloqueada' => 'Intento con la cuenta bloqueada',
    'clave_cambiada'    => 'Cambió su contraseña',
    'clave_fallida'     => 'Intento fallido de cambiar la contraseña',
    'admin_crear'       => 'Creó el usuario',
    'admin_activar'     => 'Activó el usuario',
    'admin_desactivar'  => 'Desactivó el usuario',
    'admin_perfil'      => 'Cambió el perfil',
    'admin_clave'       => 'Restableció la contraseña',
    'admin_motivos'     => 'Cambió los motivos de pérdida',
];

/** Ante un valor ausente o desconocido manda el perfil con menos permisos. */
function crm_perfil(?array $u): string
{
    $p = (string)($u['perfil'] ?? '');
    return isset(CRM_PERFILES[$p]) ? $p : 'comercial';
}

/** Como queda firmado cada movimiento: «Nombre (usuario · Perfil)», con el perfil de ese momento. */
function crm_firma(string $usuario, array $u): string
{
    return mb_substr((string)($u['nombre'] ?? $usuario), 0, 60) . ' (' . $usuario . ' · ' . CRM_PERFILES[crm_perfil($u)] . ')';
}

/* ---------------- Registro de seguridad ---------------- */

function crm_archivo_seguridad(): string { return dir_datos() . '/crm-seguridad.csv'; }

function crm_registrar_evento(string $evento, string $usuario, string $quien, string $detalle = ''): bool
{
    $ok = anexar_csv(crm_archivo_seguridad(), ['fecha_hora', 'evento', 'usuario', 'quien', 'ip', 'detalle'],
        [date('c'), $evento, $usuario, $quien, (string)($_SERVER['REMOTE_ADDR'] ?? ''), $detalle]);
    if (!$ok) error_log('AsiSeguros: no se pudo escribir el registro de seguridad del CRM (' . $evento . ').');
    return $ok;
}

/**
 * Los últimos eventos, del más reciente al más antiguo. Los intentos fallidos
 * tienen cupo aparte: cualquiera puede generarlos y no deben tapar el resto.
 */
function crm_eventos(int $max = 300, int $maxFallos = 100): array
{
    $ver = [];
    $resto = $fallos = 0;
    foreach (array_reverse(leer_csv(crm_archivo_seguridad())) as $f) {
        $esFallo = in_array($f['evento'] ?? '', ['entrada_fallida', 'entrada_bloqueada', 'clave_fallida'], true);
        if ($esFallo ? $fallos++ < $maxFallos : $resto++ < $max) $ver[] = $f;
    }
    return $ver;
}

/* ---------------- Quién abrió cada solicitud ---------------- */

function crm_archivo_aperturas(): string { return dir_datos() . '/crm-aperturas.csv'; }

/** false = no quedó constancia; quien llama no debe mostrar los datos del cliente. */
function crm_registrar_apertura(string $radicado, string $usuario, string $firma): bool
{
    return crm_con_candado(function () use ($radicado, $usuario, $firma) {
        $desde = time() - CRM_APERTURA_SEG;
        foreach (array_reverse(leer_csv(crm_archivo_aperturas())) as $f) {
            if ((strtotime((string)$f['fecha_hora']) ?: 0) < $desde) break;
            if ($f['radicado'] === $radicado && $f['usuario'] === $usuario && $f['quien'] === $firma) return true;
        }
        return anexar_csv(crm_archivo_aperturas(), ['radicado', 'fecha_hora', 'usuario', 'quien'],
            [$radicado, date('c'), $usuario, $firma]);
    }, false);
}

/** Aperturas de una solicitud, de la más reciente a la más antigua. */
function crm_aperturas(string $radicado): array
{
    return array_reverse(array_values(array_filter(leer_csv(crm_archivo_aperturas()),
        fn($f) => ($f['radicado'] ?? '') === $radicado)));
}

/* ---------------- Corrección de datos del cliente ---------------- */

/**
 * Corrige nombre, teléfono o correo. Solo el perfil Operaciones; el usuario se
 * vuelve a leer aquí. Solo se validan los datos que cambian.
 */
function crm_corregir(string $radicado, string $usuario, array $nuevos, array $vistos): array
{
    $u = crm_usuarios()[$usuario] ?? null;
    if (!$u || empty($u['activo']) || crm_perfil($u) !== 'operaciones') {
        return ['ok' => false, 'error' => 'Solo el perfil Operaciones puede corregir los datos del cliente.'];
    }
    if (!preg_match('/^[A-F0-9]{8}$/', $radicado)) return ['ok' => false, 'error' => 'Radicado no válido.'];

    $sinGuardar = ['ok' => false, 'error' => 'No se pudo guardar la corrección; no se cambió nada.'];
    return crm_con_candado(function () use ($radicado, $usuario, $u, $nuevos, $vistos, $sinGuardar) {
        $s = null;
        foreach (solicitudes() as $x) if (($x['radicado'] ?? '') === $radicado) { $s = $x; break; }
        if (!$s) return ['ok' => false, 'error' => 'No existe una solicitud con ese radicado.'];

        $validos = ['nombre' => 'nombre_valido', 'telefono' => 'telefono_valido', 'email' => 'correo_valido'];
        $ahora = date('c');
        $firma = crm_firma($usuario, $u);
        $filas = [];
        foreach (CAMPOS_CORREGIBLES as $campo => $rotulo) {
            if (!array_key_exists($campo, $nuevos)) continue;
            $v = texto_limpio($nuevos[$campo]);
            $antes = (string)($s[$campo] ?? '');
            $visto = texto_limpio($vistos[$campo] ?? null);   // lo que la persona tenía en pantalla
            if ($v !== null && ($v === $visto || $v === texto_limpio($antes))) continue;
            if ($visto !== texto_limpio($antes)) {
                return ['ok' => false, 'error' => 'Otra persona cambió estos datos. Revisa la ficha y vuelve a corregir.'];
            }
            if ($v === null || !$validos[$campo]($v)) return ['ok' => false, 'error' => 'Revisa el dato: ' . mb_strtolower($rotulo) . '.'];
            $filas[] = [$radicado, $ahora, $usuario, $firma, $campo, $antes, $v];
        }
        if (!$filas) return ['ok' => false, 'error' => 'No cambiaste ningún dato.'];
        return anexar_csv(archivo_correcciones(),
            ['radicado', 'fecha_hora', 'usuario', 'quien', 'campo', 'antes', 'despues'], ...$filas)
            ? ['ok' => true] : $sinGuardar;
    }, $sinGuardar);
}

/**
 * Historial completo de una solicitud, de lo más reciente a lo más antiguo:
 * notas y estados del CRM, cambios antiguos de seguimiento.csv y correcciones.
 */
function crm_linea(array $s, array $notas): array
{
    $linea = $notas;
    foreach ($s['historial'] as $h) {
        $dup = false;
        foreach ($notas as $n) {
            if ($n['tipo'] === 'estado' && $n['estado'] === $h['estado']
                && abs((strtotime($n['fecha_hora']) ?: 0) - (strtotime($h['fecha_hora']) ?: 1)) <= 5) { $dup = true; break; }
        }
        if (!$dup) $linea[] = ['fecha_hora' => $h['fecha_hora'], 'nombre' => $h['quien'], 'tipo' => 'estado',
                               'estado' => $h['estado'], 'motivo' => '', 'valor' => '', 'comentario' => $h['nota']];
    }
    foreach ($s['correcciones'] as $c) {
        $linea[] = ['fecha_hora' => $c['fecha_hora'], 'nombre' => $c['quien'], 'tipo' => 'nota', 'estado' => '',
                    'motivo' => '', 'valor' => '', 'comentario' => 'Corrigió ' . mb_strtolower(CAMPOS_CORREGIBLES[$c['campo']] ?? $c['campo'])
                    . ': «' . $c['antes'] . '» → «' . $c['despues'] . '».'];
    }
    usort($linea, fn($a, $b) => strcmp((string)$b['fecha_hora'], (string)$a['fecha_hora']));
    return $linea;
}
