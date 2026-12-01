<?php
/**
 * Panel de documentos legales de AsiSeguros.
 *
 * Permite cargar los .docx de la política y los términos, y
 * publicarlos como páginas del sitio sin tocar código.
 *
 * Seguridad: escribe archivos en la raíz del sitio, así que el acceso va con
 * contraseña. La contraseña se define en el primer acceso y se guarda como hash.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('America/Bogota');

require __DIR__ . '/lib/docx.php';
require __DIR__ . '/lib/paginas.php';
require __DIR__ . '/lib/solicitudes.php';
require __DIR__ . '/lib/reporte.php';
require __DIR__ . '/lib/crm.php';

const ARCHIVO_CLAVE = __DIR__ . '/.clave.php';
const ARCHIVO_INTENTOS = __DIR__ . '/.intentos.json';
const MAX_INTENTOS = 5;
const BLOQUEO_SEG = 900;   // 15 minutos

session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict',
    'secure' => (($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')]);
session_name('asiadmin');
session_start();

// Token contra envíos de formularios desde otros sitios. La cookie ya es
// SameSite=Strict; esto es una segunda barrera para todo lo que se envía al panel.
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
function token_valido(): bool {
    $enviado = $_POST['csrf'] ?? '';
    return is_string($enviado) && hash_equals((string)($_SESSION['csrf'] ?? ''), $enviado);
}

$aviso = null;
$tipoAviso = 'error';
$hayClave = is_file(ARCHIVO_CLAVE);

function hashGuardado(): ?string {
    if (!is_file(ARCHIVO_CLAVE)) return null;
    $v = include ARCHIVO_CLAVE;
    return is_string($v) ? $v : null;
}

/**
 * Quién intenta entrar: la IP de la conexión (X-Forwarded-For lo escribe quien
 * envía). En IPv6 una conexión dispone de un bloque /64 entero, así que se cuenta
 * junto; las IPv4 escritas como IPv6 (::ffff:) se cuentan una por una.
 */
function ip(): string {
    $ip  = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $bin = @inet_pton($ip);
    if ($bin !== false && strlen($bin) === 16 && substr($bin, 0, 12) !== str_repeat("\0", 10) . "\xff\xff") {
        return bin2hex(substr($bin, 0, 8));
    }
    return $ip;
}

/**
 * Lee, cambia y guarda el contador bajo un mismo bloqueo, para que los envíos
 * simultáneos se cuenten uno a uno. Devuelve false si no se pudo contar.
 */
function cambiarIntentos(callable $cambio): bool {
    $fh = @fopen(ARCHIVO_INTENTOS, 'c+');
    if ($fh === false || !flock($fh, LOCK_EX)) {
        if ($fh !== false) fclose($fh);
        error_log('AsiSeguros: no se pudo abrir el contador de accesos al panel.');
        return false;
    }
    $crudo = trim((string)stream_get_contents($fh));
    $d     = $crudo === '' ? [] : json_decode($crudo, true);
    $sano  = is_array($d);
    if (!$sano) {   // dañado: este intento se rechaza y el contador empieza de nuevo
        error_log('AsiSeguros: el contador de accesos al panel estaba dañado.');
        $d = [];
    }
    $ahora = time();
    // Fuera los vencidos y cualquier registro con valores que no cuadren.
    $d = array_filter($d, fn($r) => is_array($r) && is_int($r['n'] ?? null) && is_int($r['t'] ?? null)
        && $r['t'] <= $ahora && $ahora - $r['t'] <= BLOQUEO_SEG);
    if ($sano) $cambio($d);
    $nuevo    = (string)json_encode((object)$d);
    $guardado = ftruncate($fh, 0) && rewind($fh)
        && fwrite($fh, $nuevo) === strlen($nuevo) && fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    if (!$guardado) error_log('AsiSeguros: no se pudo guardar el contador de accesos al panel.');
    return $sano && $guardado;
}

/**
 * Cuenta el intento ANTES de comprobar la contraseña. Devuelve 0 si puede
 * seguir, los segundos que debe esperar si está bloqueado, o null si no se pudo
 * contar (en ese caso no se deja entrar).
 */
function reservarIntento(): ?int {
    $espera = 0;
    $contado = cambiarIntentos(function (array &$d) use (&$espera) {
        $k = md5(ip());
        $r = $d[$k] ?? ['n' => 0, 't' => time()];
        if ($r['n'] >= MAX_INTENTOS) {
            $espera = max(1, BLOQUEO_SEG - (time() - $r['t']));
            return;
        }
        $d[$k] = ['n' => $r['n'] + 1, 't' => time()];
    });
    return $contado ? $espera : null;
}

function limpiarIntentos(): void {
    cambiarIntentos(function (array &$d) { unset($d[md5(ip())]); });
}

/* ---------------- Acciones ---------------- */
$accion = $_POST['accion'] ?? '';

// Ninguna acción se ejecuta sin el token, tampoco la entrada. Un envío rechazado
// no cuenta como intento de acceso.
if ($accion !== '' && !token_valido()) {
    $aviso = 'La página caducó. Vuelve a intentarlo.';
    $accion = '';
}

if ($accion === 'definir_clave' && !$hayClave) {
    $c1 = (string)($_POST['clave'] ?? '');
    $c2 = (string)($_POST['clave2'] ?? '');
    if (mb_strlen($c1) < 10) {
        $aviso = 'La contraseña debe tener al menos 10 caracteres.';
    } elseif ($c1 !== $c2) {
        $aviso = 'Las dos contraseñas no coinciden.';
    } else {
        $hash = password_hash($c1, PASSWORD_DEFAULT);
        $contenido = "<?php\n// Generado por el panel. No editar a mano.\nreturn " . var_export($hash, true) . ";\n";
        if (@file_put_contents(ARCHIVO_CLAVE, $contenido) === false) {
            $aviso = 'No se pudo guardar la contraseña. Revisa los permisos de la carpeta admin.';
        } else {
            @chmod(ARCHIVO_CLAVE, 0640);
            $_SESSION['ok'] = true;
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            $hayClave = true;
            $aviso = 'Contraseña creada. Ya puedes cargar los documentos.';
            $tipoAviso = 'ok';
        }
    }
}

if ($accion === 'entrar') {
    $espera = reservarIntento();
    if ($espera === null) {
        $aviso = 'No se puede iniciar sesión en este momento. Inténtalo de nuevo en unos minutos.';
    } elseif ($espera > 0) {
        $aviso = 'Demasiados intentos fallidos. Espera ' . ceil($espera / 60) . ' minutos.';
    } elseif (password_verify((string)($_POST['clave'] ?? ''), (string)hashGuardado())) {
        session_regenerate_id(true);
        $_SESSION['ok'] = true;
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        limpiarIntentos();
    } else {
        $aviso = 'Contraseña incorrecta.';
    }
}

if ($accion === 'salir') {
    $_SESSION = [];
    session_destroy();
    header('Location: index.php');
    exit;
}

$dentro = !empty($_SESSION['ok']);

// Pestaña activa: documentos (por defecto), internos o solicitudes
$vista = in_array($_GET['ver'] ?? '', ['solicitudes', 'internos', 'equipo', 'comercial', 'registro'], true) ? $_GET['ver'] : 'documentos';
$busca = trim((string)($_GET['q'] ?? ''));

$estadoFiltro = (string)($_GET['estado'] ?? '');
if ($estadoFiltro !== 'sin_atender' && !isset(ESTADOS[$estadoFiltro])) $estadoFiltro = '';

if ($dentro && ($_GET['exportar'] ?? '') === '1') {
    exportar_csv(solicitudes($busca, $estadoFiltro));
}

// Equipo del CRM: solo un administrador con sesión crea, desactiva, cambia de perfil o restablece usuarios.
if (in_array($accion, ['crear_comercial', 'activar_comercial', 'clave_comercial', 'perfil_comercial', 'guardar_motivos'], true) && $dentro) {
    if (!token_valido()) {
        $aviso = 'La sesión caducó. Vuelve a intentarlo.';
    } else {
        $usuarioCom = strtolower(trim((string)($_POST['usuario'] ?? '')));
        $perfilCom = is_string($_POST['perfil'] ?? null) ? $_POST['perfil'] : '';
        $evento = null;   // lo que se anota si la acción sale bien: [evento, usuario, detalle]
        if ($accion === 'crear_comercial') {
            $r = crm_crear_usuario($usuarioCom, (string)($_POST['nombre'] ?? ''), (string)($_POST['clave'] ?? ''), $perfilCom);
            $aviso = $r['ok'] ? 'Usuario «' . htmlspecialchars($usuarioCom) . '» creado. Debe cambiar la contraseña al entrar.' : $r['error'];
            if ($r['ok']) $evento = ['admin_crear', $usuarioCom, 'perfil ' . CRM_PERFILES[$perfilCom]];
        } elseif ($accion === 'clave_comercial') {
            $r = crm_restablecer_clave($usuarioCom, (string)($_POST['clave'] ?? ''));
            $aviso = $r['ok'] ? 'Contraseña temporal fijada. La persona deberá cambiarla al entrar.' : $r['error'];
            if ($r['ok']) $evento = ['admin_clave', $usuarioCom, ''];
        } elseif ($accion === 'activar_comercial') {
            $activar = ($_POST['activo'] ?? '') === '1';
            $r = ['ok' => crm_actualizar_usuario($usuarioCom, ['activo' => $activar])];
            $aviso = $r['ok'] ? ($activar ? 'Usuario activado.' : 'Usuario desactivado: su sesión se cierra en su próxima acción.') : 'No se pudo guardar.';
            if ($r['ok']) $evento = [$activar ? 'admin_activar' : 'admin_desactivar', $usuarioCom, ''];
        } elseif ($accion === 'perfil_comercial') {
            $antes = crm_perfil(crm_usuarios()[$usuarioCom] ?? null);
            $r = ['ok' => isset(CRM_PERFILES[$perfilCom]) && crm_actualizar_usuario($usuarioCom, ['perfil' => $perfilCom])];
            $aviso = $r['ok'] ? 'Perfil actualizado.' : 'No se pudo cambiar el perfil.';
            if ($r['ok']) $evento = ['admin_perfil', $usuarioCom, CRM_PERFILES[$antes] . ' → ' . CRM_PERFILES[$perfilCom]];
        } else {
            $r = crm_guardar_motivos(preg_split('/\R/', (string)($_POST['motivos'] ?? '')) ?: []);
            $aviso = $r['ok'] ? 'Motivos guardados.' : $r['error'];
            if ($r['ok']) $evento = ['admin_motivos', '', ''];
        }
        $tipoAviso = $r['ok'] ? 'ok' : 'error';
        // La clave del panel es una sola: queda como «admin», sin identificar a la persona
        if ($evento && !crm_registrar_evento($evento[0], $evento[1], 'admin', $evento[2])) {
            $aviso .= ' Pero no quedó en el registro de seguridad.'; $tipoAviso = 'error';
        }
        $vista = 'equipo';
    }
}

if ($accion === 'reporte_ahora' && $dentro) {
    if (!token_valido()) {
        $aviso = 'La sesión caducó. Vuelve a intentarlo.';
    } else {
        $r = enviar_reporte(destinos_reporte());
        $aviso = $r['enviados']
            ? 'Reporte enviado a ' . htmlspecialchars(implode(' y ', $r['enviados'])) . '.'
            : 'No se pudo enviar el reporte. Revisa el correo del hosting.';
        $tipoAviso = $r['enviados'] ? 'ok' : 'error';
    }
}

if ($accion === 'guardar_correos' && $dentro) {
    if (!token_valido()) {
        $aviso = 'La sesión caducó. Vuelve a intentarlo.';
        $tipoAviso = 'error';
    } else {
        $trozos = fn(string $t): array => preg_split('/[\s,;]+/', trim($t), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $principal = limpiar_correos([(string)($_POST['principal'] ?? '')]);
        $copias    = $trozos((string)($_POST['copias'] ?? ''));
        $reporte   = $trozos((string)($_POST['reporte'] ?? ''));
        $malas = array_values(array_filter(array_merge($copias, $reporte, [trim((string)($_POST['principal'] ?? ''))]),
            fn($c) => $c !== '' && !filter_var($c, FILTER_VALIDATE_EMAIL)));
        if (!$principal) {
            $aviso = 'El destino principal debe ser una dirección de correo válida.';
            $tipoAviso = 'error';
        } elseif ($malas) {
            $aviso = 'Direcciones no válidas: ' . htmlspecialchars(implode(', ', array_slice($malas, 0, 5))) . '. No se guardó nada.';
            $tipoAviso = 'error';
        } elseif (count($copias) > 10 || count($reporte) > 10) {
            $aviso = 'Máximo 10 direcciones por lista.';
            $tipoAviso = 'error';
        } elseif (!limpiar_correos($reporte)) {
            $aviso = 'El reporte diario necesita al menos una dirección.';
            $tipoAviso = 'error';
        } elseif (guardar_config_correos($principal[0], limpiar_correos($copias), limpiar_correos($reporte))) {
            $aviso = 'Correos guardados. Valen desde ya para los avisos nuevos.';
            $tipoAviso = 'ok';
        } else {
            $aviso = 'No se pudo guardar (la carpeta de datos no permite escribir).';
            $tipoAviso = 'error';
        }
    }
}

if ($accion === 'reenviar_historial' && $dentro) {
    if (!token_valido()) {
        $aviso = 'La sesión caducó. Vuelve a intentarlo.';
    } else {
        // Lo envía el cron (cada 10 minutos), por el mismo camino del reporte diario.
        $pedido = @file_put_contents(marca_reenvio(), date('c') . "\n") !== false;
        $aviso = $pedido
            ? 'Reenvío programado: saldrá en los próximos 10 minutos a ' . htmlspecialchars(destino_principal()) . ' y a las copias.'
            : 'No se pudo programar el reenvío (carpeta de datos sin permiso de escritura).';
        $tipoAviso = $pedido ? 'ok' : 'error';
    }
}

if (!empty($_SESSION['aviso_ok'])) {
    $aviso = htmlspecialchars($_SESSION['aviso_ok']);
    $tipoAviso = 'ok';
    unset($_SESSION['aviso_ok']);
}

if ($accion === 'publicar' && $dentro) {
    $clave = (string)($_POST['documento'] ?? '');
    $docs = documentos_disponibles();
    $internos = documentos_internos();
    $esInterno = ($_POST['interno'] ?? '') === '1';

    if ($esInterno ? !isset($internos[$clave]) : !isset($docs[$clave])) {
        $aviso = 'Documento no válido.';
    } elseif (!isset($_FILES['archivo']) || $_FILES['archivo']['error'] !== UPLOAD_ERR_OK) {
        $codigos = [
            UPLOAD_ERR_INI_SIZE => 'El archivo supera el tamaño permitido por el servidor.',
            UPLOAD_ERR_FORM_SIZE => 'El archivo es demasiado grande.',
            UPLOAD_ERR_PARTIAL => 'La carga se interrumpió. Inténtalo otra vez.',
            UPLOAD_ERR_NO_FILE => 'No seleccionaste ningún archivo.',
        ];
        $aviso = $codigos[$_FILES['archivo']['error'] ?? -1] ?? 'No se pudo recibir el archivo.';
    } else {
        $tmp = $_FILES['archivo']['tmp_name'];
        $nombre = (string)$_FILES['archivo']['name'];

        if (strtolower(pathinfo($nombre, PATHINFO_EXTENSION)) !== 'docx') {
            $aviso = 'El archivo debe ser .docx. Si lo tienes en PDF, ábrelo en Word y guárdalo como .docx.';
        } elseif ($_FILES['archivo']['size'] > 8 * 1024 * 1024) {
            $aviso = 'El archivo supera los 8 MB.';
        } else {
            // Envuelto a propósito: un fallo al convertir debe mostrarse como
            // aviso, nunca como un error 500 que deje el panel inservible.
            try {
                $r = docx_a_html($tmp);
            } catch (Throwable $e) {
                error_log('AsiSeguros panel: ' . $e->getMessage());
                $r = ['ok' => false, 'error' => 'No se pudo leer el documento: ' . $e->getMessage()];
            }
            if (!$r['ok']) {
                $aviso = $r['error'];
            } else {
                $fecha = trim((string)($_POST['fecha'] ?? '')) ?: strftime_es();
                $pub = $esInterno ? guardar_interno($clave, $r['html'], $fecha)
                                  : publicar_documento($clave, $r['html'], $fecha);
                if (!$pub['ok']) {
                    $aviso = $pub['error'];
                } else {
                    // Se guarda el .docx original como respaldo de lo que aprobó legal.
                    $dirOrig = __DIR__ . '/originales';
                    if (!is_dir($dirOrig)) @mkdir($dirOrig, 0750, true);
                    @move_uploaded_file($tmp, $dirOrig . '/' . date('Ymd-His') . '-' . preg_replace('/[^A-Za-z0-9._-]/', '_', $nombre));

                    $aviso = $esInterno
                        ? 'Guardado. Solo se ve en esta pestaña; no se publica en el sitio.'
                        : 'Publicado en <strong>' . htmlspecialchars($pub['archivo']) . '</strong>. '
                          . '<a href="../' . htmlspecialchars($pub['archivo']) . '" target="_blank">Ver la página</a>.';
                    $tipoAviso = 'ok';
                }
            }
        }
    }
}

function strftime_es(): string {
    $meses = ['enero','febrero','marzo','abril','mayo','junio','julio','agosto',
              'septiembre','octubre','noviembre','diciembre'];
    return $meses[(int)date('n') - 1] . ' de ' . date('Y');
}

function estadoDocumento(array $doc): array {
    $ruta = RAIZ_SITIO . '/' . $doc['archivo'];
    if (!is_file($ruta)) return ['existe' => false, 'fecha' => null];
    return ['existe' => true, 'fecha' => date('d/m/Y H:i', (int)filemtime($ruta))];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Documentos legales · AsiSeguros</title>
<!-- Rutas absolutas: el panel cuelga de /admin/, no de la raíz. -->
<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
  :root { --primary:#0f2441; --secondary:#7df89a; --accent:#4db7b3; --gray-50:#f8fafc;
          --gray-200:#e2e8f0; --gray-400:#94a3b8; --gray-500:#64748b; --gray-600:#475569; }
  * { box-sizing:border-box; margin:0; padding:0; }
  body { font-family:Montserrat,system-ui,sans-serif; background:var(--gray-50); color:var(--gray-600); line-height:1.6; }
  .barra { background:var(--primary); color:#fff; padding:16px 0; }
  .cont { max-width:820px; margin:0 auto; padding:0 20px; }
  .barra .cont { display:flex; justify-content:space-between; align-items:center; }
  .barra h1 { font-size:1.05rem; font-weight:700; }
  .barra a, .barra button { color:rgba(255,255,255,.75); font-size:.82rem; background:none; border:0; cursor:pointer; text-decoration:none; font-family:inherit; }
  main { padding:36px 0 60px; }
  .aviso { padding:14px 16px; border-radius:10px; margin-bottom:24px; font-size:.9rem; }
  .aviso.ok { background:#ecfdf5; border:1px solid #a7f3d0; color:#065f46; }
  .aviso.error { background:#fef2f2; border:1px solid #fecaca; color:#991b1b; }
  .aviso a { color:inherit; }
  .tarjeta { background:#fff; border:1px solid var(--gray-200); border-radius:14px; padding:24px; margin-bottom:18px; }
  .tarjeta h2 { font-size:1.05rem; color:var(--primary); margin-bottom:6px; }
  .tarjeta .ayuda { font-size:.82rem; color:var(--gray-400); margin-bottom:16px; }
  .estado { font-size:.78rem; color:var(--gray-400); margin-bottom:14px; }
  .estado b { color:var(--accent); }
  label { display:block; font-size:.82rem; font-weight:600; color:var(--primary); margin-bottom:6px; }
  input[type=file], input[type=text], input[type=password] {
    width:100%; padding:10px 12px; border:1px solid var(--gray-200); border-radius:8px;
    font-family:inherit; font-size:.9rem; margin-bottom:14px; background:#fff; }
  .fila { display:flex; gap:14px; flex-wrap:wrap; }
  .fila > div { flex:1; min-width:200px; }
  .btn { background:var(--primary); color:#fff; border:0; padding:11px 20px; border-radius:8px;
         font-family:inherit; font-weight:600; font-size:.88rem; cursor:pointer; }
  .btn:hover { background:#1a3a5c; }
  .intro { font-size:.9rem; margin-bottom:26px; }
  .nota { font-size:.8rem; color:var(--gray-400); margin-top:22px; line-height:1.7; }
  .pestanas { display:flex; gap:4px; margin-bottom:24px; border-bottom:1px solid var(--gray-200); }
  .pestanas a { padding:10px 18px; font-size:.88rem; font-weight:600; color:var(--gray-500);
                text-decoration:none; border-bottom:2px solid transparent; margin-bottom:-1px; }
  .pestanas a.activa { color:var(--primary); border-bottom-color:var(--accent); }
  .cifras { display:grid; grid-template-columns:repeat(auto-fit,minmax(140px,1fr)); gap:12px; margin-bottom:22px; }
  .cifra { background:#fff; border:1px solid var(--gray-200); border-radius:12px; padding:16px; text-align:center; }
  .cifra b { display:block; font-size:1.6rem; color:var(--primary); line-height:1.2; }
  .cifra span { font-size:.75rem; color:var(--gray-400); text-transform:uppercase; letter-spacing:.5px; }
  .canales { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin:-8px 0 20px; font-size:.85rem; color:var(--gray-400); }
  .canal-chip { display:inline-block; background:#eef4ff; color:var(--primary); border-radius:999px; padding:2px 10px; font-size:.75rem; }
  .canal-chip b { margin-left:4px; }
  .documento { background:#fff; border:1px solid var(--gray-200); border-radius:12px; padding:28px 30px; margin-bottom:22px; font-size:.9rem; line-height:1.75; }
  .documento h2 { font-size:1.05rem; color:var(--primary); margin:26px 0 10px; }
  .documento h3 { font-size:.95rem; color:var(--primary); margin:20px 0 8px; }
  .documento p { margin-bottom:12px; }
  .documento ul, .documento ol { margin:0 0 12px 22px; }
  .documento .tabla-wrap, .documento table { max-width:100%; overflow-x:auto; }
  .documento table { border-collapse:collapse; display:block; margin-bottom:14px; }
  .documento td, .documento th { border:1px solid var(--gray-200); padding:6px 10px; vertical-align:top; }
  a.cifra { text-decoration:none; }
  .cifra-alerta { border-color:#f5b44b; background:#fff8ec; }
  .cifra-alerta b { color:#b45309; }
  .filtro-estados { display:flex; flex-wrap:wrap; gap:6px; margin:0 0 14px; }
  .filtro-estados a { font-size:.8rem; font-weight:600; color:var(--gray-600); text-decoration:none; border:1px solid var(--gray-200); background:#fff; border-radius:999px; padding:5px 12px; }
  .filtro-estados a.activo { background:var(--primary); border-color:var(--primary); color:#fff; }
  .reporte-ahora { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; font-size:.8rem; color:var(--gray-500); margin:-6px 0 18px; }
  .sol-alerta { border-color:#f5b44b; box-shadow:inset 4px 0 0 #f5b44b; }
  .sol-estado { display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:8px; font-size:.8rem; }
  .estado-chip { border-radius:999px; padding:2px 10px; font-size:.75rem; font-weight:700; }
  .estado-nueva { background:#eef2f7; color:var(--gray-600); }
  .estado-contactada { background:#e6f4ff; color:#1d4ed8; }
  .estado-cotizada { background:#efe9ff; color:#6d28d9; }
  .estado-negociacion { background:#fff4e0; color:#b45309; }
  .estado-ganada { background:#e6f7ec; color:#1f7a3f; }
  .estado-perdida { background:#fdeaea; color:#b42318; }
  .estado-descartada { background:#eef0f3; color:#64748b; }
  .sin-atender { color:#b45309; }
  .estado-desde { color:var(--gray-500); }
  .seguimiento { margin-top:14px; border-top:1px dashed var(--gray-200); padding-top:10px; }
  .seguimiento summary { cursor:pointer; font-size:.82rem; font-weight:700; color:var(--primary); }
  .seguimiento-form { display:grid; grid-template-columns:150px 1fr; gap:8px; margin:10px 0 6px; }
  .seguimiento-form select, .seguimiento-form input { margin:0; }
  .seguimiento-form select { font:inherit; font-size:.88rem; padding:10px; border:1px solid var(--gray-200); border-radius:8px; background:#fff; color:var(--gray-600); }
  .seguimiento-form input[name="nota"] { grid-column:1 / -1; }
  .seguimiento-form .btn { grid-column:1 / -1; justify-self:start; }
  .historial { margin:8px 0 0 18px; font-size:.8rem; color:var(--gray-600); line-height:1.6; }
  .paso-chip { display:inline-block; border-radius:999px; padding:2px 10px; font-size:.75rem; margin-left:4px; }
  .paso-chip.pendiente { background:#fff4e0; color:#8a5a00; }
  .paso-chip.completo { background:#e6f7ec; color:#1f7a3f; }
  .sol-origen { font-size:.8rem; color:var(--gray-400); margin-top:6px; }
  .barra-busca { display:flex; gap:10px; margin-bottom:18px; flex-wrap:wrap; }
  .barra-busca input { flex:1; min-width:200px; margin:0; }
  .correos-config { margin:0 0 18px; font-size:.85rem; }
  .correos-config summary { cursor:pointer; color:var(--primary); font-weight:600; }
  .correos-config form { display:grid; gap:10px; margin-top:10px; max-width:520px; }
  .correos-config label { display:grid; gap:4px; color:var(--gray-500); }
  .correos-config input, .correos-config textarea { font:inherit; padding:8px 10px; border:1px solid var(--gray-200); border-radius:8px; }
  .correos-config small { color:var(--gray-500); }
  .btn-sec { background:#fff; color:var(--primary); border:1px solid var(--gray-200);
             padding:11px 18px; border-radius:8px; font-family:inherit; font-weight:600;
             font-size:.85rem; cursor:pointer; text-decoration:none; display:inline-block; }
  .sol { background:#fff; border:1px solid var(--gray-200); border-radius:12px; padding:18px 20px; margin-bottom:12px; }
  .sol-cab { display:flex; justify-content:space-between; align-items:baseline; gap:12px; flex-wrap:wrap; margin-bottom:10px; }
  .sol-cab b { font-size:1rem; color:var(--primary); }
  .sol-rad { font-family:ui-monospace,monospace; font-size:.76rem; color:var(--accent); }
  .sol-fecha { font-size:.76rem; color:var(--gray-400); }
  .sol-prod { display:inline-block; background:var(--gray-50); border:1px solid var(--gray-200);
              border-radius:20px; padding:3px 12px; font-size:.76rem; color:var(--gray-600); margin-bottom:10px; }
  .sol-datos { display:grid; grid-template-columns:repeat(auto-fit,minmax(210px,1fr)); gap:6px 18px; font-size:.84rem; }
  .sol-datos div { color:var(--gray-600); }
  .sol-datos span { color:var(--gray-400); }
  .sol-msg { margin-top:10px; padding:10px 12px; background:var(--gray-50); border-radius:8px; font-size:.84rem; }
  .sol-det { margin-top:12px; padding-top:12px; border-top:1px dashed var(--gray-200); }
  .sol-det h4 { font-size:.76rem; text-transform:uppercase; letter-spacing:.5px; color:var(--gray-400); margin-bottom:8px; }
  .sol-aut { margin-top:10px; font-size:.72rem; color:var(--gray-400); line-height:1.6; }
  .vacio { background:#fff; border:1px dashed var(--gray-200); border-radius:12px; padding:40px 20px; text-align:center; color:var(--gray-400); font-size:.9rem; }
</style>
</head>
<body>

<div class="barra">
  <div class="cont">
    <h1>Documentos legales · AsiSeguros</h1>
    <?php if ($dentro): ?>
      <form method="post"><input type="hidden" name="accion" value="salir"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><button>Cerrar sesión</button></form>
    <?php endif; ?>
  </div>
</div>

<main class="cont">

<?php if ($aviso): ?>
  <div class="aviso <?= $tipoAviso ?>"><?= $aviso ?></div>
<?php endif; ?>

<?php if (!$hayClave): ?>
  <div class="tarjeta">
    <h2>Primer acceso</h2>
    <p class="ayuda">Define la contraseña que protegerá este panel. Solo se pide una vez.</p>
    <form method="post">
      <input type="hidden" name="accion" value="definir_clave">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
      <label for="c1">Contraseña (mínimo 10 caracteres)</label>
      <input type="password" id="c1" name="clave" required autocomplete="new-password">
      <label for="c2">Repetir contraseña</label>
      <input type="password" id="c2" name="clave2" required autocomplete="new-password">
      <button class="btn">Crear contraseña</button>
    </form>
  </div>

<?php elseif (!$dentro): ?>
  <div class="tarjeta">
    <h2>Acceso</h2>
    <form method="post">
      <input type="hidden" name="accion" value="entrar">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
      <label for="cl">Contraseña</label>
      <input type="password" id="cl" name="clave" required autocomplete="current-password">
      <button class="btn">Entrar</button>
    </form>
  </div>

<?php else: ?>

  <div class="pestanas">
    <a href="?ver=documentos" class="<?= $vista==='documentos'?'activa':'' ?>">Documentos legales</a>
    <a href="?ver=internos" class="<?= $vista==='internos'?'activa':'' ?>">Documentos internos</a>
    <a href="?ver=solicitudes" class="<?= $vista==='solicitudes'?'activa':'' ?>">Solicitudes de cotización</a>
    <a href="?ver=comercial" class="<?= $vista==='comercial'?'activa':'' ?>">Comercial (lectura)</a>
    <a href="?ver=equipo" class="<?= $vista==='equipo'?'activa':'' ?>">Equipo comercial</a>
    <a href="?ver=registro" class="<?= $vista==='registro'?'activa':'' ?>">Registro de seguridad</a>
  </div>

<?php if ($vista === 'internos'): ?>
  <p class="intro">
    Documentos de <strong>uso interno</strong>. Se leen aquí, con la sesión del panel, y
    no se publican en el sitio. Para actualizarlos se carga el <strong>.docx</strong>; la
    versión anterior se guarda.
  </p>

  <?php foreach (documentos_internos() as $clave => $doc):
        $int = leer_interno($clave); ?>
    <div class="tarjeta">
      <h2><?= htmlspecialchars($doc['titulo']) ?></h2>
      <p class="estado">
        <?php if (!$int['existe']): ?>
          Todavía no cargado
        <?php elseif ($int['origen'] === 'respaldo'): ?>
          Copia de la página que estuvo publicada hasta el 28-sep-2026<?= $int['fecha'] !== '' ? ' · versión de ' . htmlspecialchars($int['fecha']) : '' ?>
        <?php else: ?>
          Versión de <b><?= htmlspecialchars($int['fecha']) ?></b> · cargada el <?= $int['guardado'] ?>
        <?php endif; ?>
      </p>
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="accion" value="publicar">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
        <input type="hidden" name="interno" value="1">
        <input type="hidden" name="documento" value="<?= $clave ?>">
        <div class="fila">
          <div>
            <label>Archivo .docx</label>
            <input type="file" name="archivo" accept=".docx" required>
          </div>
          <div>
            <label>Fecha de actualización</label>
            <input type="text" name="fecha" value="<?= htmlspecialchars(strftime_es()) ?>">
          </div>
        </div>
        <button class="btn">Guardar versión nueva</button>
      </form>
    </div>
    <?php if ($int['existe']): ?>
      <article class="documento"><?= $int['html'] ?></article>
    <?php endif; ?>
  <?php endforeach; ?>

<?php elseif ($vista === 'equipo'):
      $equipo = crm_usuarios(); ?>
  <p class="intro">
    Personas que entran al <strong>modo comercial</strong>
    (<a href="/comercial/" target="_blank" rel="noopener">asiseguros.com/comercial</a>) para llevar el
    seguimiento de las solicitudes. Defines una contraseña temporal y la persona la cambia al entrar.
    Desactivar un usuario le corta el acceso al instante.
    <b>Comercial</b> ve las solicitudes, deja notas, cambia estados y asigna responsable.
    <b>Operaciones</b> hace lo mismo y además corrige nombre, teléfono y correo del cliente.
  </p>

  <div class="tarjeta">
    <h2>Usuarios</h2>
    <?php if (!$equipo): ?>
      <p class="ayuda">Todavía no hay usuarios.</p>
    <?php else: foreach ($equipo as $usr => $d): ?>
      <div class="fila" style="align-items:center;border-bottom:1px solid var(--gray-200);padding:8px 0">
        <div style="flex:1;min-width:180px">
          <b><?= htmlspecialchars($d['nombre']) ?></b> · <code><?= htmlspecialchars($usr) ?></code> · <?= CRM_PERFILES[crm_perfil($d)] ?><br>
          <small>
            <?= !empty($d['activo']) ? 'Activo' : '<b>Desactivado</b>' ?>
            <?= !empty($d['debe_cambiar']) ? ' · aún no cambia la contraseña temporal' : '' ?>
            <?= !empty($d['ultimo_acceso']) ? ' · último acceso ' . date('d/m/Y H:i', strtotime($d['ultimo_acceso']) ?: time()) : ' · nunca ha entrado' ?>
            <?= (int)($d['bloqueo_hasta'] ?? 0) > time() ? ' · <b>bloqueado por intentos</b>' : '' ?>
          </small>
        </div>
        <form method="post" style="display:flex;gap:6px;align-items:center">
          <input type="hidden" name="accion" value="perfil_comercial">
          <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
          <input type="hidden" name="usuario" value="<?= htmlspecialchars($usr) ?>">
          <select name="perfil" aria-label="Perfil" style="margin:0;width:auto">
            <?php foreach (CRM_PERFILES as $k => $v): ?><option value="<?= $k ?>" <?= crm_perfil($d) === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
          </select>
          <button class="btn btn-sec">Cambiar perfil</button>
        </form>
        <form method="post" style="display:flex;gap:6px;align-items:center">
          <input type="hidden" name="accion" value="clave_comercial">
          <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
          <input type="hidden" name="usuario" value="<?= htmlspecialchars($usr) ?>">
          <input type="text" name="clave" minlength="10" required placeholder="Nueva temporal" autocomplete="off" style="margin:0;width:150px">
          <button class="btn btn-sec">Restablecer</button>
        </form>
        <form method="post">
          <input type="hidden" name="accion" value="activar_comercial">
          <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
          <input type="hidden" name="usuario" value="<?= htmlspecialchars($usr) ?>">
          <input type="hidden" name="activo" value="<?= !empty($d['activo']) ? '0' : '1' ?>">
          <button class="btn btn-sec"><?= !empty($d['activo']) ? 'Desactivar' : 'Activar' ?></button>
        </form>
      </div>
    <?php endforeach; endif; ?>
  </div>

  <div class="tarjeta">
    <h2>Nuevo usuario</h2>
    <form method="post">
      <input type="hidden" name="accion" value="crear_comercial">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
      <div class="fila">
        <div style="flex:1;min-width:150px"><label>Usuario (minúsculas)</label>
          <input type="text" name="usuario" required pattern="[a-z0-9._-]{3,30}" maxlength="30" autocomplete="off" placeholder="paola.serrato"></div>
        <div style="flex:1;min-width:150px"><label>Nombre</label>
          <input type="text" name="nombre" required maxlength="60" autocomplete="off" placeholder="Paola Serrato"></div>
        <div style="flex:1;min-width:150px"><label>Perfil</label>
          <select name="perfil">
            <?php foreach (CRM_PERFILES as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?>
          </select></div>
        <div style="flex:1;min-width:150px"><label>Contraseña temporal (mín. 10)</label>
          <input type="text" name="clave" required minlength="10" autocomplete="off"></div>
      </div>
      <button class="btn">Crear usuario</button>
    </form>
  </div>

  <div class="tarjeta">
    <h2>Motivos de pérdida</h2>
    <p class="ayuda">Lista que ve el equipo al marcar una solicitud como «Perdida». Un motivo por línea (mínimo 2, máximo 20).</p>
    <form method="post">
      <input type="hidden" name="accion" value="guardar_motivos">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
      <textarea name="motivos" rows="8" style="width:100%;padding:10px 12px;border:1px solid var(--gray-200);border-radius:8px;font-family:inherit;font-size:.9rem;margin-bottom:14px"><?= htmlspecialchars(implode("\n", crm_motivos())) ?></textarea>
      <button class="btn">Guardar motivos</button>
    </form>
  </div>

<?php elseif ($vista === 'registro'):
      $eventos = crm_eventos(); ?>
  <p class="intro">
    Entradas, intentos fallidos y cambios de contraseña del equipo, y las acciones sobre sus usuarios.
    No guarda contraseñas. Se ven los últimos 300 movimientos y, aparte, los últimos 100 intentos fallidos. Quién abrió cada solicitud está en su ficha de <b>/comercial</b>.
  </p>
  <div class="tarjeta">
    <?php if (!$eventos): ?><p class="ayuda">Todavía no hay registros.</p><?php else: ?>
    <ol class="historial">
      <?php foreach ($eventos as $ev): ?>
        <li><?= htmlspecialchars(date('d/m/Y H:i', strtotime((string)$ev['fecha_hora']) ?: 0)) ?> ·
          <b><?= htmlspecialchars(CRM_EVENTOS[$ev['evento']] ?? $ev['evento']) ?></b>
          <?php if ($ev['usuario'] !== ''): ?> · usuario <code><?= htmlspecialchars($ev['usuario']) ?></code><?php endif; ?>
          · por <?= htmlspecialchars($ev['quien']) ?> · IP <?= htmlspecialchars($ev['ip']) ?>
          <?php if ($ev['detalle'] !== ''): ?> · <?= htmlspecialchars($ev['detalle']) ?><?php endif; ?></li>
      <?php endforeach; ?>
    </ol>
    <?php endif; ?>
  </div>

<?php elseif ($vista === 'comercial'):
    // Vista de solo lectura del CRM: no hay formularios ni acciones.
    $todas = solicitudes();
    $rs = crm_resumen($todas);
    $equipoCrm = crm_usuarios();
    $asigCrm = crm_asignaciones();
    $notasCrm = crm_notas(); ?>
  <p class="meta">Solo lectura. Las notas, los cambios de estado y las asignaciones los registra el equipo comercial en <b>/comercial</b>.</p>
  <div class="vacio" style="text-align:left;margin-bottom:16px">
    <b><?= $rs['total'] ?></b> solicitudes ·
    <b><?= $rs['estados']['ganada'] ?></b> ganadas ·
    <b><?= $rs['estados']['perdida'] ?></b> perdidas ·
    cierre <b><?= $rs['cierre'] === null ? '—' : $rs['cierre'] . '%' ?></b>
    <?php if ($rs['valor_ganado']): ?> · valor ganado declarado <b>$<?= number_format($rs['valor_ganado'], 0, ',', '.') ?></b><?php endif; ?>
    <br>
    <?php foreach (ESTADOS as $k => $v): ?><span class="estado-chip estado-<?= $k ?>"><?= $v ?> <?= $rs['estados'][$k] ?></span> <?php endforeach; ?>
    <?php if ($rs['motivos']): ?><br>Por qué se perdieron:
      <?php foreach ($rs['motivos'] as $m => $n): ?><b><?= htmlspecialchars($m) ?></b> (<?= $n ?>) · <?php endforeach; ?><?php endif; ?>
    <?php if ($rs['equipo']): ?><br>Por responsable:
      <?php foreach ($rs['equipo'] as $u => $c): ?>
        <b><?= $u === '' ? 'Sin responsable' : htmlspecialchars($equipoCrm[$u]['nombre'] ?? $u) ?></b>
        (<?= $c['asignadas'] ?> asignadas, <?= $c['ganadas'] ?> ganadas, <?= $c['perdidas'] ?> perdidas) ·
      <?php endforeach; ?><?php endif; ?>
  </div>
  <?php if (!$todas): ?><div class="vacio">Todavía no hay solicitudes.</div>
  <?php else: foreach ($todas as $s):
        $linea = crm_linea($s, $notasCrm[$s['radicado']] ?? []);
        $resp = $asigCrm[$s['radicado']] ?? ''; ?>
    <div class="sol <?= $s['sin_atender'] ? 'sol-alerta' : '' ?>">
      <div class="sol-estado">
        <span class="estado-chip estado-<?= $s['estado'] ?>"><?= ESTADOS[$s['estado']] ?></span>
        <span class="estado-desde">Responsable: <b><?= $resp === '' ? 'sin responsable' : htmlspecialchars($equipoCrm[$resp]['nombre'] ?? $resp) ?></b></span>
      </div>
      <div class="sol-cab">
        <b><?= htmlspecialchars($s['nombre'] ?? '') ?></b>
        <span><span class="sol-rad"><?= htmlspecialchars($s['radicado'] ?? '') ?></span>
          <span class="sol-fecha"> · <?= ($f = strtotime((string)($s['fecha_hora'] ?? ''))) ? date('d/m/Y H:i', $f) : '' ?></span></span>
      </div>
      <div class="sol-prod"><?= htmlspecialchars($s['tipo_seguro'] ?? '') ?></div>
      <details class="seguimiento">
        <summary>Historial · <?= count($linea) ?> registro<?= count($linea) === 1 ? '' : 's' ?></summary>
        <?php if ($linea): ?><ol class="historial">
          <?php foreach ($linea as $n): ?>
            <li><?= htmlspecialchars(date('d/m/Y H:i', strtotime((string)$n['fecha_hora']) ?: time())) ?> · <?= htmlspecialchars($n['nombre']) ?> —
              <?php if ($n['tipo'] === 'estado'): ?><b><?= htmlspecialchars(ESTADOS[$n['estado']] ?? $n['estado']) ?></b>
                <?php if ($n['motivo'] !== ''): ?> · Motivo: <?= htmlspecialchars($n['motivo']) ?><?php endif; ?>
                <?php if ((string)$n['valor'] !== ''): ?> · Valor: $<?= number_format((int)$n['valor'], 0, ',', '.') ?><?php endif; ?>
                <?= trim((string)$n['comentario']) !== '' ? ' · ' : '' ?><?php endif; ?>
              <?= nl2br(htmlspecialchars((string)$n['comentario'])) ?></li>
          <?php endforeach; ?></ol>
        <?php else: ?><p class="meta">Todavía no hay notas ni cambios.</p><?php endif; ?>
      </details>
    </div>
  <?php endforeach; endif; ?>

<?php elseif ($vista === 'solicitudes'):
      $lista = solicitudes($busca, $estadoFiltro);
      $res   = resumen_solicitudes(solicitudes());
      $quienPrevio = (string)($_SESSION['quien'] ?? '');
      $enlace = fn(string $e) => '?ver=solicitudes&amp;estado=' . $e . ($busca !== '' ? '&amp;q=' . urlencode($busca) : ''); ?>

  <div class="cifras">
    <a class="cifra <?= $res['sin_atender'] ? 'cifra-alerta' : '' ?>" href="<?= $enlace('sin_atender') ?>">
      <b><?= $res['sin_atender'] ?></b><span>sin atender +<?= HORAS_SIN_ATENDER ?> h</span></a>
    <div class="cifra"><b><?= $res['total'] ?></b><span>en total</span></div>
    <div class="cifra"><b><?= $res['mes'] ?></b><span>este mes</span></div>
    <div class="cifra"><b><?= $res['hoy'] ?></b><span>hoy</span></div>
    <div class="cifra"><b><?= $res['pendientes'] ?></b><span>sin datos del riesgo</span></div>
  </div>

  <?php if ($res['canales']): ?>
    <p class="canales">
      <span>Por dónde llegaron:</span>
      <?php foreach ($res['canales'] as $c => $n): ?>
        <span class="canal-chip"><?= htmlspecialchars($c) ?> <b><?= $n ?></b></span>
      <?php endforeach; ?>
    </p>
  <?php endif; ?>

  <div class="filtro-estados">
    <a href="<?= $enlace('') ?>" class="<?= $estadoFiltro === '' ? 'activo' : '' ?>">Todas</a>
    <a href="<?= $enlace('sin_atender') ?>" class="<?= $estadoFiltro === 'sin_atender' ? 'activo' : '' ?>">Sin atender (<?= $res['sin_atender'] ?>)</a>
    <?php foreach (ESTADOS as $k => $v): ?>
      <a href="<?= $enlace($k) ?>" class="<?= $estadoFiltro === $k ? 'activo' : '' ?>"><?= $v ?> (<?= $res['estados'][$k] ?>)</a>
    <?php endforeach; ?>
  </div>

  <form method="get" class="barra-busca">
    <input type="hidden" name="ver" value="solicitudes">
    <input type="hidden" name="estado" value="<?= htmlspecialchars($estadoFiltro) ?>">
    <input type="text" name="q" value="<?= htmlspecialchars($busca) ?>"
           placeholder="Buscar por nombre, radicado, correo o producto…">
    <button class="btn">Buscar</button>
    <?php if ($busca !== '' || $estadoFiltro !== ''): ?><a href="?ver=solicitudes" class="btn-sec">Limpiar</a><?php endif; ?>
    <?php if ($lista): ?>
      <a href="?ver=solicitudes&amp;q=<?= urlencode($busca) ?>&amp;estado=<?= urlencode($estadoFiltro) ?>&amp;exportar=1" class="btn-sec">Descargar Excel</a>
    <?php endif; ?>
  </form>

  <form method="post" class="reporte-ahora">
    <input type="hidden" name="accion" value="reporte_ahora">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
    <span>El reporte con las pendientes y el Excel llega cada día a las <?= HORA_REPORTE ?>:00 a. m. a
      <?= htmlspecialchars(implode(' y ', destinos_reporte())) ?>.</span>
    <button class="btn-sec">Enviar reporte ahora</button>
  </form>

  <form method="post" class="reporte-ahora">
    <input type="hidden" name="accion" value="reenviar_historial">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
    <span>Reenvía el Excel con todas las solicitudes a <?= htmlspecialchars(destino_principal()) ?>, a las copias ocultas configuradas y a hectorn.personal@gmail.com.</span>
    <button class="btn-sec">Reenviar historial</button>
  </form>

  <?php $cfgCorreos = config_correos(); ?>
  <details class="correos-config">
    <summary>Correos de avisos y reporte</summary>
    <form method="post">
      <input type="hidden" name="accion" value="guardar_correos">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
      <label>Destino principal de cada solicitud
        <input type="email" name="principal" required value="<?= htmlspecialchars($cfgCorreos['principal']) ?>"></label>
      <label>Copias ocultas de cada solicitud (una por línea)
        <textarea name="copias" rows="3"><?= htmlspecialchars(implode("\n", $cfgCorreos['copias'])) ?></textarea></label>
      <label>Reporte diario de las <?= HORA_REPORTE ?>:00 a. m. (una por línea)
        <textarea name="reporte" rows="3"><?= htmlspecialchars(implode("\n", $cfgCorreos['reporte'])) ?></textarea></label>
      <small>Cada copia recibe su propio correo y no ve las demás. Máximo 10 por lista.</small>
      <button class="btn">Guardar correos</button>
    </form>
  </details>

  <?php if (!$lista): ?>
    <div class="vacio">
      <?= ($busca !== '' || $estadoFiltro !== '') ? 'No hay solicitudes que coincidan con ese filtro.'
                        : 'Todavía no hay solicitudes. Aparecerán aquí en cuanto alguien use el formulario del sitio.' ?>
    </div>
  <?php else: foreach ($lista as $s):
        $f = strtotime((string)($s['fecha_hora'] ?? '')); ?>
    <div class="sol <?= $s['sin_atender'] ? 'sol-alerta' : '' ?>" id="s-<?= htmlspecialchars($s['radicado'] ?? '') ?>">
      <div class="sol-estado">
        <span class="estado-chip estado-<?= $s['estado'] ?>"><?= ESTADOS[$s['estado']] ?></span>
        <?php if ($s['sin_atender']): ?>
          <strong class="sin-atender">Sin atender · llegó <?= hace($s['horas_espera']) ?></strong>
        <?php elseif ($s['estado'] !== 'nueva'): ?>
          <span class="estado-desde">por <?= htmlspecialchars($s['estado_quien']) ?> ·
            <?= date('d/m/Y H:i', strtotime($s['estado_fecha']) ?: time()) ?></span>
        <?php else: ?>
          <span class="estado-desde">llegó <?= hace($s['horas_espera']) ?></span>
        <?php endif; ?>
      </div>
      <div class="sol-cab">
        <b><?= htmlspecialchars($s['nombre'] ?? '') ?></b>
        <span>
          <span class="sol-rad"><?= htmlspecialchars($s['radicado'] ?? '') ?></span>
          <span class="sol-fecha"> · <?= $f ? date('d/m/Y H:i', $f) : '' ?></span>
        </span>
      </div>
      <div class="sol-prod"><?= htmlspecialchars($s['tipo_seguro'] ?? '') ?></div>
      <span class="canal-chip"><?= htmlspecialchars($s['canal'] ?? '') ?></span>
      <?php if (empty($s['detalle'])): ?>
        <span class="paso-chip pendiente" title="La persona envió sus datos de contacto pero no completó el segundo paso">Datos del riesgo pendientes</span>
      <?php else: ?>
        <span class="paso-chip completo">Datos del riesgo completos</span>
      <?php endif; ?>
      <?php $pr = $s['procedencia'] ?? []; if (($pr['campana'] ?? '') !== '' || ($pr['pagina_llegada'] ?? '') !== ''): ?>
        <div class="sol-origen">
          <?php if (($pr['campana'] ?? '') !== ''): ?>Campaña: <?= htmlspecialchars($pr['campana']) ?> · <?php endif; ?>
          Llegó por <?= htmlspecialchars($pr['pagina_llegada'] ?? '') ?>
        </div>
      <?php endif; ?>
      <div class="sol-datos">
        <div><span>Teléfono:</span>
          <a href="https://wa.me/57<?= preg_replace('/\D/','',(string)($s['telefono'] ?? '')) ?>"
             target="_blank" rel="noopener"><?= htmlspecialchars($s['telefono'] ?? '') ?></a></div>
        <div><span>Correo:</span>
          <a href="mailto:<?= htmlspecialchars($s['email'] ?? '') ?>"><?= htmlspecialchars($s['email'] ?? '') ?></a></div>
      </div>
      <?php if ($s['original']): ?>
        <div class="sol-origen">Datos corregidos por Operaciones. El cliente escribió:
          <?php foreach ($s['original'] as $k => $v): ?><b><?= CAMPOS_CORREGIBLES[$k] ?>:</b> <?= htmlspecialchars($v) ?> &nbsp;<?php endforeach; ?></div>
      <?php endif; ?>
      <?php if (trim((string)($s['mensaje'] ?? '')) !== ''): ?>
        <div class="sol-msg"><?= nl2br(htmlspecialchars($s['mensaje'])) ?></div>
      <?php endif; ?>
      <?php if (!empty($s['detalle'])): ?>
        <div class="sol-det">
          <h4>Datos del riesgo</h4>
          <div class="sol-datos">
            <?php foreach ($s['detalle'] as $k => $v): ?>
              <div><span><?= htmlspecialchars(ucfirst(str_replace('_',' ',(string)$k))) ?>:</span>
                   <?= htmlspecialchars((string)$v) ?></div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endif; ?>
      <details class="seguimiento" <?= $s['sin_atender'] ? 'open' : '' ?>>
        <summary>Seguimiento (solo lectura; se actualiza desde /comercial)<?= $s['historial'] ? ' · ' . count($s['historial']) . ' cambio' . (count($s['historial']) === 1 ? '' : 's') : '' ?></summary>
        <?php if ($s['historial']): ?>
          <ol class="historial">
            <?php foreach (array_reverse($s['historial']) as $h): ?>
              <li><b><?= ESTADOS[$h['estado']] ?></b> · <?= htmlspecialchars($h['quien']) ?> ·
                <?= date('d/m/Y H:i', strtotime($h['fecha_hora']) ?: time()) ?>
                <?php if (trim($h['nota']) !== ''): ?> — <?= htmlspecialchars($h['nota']) ?><?php endif; ?></li>
            <?php endforeach; ?>
          </ol>
        <?php endif; ?>
      </details>
      <p class="sol-aut">
        Autorización de tratamiento de datos: <strong><?= htmlspecialchars($s['autoriza'] ?? '') ?></strong>
        · versión <?= htmlspecialchars($s['version_autorizacion'] ?? '') ?>
        <?= $f ? ' · registrada el ' . date('d/m/Y \a \l\a\s H:i', $f) : '' ?>
      </p>
    </div>
  <?php endforeach; endif; ?>

  <p class="nota">
    Estos registros son la prueba de la autorización que exige la Ley 1581 de 2012.
    Se guardan fuera de la carpeta web y no se pueden editar ni borrar desde aquí.
  </p>

<?php else: ?>
  <p class="intro">
    Carga el documento en <strong>.docx</strong> y se publica como página del sitio,
    con el mismo diseño. La versión anterior se guarda por si hay que volver atrás.
  </p>

  <?php foreach (documentos_disponibles() as $clave => $doc):
        $est = estadoDocumento($doc); ?>
    <div class="tarjeta">
      <h2><?= htmlspecialchars($doc['titulo']) ?></h2>
      <p class="ayuda"><?= htmlspecialchars($doc['ayuda']) ?></p>
      <p class="estado">
        <?php if ($est['existe']): ?>
          Publicado · <code><?= htmlspecialchars($doc['archivo']) ?></code> · actualizado el <b><?= $est['fecha'] ?></b>
        <?php else: ?>
          Todavía no publicado
        <?php endif; ?>
      </p>
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="accion" value="publicar">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
        <input type="hidden" name="documento" value="<?= $clave ?>">
        <div class="fila">
          <div>
            <label>Archivo .docx</label>
            <input type="file" name="archivo" accept=".docx" required>
          </div>
          <div>
            <label>Fecha de actualización</label>
            <input type="text" name="fecha" value="<?= htmlspecialchars(strftime_es()) ?>">
          </div>
        </div>
        <button class="btn">Publicar</button>
      </form>
    </div>
  <?php endforeach; ?>

  <p class="nota">
    El panel convierte encabezados, párrafos, listas, negritas y tablas. Ignora
    los colores y tipografías de Word para que el documento herede el diseño del
    sitio. Después de publicar, conviene abrir la página y revisar que la
    estructura quedó bien.
  </p>
<?php endif; // vista ?>
<?php endif; // sesión ?>

</main>
</body>
</html>
