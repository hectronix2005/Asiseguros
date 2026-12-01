<?php
/**
 * CRM comercial: usuarios del equipo, notas y motivos de cierre.
 *
 * Los datos viven fuera de public_html, junto a los de las solicitudes:
 *   comercial-usuarios.json  usuarios y hashes (nunca la contraseña)
 *   comercial-motivos.json   lista editable de motivos de pérdida
 *   crm-notas.csv            notas y cambios de estado; solo se agrega, no se edita
 * Los perfiles, el registro de seguridad y las correcciones están en crm-registro.php.
 *
 * Cada cambio de estado también se registra en seguimiento.csv (registrar_estado),
 * para que el panel de administración y el reporte diario vean lo mismo.
 *
 * Requiere solicitudes.php (dir_datos, leer_csv, solicitudes).
 */

declare(strict_types=1);

require_once __DIR__ . '/solicitudes.php';
require_once __DIR__ . '/crm-registro.php';

const CRM_MAX_FALLOS = 5;
const CRM_BLOQUEO_SEG = 900;      // 15 minutos
const CRM_MAX_FALLOS_IP = 30;     // por IP y ventana; el bloqueo fino es por usuario
const CRM_CLAVE_MIN = 10;

const MOTIVOS_PREDETERMINADOS = [
    'Precio', 'Compró con otra aseguradora o agencia', 'No contesta', 'Ya tenía seguro',
    'No calificaba para el producto', 'Desistió', 'Otro',
];

/* ---------------- Almacenamiento ---------------- */

function crm_escribir_json(string $ruta, array $datos): bool
{
    $tmp = $ruta . '.tmp';
    $json = json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false || @file_put_contents($tmp, $json, LOCK_EX) !== strlen($json)) return false;
    @chmod($tmp, 0640);
    return @rename($tmp, $ruta);
}

function crm_leer_json(string $ruta): array
{
    if (!is_file($ruta)) return [];
    $d = json_decode((string)@file_get_contents($ruta), true);
    return is_array($d) ? $d : [];
}

/**
 * Ejecuta $fn con el candado del CRM: mientras tanto nadie más lee y reescribe
 * los usuarios ni los intentos. $fn no debe llamar a otra función que tome el
 * candado (se quedaría esperándose a sí misma).
 */
function crm_con_candado(callable $fn, mixed $siFalla): mixed
{
    $fh = @fopen(dir_datos() . '/.comercial.candado', 'c');
    if ($fh === false || !flock($fh, LOCK_EX)) {
        if ($fh !== false) fclose($fh);
        error_log('AsiSeguros: no se pudo tomar el candado del CRM.');
        return $siFalla;
    }
    try {
        return $fn();
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/** Como crm_leer_json, pero null si el archivo existe y no se puede entender. */
function crm_leer_json_seguro(string $ruta): ?array
{
    if (!is_file($ruta)) return [];
    $crudo = @file_get_contents($ruta);
    if ($crudo === false) return null;
    $d = json_decode($crudo, true);
    return is_array($d) ? $d : null;
}

/* ---------------- Usuarios ---------------- */

function crm_archivo_usuarios(): string { return dir_datos() . '/comercial-usuarios.json'; }

/** @return array<string, array> usuario => datos */
function crm_usuarios(): array { return crm_leer_json(crm_archivo_usuarios()); }

function crm_guardar_usuarios(array $u): bool { return crm_escribir_json(crm_archivo_usuarios(), $u); }

function crm_usuario_valido(string $u): bool { return (bool)preg_match('/^[a-z0-9._-]{3,30}$/', $u); }

function crm_limpiar_texto(string $t, int $max): string
{
    return mb_substr(trim(str_replace(["\r", "\n", "\0"], ' ', $t)), 0, $max);
}

function crm_crear_usuario(string $usuario, string $nombre, string $clave, string $perfil = 'comercial'): array
{
    if (!isset(CRM_PERFILES[$perfil])) return ['ok' => false, 'error' => 'Elige un perfil válido.'];
    $usuario = strtolower(trim($usuario));
    $nombre = crm_limpiar_texto($nombre, 60);
    if (str_contains($clave, "\0")) return ['ok' => false, 'error' => 'La contraseña tiene caracteres no válidos.'];
    if (!crm_usuario_valido($usuario)) return ['ok' => false, 'error' => 'El usuario va en minúsculas, de 3 a 30 caracteres: letras, números, punto, guion o guion bajo.'];
    if (mb_strlen($nombre) < 2)        return ['ok' => false, 'error' => 'Escribe el nombre de la persona.'];
    if (mb_strlen($clave) < CRM_CLAVE_MIN) return ['ok' => false, 'error' => 'La contraseña temporal debe tener al menos ' . CRM_CLAVE_MIN . ' caracteres.'];
    $nuevo = [
        'nombre' => $nombre, 'perfil' => $perfil, 'hash' => password_hash($clave, PASSWORD_DEFAULT),
        'activo' => true, 'debe_cambiar' => true, 'fallos' => 0, 'bloqueo_hasta' => 0,
        'creado' => date('c'),
    ];
    $sinGuardar = ['ok' => false, 'error' => 'No se pudo guardar (la carpeta de datos no permite escribir).'];
    return crm_con_candado(function () use ($usuario, $nuevo, $sinGuardar) {
        $todos = crm_leer_json_seguro(crm_archivo_usuarios());
        if ($todos === null) return ['ok' => false, 'error' => 'El archivo de usuarios está dañado o no se puede leer; no se cambió nada. Pide soporte antes de crear usuarios.'];
        if (isset($todos[$usuario])) return ['ok' => false, 'error' => 'Ya existe ese usuario.'];
        $todos[$usuario] = $nuevo;
        return crm_guardar_usuarios($todos) ? ['ok' => true] : $sinGuardar;
    }, $sinGuardar);
}

function crm_actualizar_usuario(string $usuario, array $cambios): bool
{
    return crm_con_candado(function () use ($usuario, $cambios) {
        $todos = crm_leer_json_seguro(crm_archivo_usuarios());
        if ($todos === null || !isset($todos[$usuario])) return false;
        $todos[$usuario] = array_merge($todos[$usuario], $cambios);
        return crm_guardar_usuarios($todos);
    }, false);
}

/** El administrador fija una contraseña temporal; la persona la cambia al entrar. */
function crm_restablecer_clave(string $usuario, string $clave): array
{
    if (str_contains($clave, "\0")) return ['ok' => false, 'error' => 'La contraseña tiene caracteres no válidos.'];
    if (mb_strlen($clave) < CRM_CLAVE_MIN) return ['ok' => false, 'error' => 'La contraseña temporal debe tener al menos ' . CRM_CLAVE_MIN . ' caracteres.'];
    $ok = crm_actualizar_usuario($usuario, ['hash' => password_hash($clave, PASSWORD_DEFAULT),
        'debe_cambiar' => true, 'fallos' => 0, 'bloqueo_hasta' => 0]);
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'No se pudo guardar.'];
}

function crm_cambiar_clave(string $usuario, string $actual, string $nueva): array
{
    if (str_contains($nueva, "\0")) return ['ok' => false, 'error' => 'La contraseña tiene caracteres no válidos.'];
    if (mb_strlen($nueva) < CRM_CLAVE_MIN) return ['ok' => false, 'error' => 'La nueva contraseña debe tener al menos ' . CRM_CLAVE_MIN . ' caracteres.'];
    if ($nueva === $actual) return ['ok' => false, 'error' => 'La nueva contraseña debe ser distinta de la actual.'];
    // Probar la contraseña actual cuenta como un intento de entrada: mismo límite y mismo bloqueo
    $r = crm_reservar_intento($usuario);
    if ($r['estado'] === 'sin-contador') return ['ok' => false, 'error' => 'No se puede cambiar la contraseña en este momento. Inténtalo de nuevo en unos minutos.'];
    if ($r['estado'] === 'ip') return ['ok' => false, 'error' => 'Demasiados intentos. Espera unos minutos.'];
    $quien = $r['usuario'] ? crm_firma($usuario, $r['usuario']) : '';
    if ($r['estado'] !== 'seguir') {
        crm_registrar_evento('clave_fallida', $usuario, $quien, 'cuenta bloqueada');
        return ['ok' => false, 'error' => 'Demasiados intentos. Espera ' . (int)(CRM_BLOQUEO_SEG / 60) . ' minutos o pide al administrador una contraseña temporal.'];
    }
    $u = $r['usuario'];
    if (!$u || !password_verify($actual, (string)$u['hash'])) {
        crm_registrar_evento('clave_fallida', $usuario, $quien);
        return ['ok' => false, 'error' => 'La contraseña actual no es correcta.'];
    }
    $cambios = ['hash' => password_hash($nueva, PASSWORD_DEFAULT), 'debe_cambiar' => false, 'fallos' => 0, 'bloqueo_hasta' => 0];
    $sinGuardar = ['ok' => false, 'error' => 'No se pudo guardar.'];
    $res = crm_con_candado(function () use ($usuario, $u, $cambios, $sinGuardar) {
        $todos = crm_leer_json_seguro(crm_archivo_usuarios());
        // Si el administrador la restableció entre tanto, manda su contraseña temporal
        if ($todos === null || ($todos[$usuario]['hash'] ?? null) !== $u['hash']) return $sinGuardar;
        $todos[$usuario] = array_merge($todos[$usuario], $cambios);
        return crm_guardar_usuarios($todos) ? ['ok' => true, 'marca' => crm_marca($cambios['hash'])] : $sinGuardar;
    }, $sinGuardar);
    if ($res['ok']) {
        crm_devolver_intento_ip();   // fuera del candado: la función toma el suyo
        $res['registrado'] = crm_registrar_evento('clave_cambiada', $usuario, $quien);
    }
    return $res;
}

/* ---------------- Autenticación ---------------- */

/** Huella de la contraseña vigente que guarda cada sesión; si la clave cambia, deja de coincidir. */
function crm_marca(string $hash): string { return hash('sha256', $hash); }

/** La sesión vale mientras el usuario siga activo y con la misma contraseña con la que entró. */
function crm_sesion_vigente(?array $u, string $marca): bool
{
    return $u !== null && !empty($u['activo']) && hash_equals(crm_marca((string)($u['hash'] ?? '')), $marca);
}

/** IP de la conexión; en IPv6 se cuenta junto el bloque /64 de quien se conecta. */
function crm_ip(): string
{
    $ip  = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $bin = @inet_pton($ip);
    if ($bin !== false && strlen($bin) === 16 && substr($bin, 0, 12) !== str_repeat("\0", 10) . "\xff\xff") {
        return bin2hex(substr($bin, 0, 8));
    }
    return $ip;
}

function crm_archivo_intentos(): string { return dir_datos() . '/comercial-intentos.json'; }

/**
 * Cuenta el intento (por IP y por usuario) ANTES de comprobar la contraseña, todo
 * bajo el candado, para que los envíos simultáneos se cuenten uno a uno.
 * 'estado': seguir | ip | cuenta | sin-contador. Si no se puede contar, no se entra.
 * @return array{estado:string, usuario?:?array}
 */
function crm_reservar_intento(string $usuario): array
{
    $sin = ['estado' => 'sin-contador'];
    return crm_con_candado(function () use ($usuario, $sin) {
        $ahora = time();
        $ips = crm_leer_json_seguro(crm_archivo_intentos());
        if ($ips === null) {   // dañado: este intento se rechaza y el contador empieza de nuevo
            error_log('AsiSeguros: el contador de accesos del CRM estaba dañado.');
            crm_escribir_json(crm_archivo_intentos(), []);
            return $sin;
        }
        // Fuera los vencidos y cualquier registro con valores que no cuadren
        $ips = array_filter($ips, fn($r) => is_array($r) && is_int($r['n'] ?? null) && is_int($r['t'] ?? null)
            && $r['t'] <= $ahora && $ahora - $r['t'] <= CRM_BLOQUEO_SEG);

        $k = md5(crm_ip());
        if (($ips[$k]['n'] ?? 0) >= CRM_MAX_FALLOS_IP) return ['estado' => 'ip'];

        $todos = crm_leer_json_seguro(crm_archivo_usuarios());
        if ($todos === null) {
            error_log('AsiSeguros: el archivo de usuarios del CRM no se puede leer.');
            return $sin;
        }
        $u = crm_usuario_valido($usuario) ? ($todos[$usuario] ?? null) : null;
        $bloqueo = (int)($u['bloqueo_hasta'] ?? 0);
        $bloqueada = $bloqueo > $ahora;

        $ips[$k] = ['n' => ($ips[$k]['n'] ?? 0) + 1, 't' => $ahora];
        if (!crm_escribir_json(crm_archivo_intentos(), $ips)) return $sin;
        if ($u && !$bloqueada) {
            // Un bloqueo ya vencido empieza de cero: vuelven a ser CRM_MAX_FALLOS intentos
            $fallos = ($bloqueo > 0 ? 0 : (int)($u['fallos'] ?? 0)) + 1;
            $todos[$usuario] = array_merge($u, ['fallos' => $fallos,
                'bloqueo_hasta' => $fallos >= CRM_MAX_FALLOS ? $ahora + CRM_BLOQUEO_SEG : 0]);
        }
        // Se guarda siempre: un fallo de disco responde igual exista o no el usuario
        if (!crm_guardar_usuarios($todos)) return $sin;
        return ['estado' => $bloqueada ? 'cuenta' : 'seguir', 'usuario' => $u];
    }, $sin);
}

/** Descuenta de la IP el intento que resultó correcto; los fallidos siguen contando. */
function crm_devolver_intento_ip(): void
{
    crm_con_candado(function () {
        $ips = crm_leer_json_seguro(crm_archivo_intentos()) ?? [];
        $k = md5(crm_ip());
        if (!isset($ips[$k]['n'])) return true;
        $ips[$k]['n'] = max(0, (int)$ips[$k]['n'] - 1);
        return crm_escribir_json(crm_archivo_intentos(), $ips);
    }, false);
}

/** Tras un acceso correcto el usuario vuelve a cero. */
function crm_limpiar_intentos(string $usuario): void
{
    crm_devolver_intento_ip();
    if (!crm_actualizar_usuario($usuario, ['fallos' => 0, 'bloqueo_hasta' => 0, 'ultimo_acceso' => date('c')])) {
        error_log('AsiSeguros: no se pudo reiniciar el contador de un usuario del CRM.');
    }
}

/**
 * Comprueba usuario y contraseña. El mensaje de error es el mismo si el usuario
 * no existe, está inactivo o bloqueado o la clave falla, para no revelar qué usuarios hay.
 * @return array{ok:bool, error?:string, usuario?:string, marca?:string}
 */
function crm_autenticar(string $usuario, string $clave): array
{
    $usuario = strtolower(trim($usuario));
    $r = crm_reservar_intento($usuario);
    if ($r['estado'] === 'sin-contador') return ['ok' => false, 'error' => 'No se puede iniciar sesión en este momento. Inténtalo de nuevo en unos minutos.'];
    if ($r['estado'] === 'ip') return ['ok' => false, 'error' => 'Demasiados intentos. Espera unos minutos.'];
    $u = $r['estado'] === 'seguir' ? $r['usuario'] : null;   // bloqueada: se trata como clave mala

    // Con usuario inexistente se hace una operación del mismo costo, para que el tiempo no delate si existe
    if ($u) {
        $bien = password_verify($clave, (string)($u['hash'] ?? ''));
    } else {
        password_hash('relleno-de-tiempo', PASSWORD_DEFAULT);   // texto fijo: nunca lo que envían
        $bien = false;
    }

    if (!$u || empty($u['activo']) || !$bien) {
        // Lo que se escribió solo se anota si es un usuario que existe: ahí a veces se teclea la contraseña
        $existe = $r['usuario'] ?? null;
        crm_registrar_evento($r['estado'] === 'cuenta' ? 'entrada_bloqueada' : 'entrada_fallida',
            $existe ? $usuario : '', $existe ? crm_firma($usuario, $existe) : '(usuario que no existe)',
            $u && empty($u['activo']) ? 'usuario desactivado' : '');
        return ['ok' => false, 'error' => 'Usuario o contraseña incorrectos. Tras varios fallos hay que esperar '
            . (int)(CRM_BLOQUEO_SEG / 60) . ' minutos o pedir al administrador una contraseña temporal.'];
    }
    crm_limpiar_intentos($usuario);
    if (!crm_registrar_evento('entrada', $usuario, crm_firma($usuario, $u))) {
        return ['ok' => false, 'error' => 'No se puede iniciar sesión en este momento. Inténtalo de nuevo en unos minutos.'];
    }
    return ['ok' => true, 'usuario' => $usuario, 'marca' => crm_marca((string)$u['hash'])];
}

/* ---------------- Motivos de pérdida ---------------- */

function crm_motivos(): array
{
    $m = crm_leer_json(dir_datos() . '/comercial-motivos.json');
    $m = array_values(array_filter(array_map(fn($x) => crm_limpiar_texto((string)$x, 60), $m), fn($x) => $x !== ''));
    return $m ?: MOTIVOS_PREDETERMINADOS;
}

function crm_guardar_motivos(array $lista): array
{
    $lista = array_values(array_unique(array_filter(array_map(fn($x) => crm_limpiar_texto((string)$x, 60), $lista), fn($x) => $x !== '')));
    if (count($lista) < 2)  return ['ok' => false, 'error' => 'Deja al menos dos motivos.'];
    if (count($lista) > 20) return ['ok' => false, 'error' => 'Máximo 20 motivos.'];
    return crm_escribir_json(dir_datos() . '/comercial-motivos.json', $lista)
        ? ['ok' => true] : ['ok' => false, 'error' => 'No se pudo guardar.'];
}

/* ---------------- Notas y cambios de estado ---------------- */

const CRM_COLUMNAS = ['radicado', 'fecha_hora', 'usuario', 'nombre', 'tipo', 'estado', 'motivo', 'valor', 'comentario'];

function crm_archivo_notas(): string { return dir_datos() . '/crm-notas.csv'; }

/** Notas por radicado, de la más antigua a la más reciente. */
function crm_notas(): array
{
    $n = [];
    foreach (leer_csv(crm_archivo_notas()) as $f) {
        if (($f['radicado'] ?? '') !== '') $n[$f['radicado']][] = $f;
    }
    return $n;
}

/**
 * Agrega una nota o un cambio de estado.
 *  - Perdida: exige motivo de la lista y un comentario de al menos 10 caracteres.
 *  - Ganada: exige comentario (póliza, aseguradora…); el valor es opcional.
 */
function crm_registrar(string $radicado, string $usuario, string $nombre, string $tipo,
                       string $estado, string $motivo, string $valor, string $comentario): array
{
    $comentario = trim(str_replace(["\r", "\0"], '', $comentario));
    $motivo = crm_limpiar_texto($motivo, 60);
    $valorNum = preg_replace('/[^\d]/', '', $valor);

    if (!preg_match('/^[A-F0-9]{8}$/', $radicado)) return ['ok' => false, 'error' => 'Radicado no válido.'];
    if (!in_array($tipo, ['nota', 'estado'], true)) return ['ok' => false, 'error' => 'Acción no válida.'];
    if (mb_strlen($comentario) > 1000) return ['ok' => false, 'error' => 'El comentario es demasiado largo (máximo 1000 caracteres).'];

    if ($tipo === 'nota') {
        if (mb_strlen($comentario) < 3) return ['ok' => false, 'error' => 'Escribe la nota.'];
        $estado = $motivo = $valorNum = '';
    } else {
        if (!isset(ESTADOS[$estado])) return ['ok' => false, 'error' => 'Estado no válido.'];
        if ($estado === 'perdida') {
            if (!in_array($motivo, crm_motivos(), true)) return ['ok' => false, 'error' => 'Elige el motivo por el que no se logró el negocio.'];
            if (mb_strlen($comentario) < 10) return ['ok' => false, 'error' => 'Explica con un comentario (mínimo 10 caracteres) por qué no se logró.'];
        } else {
            $motivo = '';
        }
        if ($estado === 'descartada' && mb_strlen($comentario) < 3) {
            return ['ok' => false, 'error' => 'Anota por qué se descarta (prueba, duplicada, no es un cliente…).'];
        }
        if ($estado === 'ganada') {
            if (mb_strlen($comentario) < 3) return ['ok' => false, 'error' => 'Anota la póliza, la aseguradora o cómo se cerró el negocio.'];
            if (strlen($valorNum) > 12) return ['ok' => false, 'error' => 'El valor es demasiado grande.'];
        } else {
            $valorNum = '';
        }
        $r = registrar_estado($radicado, $estado, $nombre, mb_substr($comentario, 0, 300));
        if (!$r['ok']) return $r;
    }

    $g = crm_agregar_fila([$radicado, date('c'), $usuario, mb_substr($nombre, 0, 120), $tipo, $estado, $motivo, $valorNum, $comentario]);
    if (!$g['ok'] && $tipo === 'estado') {
        return ['ok' => false, 'error' => 'El estado sí cambió, pero el comentario, el motivo y el valor no quedaron en el historial. No repitas el cambio; avisa al administrador.'];
    }
    return $g;
}

function crm_agregar_fila(array $fila): array
{
    return anexar_csv(crm_archivo_notas(), CRM_COLUMNAS, $fila)
        ? ['ok' => true] : ['ok' => false, 'error' => 'No se pudo guardar la nota en el historial.'];
}

/* ---------------- Asignación de responsable ---------------- */

function crm_archivo_asignaciones(): string { return dir_datos() . '/crm-asignaciones.csv'; }

/** Responsable vigente por radicado: la última asignación gana ('' = sin responsable). */
function crm_asignaciones(): array
{
    $a = [];
    foreach (leer_csv(crm_archivo_asignaciones()) as $f) {
        if (($f['radicado'] ?? '') !== '') $a[$f['radicado']] = $f['responsable'] ?? '';
    }
    return array_filter($a, fn($r) => $r !== '');
}

/** Asigna la solicitud a un usuario activo del equipo, o la deja sin responsable (''). */
function crm_asignar(string $radicado, string $responsable, string $porUsuario, string $porNombre): array
{
    if (!preg_match('/^[A-F0-9]{8}$/', $radicado)) return ['ok' => false, 'error' => 'Radicado no válido.'];
    $equipo = crm_usuarios();
    if ($responsable !== '' && empty($equipo[$responsable]['activo'])) return ['ok' => false, 'error' => 'Esa persona no está activa en el equipo.'];
    $existe = false;
    foreach (leer_csv(dir_datos() . '/autorizaciones.csv') as $x) {
        if (($x['radicado'] ?? '') === $radicado) { $existe = true; break; }
    }
    if (!$existe) return ['ok' => false, 'error' => 'No existe una solicitud con ese radicado.'];
    if ((crm_asignaciones()[$radicado] ?? '') === $responsable) return ['ok' => true];

    if (!anexar_csv(crm_archivo_asignaciones(), ['radicado', 'fecha_hora', 'por', 'responsable'],
            [$radicado, date('c'), $porUsuario, $responsable])) {
        return ['ok' => false, 'error' => 'No se pudo guardar la asignación.'];
    }

    $texto = $responsable === '' ? 'Dejó la solicitud sin responsable.'
        : ($responsable === $porUsuario ? 'Tomó la solicitud.' : 'Asignó la solicitud a ' . $equipo[$responsable]['nombre'] . ' (' . $responsable . ').');
    $r = crm_agregar_fila([$radicado, date('c'), $porUsuario, mb_substr($porNombre, 0, 120), 'nota', '', '', '', $texto]);
    return $r['ok'] ? $r : ['ok' => false, 'error' => 'El responsable cambió, pero no quedó en el historial de la solicitud. Avisa al administrador.'];
}

/** Cifras del embudo: estados, cierre, motivos de pérdida y valor ganado. */
function crm_resumen(array $sol): array
{
    $r = ['estados' => array_fill_keys(array_keys(ESTADOS), 0), 'motivos' => [], 'valor_ganado' => 0, 'total' => count($sol)];
    $notas = crm_notas();
    foreach ($sol as $s) {
        $e = $s['estado'] ?? 'nueva';
        $r['estados'][$e]++;
        // Motivo y valor salen del último cambio a perdida / ganada de cada solicitud
        foreach (array_reverse($notas[$s['radicado'] ?? ''] ?? []) as $n) {
            if ($n['tipo'] === 'estado' && $n['estado'] === $e) {
                if ($e === 'perdida' && $n['motivo'] !== '') $r['motivos'][$n['motivo']] = ($r['motivos'][$n['motivo']] ?? 0) + 1;
                if ($e === 'ganada') $r['valor_ganado'] += (int)$n['valor'];
                break;
            }
        }
    }
    arsort($r['motivos']);
    $asig = crm_asignaciones();
    $r['equipo'] = [];
    foreach ($sol as $x) {
        $u = $asig[$x['radicado'] ?? ''] ?? '';
        $k = $u === '' ? '' : $u;
        $r['equipo'][$k] ??= ['asignadas' => 0, 'ganadas' => 0, 'perdidas' => 0];
        $r['equipo'][$k]['asignadas']++;
        if (($x['estado'] ?? '') === 'ganada')  $r['equipo'][$k]['ganadas']++;
        if (($x['estado'] ?? '') === 'perdida') $r['equipo'][$k]['perdidas']++;
    }
    $cerradas = $r['estados']['ganada'] + $r['estados']['perdida'];
    $r['cierre'] = $cerradas ? round($r['estados']['ganada'] * 100 / $cerradas) : null;
    return $r;
}
