<?php
/**
 * Recepción de solicitudes de cotización y registro de la autorización de
 * tratamiento de datos personales.
 *
 * Por qué existe: la Ley 1581 de 2012 (art. 17 lit. b) y el Decreto 1377 de 2013
 * (art. 8) imponen al responsable el deber autónomo de conservar prueba de la
 * autorización. Un envío por WhatsApp no sirve: el texto es editable por el
 * usuario antes de enviarlo y, si no lo envía, no queda constancia alguna.
 *
 * Este endpoint deja la prueba del lado del servidor: fecha y hora, versión y
 * texto íntegro de la autorización mostrada, respuestas del titular y datos
 * técnicos de la conexión.
 */

declare(strict_types=1);

// Los avisos de PHP se registran pero no se imprimen: si salieran en el cuerpo
// corromperían el JSON de respuesta y el formulario mostraría un error falso.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

date_default_timezone_set('America/Bogota');

require_once __DIR__ . '/correo.php';
require_once __DIR__ . '/proteccion.php';

const LIMITE_POR_HORA    = 20;     // solicitudes por IP; el paso 2 se cuenta aparte
const ACUSES_POR_CORREO  = 3;      // acuses al día a una misma dirección
const ACUSES_POR_HORA    = 60;     // tope de acuses de todo el sitio
const TAMANO_MAXIMO      = 32768;  // bytes de una petición

/**
 * Dónde se guardan los registros.
 *
 * Primera opción: una carpeta hermana de public_html, fuera del árbol web. Así
 * el archivo con datos personales es inalcanzable por HTTP aunque el .htaccess
 * falle o el servidor cambie de configuración.
 *
 * Si el hosting lo impide (open_basedir, permisos), se usa public_html/datos,
 * que queda protegido por su propio .htaccess. Es el plan B, no el preferido.
 */
function directorioDatos(): string {
    $fuera = dirname(__DIR__, 2) . '/asiseguros-datos';
    if (is_dir($fuera) || @mkdir($fuera, 0750, true)) {
        if (is_writable($fuera)) return $fuera;
    }
    $dentro = __DIR__ . '/../datos';
    if (!is_dir($dentro)) { @mkdir($dentro, 0750, true); }
    return $dentro;
}

define('DIR_DATOS', directorioDatos());
define('ARCHIVO_REGISTRO', DIR_DATOS . '/autorizaciones.csv');

header('Content-Type: application/json; charset=utf-8');

function responder(int $codigo, array $cuerpo): void {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
}

$metodo = $_SERVER['REQUEST_METHOD'] ?? '';

// La única consulta posible: si hay que mostrar captcha, y con qué clave pública.
if ($metodo === 'GET') {
    header('Cache-Control: no-store');
    responder(200, ['ok' => true, 'captcha' => config_captcha()['sitekey'] ?? null]);
}
if ($metodo !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}
if (!origen_permitido()) {
    responder(403, ['ok' => false, 'error' => 'Envío no permitido. Usa el formulario de www.asiseguros.com.']);
}

// Acepta JSON o formulario clásico, para que funcione con y sin JavaScript.
$crudo = (string)file_get_contents('php://input', false, null, 0, TAMANO_MAXIMO + 1);
if (strlen($crudo) > TAMANO_MAXIMO || (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > TAMANO_MAXIMO) {
    responder(413, ['ok' => false, 'error' => 'El envío es demasiado grande.']);
}
if ($crudo !== '' && str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'json')) {
    $datos = json_decode($crudo, true, 8);
    if (!is_array($datos)) {
        responder(400, ['ok' => false, 'error' => 'No se pudo leer el envío.']);
    }
} else {
    $datos = $_POST;
}

// El límite va antes que todo lo demás y cuenta también los envíos rechazados.
$ip = ip_cliente();
$esDetalle = ($datos['accion'] ?? '') === 'detalle';
if (!dentro_del_limite(($esDetalle ? 'detalle|' : 'solicitud|') . clave_ip($ip), LIMITE_POR_HORA)) {
    responder(429, ['ok' => false, 'error' => 'Demasiados envíos. Intenta de nuevo más tarde.']);
}

/** Recupera del registro los datos del paso 1 para un radicado. */
function leer_solicitud(string $radicado): array {
    $ruta = DIR_DATOS . '/autorizaciones.csv';
    if (!is_file($ruta) || $radicado === '') return [];
    $fh = @fopen($ruta, 'r');
    if ($fh === false) return [];
    $cab = fgetcsv($fh, 0, ',', '"', '\\');
    if ($cab) $cab[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$cab[0]);
    $encontrado = [];
    while (($f = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
        if (($f[0] ?? '') === $radicado) {
            $encontrado = array_combine($cab, array_pad(array_slice($f, 0, count($cab)), count($cab), ''));
        }
    }
    fclose($fh);
    return $encontrado ?: [];
}

/** Dato opcional: se recorta, y lo que no sea texto se ignora. */
function campo(array $d, string $k, int $max = 300): string {
    return mb_substr(texto_limpio($d[$k] ?? '') ?? '', 0, $max);
}

/** Si el radicado ya completó el paso 2. */
function tiene_detalle($fh, string $radicado): bool {
    rewind($fh);
    while (($f = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
        if (($f[0] ?? '') === $radicado) return true;
    }
    return false;
}

/* ------------------------------------------------------------------
   Paso 2: datos técnicos del riesgo.

   Llega después de que el titular ya quedó registrado con su autorización.
   Se guarda aparte, referenciado por radicado, para no alterar la estructura
   del registro de autorizaciones, que es la prueba legal.
   ------------------------------------------------------------------ */
if ($esDetalle) {
    $radicado   = campo($datos, 'radicado', 20);
    $respuestas = $datos['respuestas'] ?? [];

    // Solo puede completar un radicado quien lo acaba de registrar.
    if (preg_match('/^[0-9A-F]{8}$/', $radicado) !== 1
        || !firma_valida($radicado, campo($datos, 'firma', 90))) {
        responder(403, ['ok' => false, 'error' => 'No se pudo validar el complemento.']);
    }
    $solicitud = leer_solicitud($radicado);
    if (!$solicitud) {
        responder(404, ['ok' => false, 'error' => 'No se encontró la solicitud.']);
    }
    if (!is_array($respuestas) || !$respuestas || count($respuestas) > 20) {
        responder(422, ['ok' => false, 'error' => 'Faltan datos del complemento.']);
    }
    $limpias = [];
    foreach ($respuestas as $k => $v) {
        $v = texto_limpio($v, true);
        if (preg_match('/^[a-z0-9_]{1,40}$/', (string)$k) !== 1 || $v === null) {
            responder(422, ['ok' => false, 'error' => 'Hay datos del complemento que no son válidos.']);
        }
        $limpias[$k] = mb_substr($v, 0, 500);
    }
    // El producto es el que quedó registrado, no el que diga este envío.
    $tipo = (string)($solicitud['tipo_seguro'] ?? '');

    $archivo = DIR_DATOS . '/detalles.csv';
    $fh = @fopen($archivo, 'a+');
    if ($fh === false || !flock($fh, LOCK_EX)) {
        responder(500, ['ok' => false, 'error' => 'No se pudo guardar el detalle.']);
    }
    if (tiene_detalle($fh, $radicado)) {
        responder(409, ['ok' => false, 'error' => 'Ya habíamos recibido esos datos.']);
    }
    if ((fstat($fh)['size'] ?? 0) === 0) {
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, ['radicado','fecha_hora','tipo_seguro','respuestas'], ',', '"', '\\');
    }
    fputcsv($fh, [$radicado, date('c'), $tipo,
                  json_encode($limpias, JSON_UNESCAPED_UNICODE)], ',', '"', '\\');
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    @chmod($archivo, 0640);

    // Se reenvía la solicitud completa, no solo el complemento: así el asesor
    // tiene en un único correo el contacto y los datos del riesgo, sin tener
    // que buscar el aviso anterior.
    $base = ['radicado' => $radicado, 'tipo_seguro' => $tipo, 'fecha_hora' => date('c')];
    foreach ($solicitud as $k => $v) {
        if (($base[$k] ?? '') === '') $base[$k] = $v;
    }
    enviar_aviso(destino_principal(), $base, $limpias);

    responder(200, ['ok' => true, 'radicado' => $radicado]);
}

// Trampa para robots: un campo oculto que una persona nunca rellena.
if (campo($datos, 'empresa_web') !== '') {
    responder(200, ['ok' => true, 'radicado' => 'n/a']);
}

$captcha = config_captcha();
if ($captcha !== null
    && !captcha_valido(campo($datos, 'cf-turnstile-response', 2049), $captcha['secreto'], $ip)) {
    responder(422, [
        'ok' => false,
        'error' => 'No pudimos comprobar que eres una persona. Recarga la página e inténtalo de nuevo.',
        'campos' => ['captcha'],
    ]);
}

$nombre      = texto_limpio($datos['nombre'] ?? '');
$telefono    = texto_limpio($datos['telefono'] ?? '');
$email       = texto_limpio($datos['email'] ?? '');
$tipoSeguro  = texto_limpio($datos['tipo_seguro'] ?? '');
$mensaje     = texto_limpio($datos['mensaje'] ?? '', true);
$autoriza    = in_array($datos['autorizacion_datos'] ?? '', ['1','on','true','si','sí'], true);
$versionAut  = campo($datos, 'autorizacion_version', 40);
$textoVisto  = campo($datos, 'autorizacion_texto', 1200);

$errores = [];
if ($nombre === null || !nombre_valido($nombre))          $errores[] = 'nombre';
if ($telefono === null || !telefono_valido($telefono))    $errores[] = 'telefono';
if ($email === null || !correo_valido($email))            $errores[] = 'email';
if ($tipoSeguro === null || $tipoSeguro === '')           $errores[] = 'tipo_seguro';
if ($mensaje === null)                                    $errores[] = 'mensaje';
if ($errores) {
    $rotulos = ['nombre' => 'nombre', 'telefono' => 'teléfono', 'email' => 'correo',
                'tipo_seguro' => 'producto', 'mensaje' => 'mensaje'];
    responder(422, [
        'ok' => false,
        'error' => 'Revisa estos datos: ' . implode(', ', array_map(fn($c) => $rotulos[$c], $errores)) . '.',
        'campos' => $errores,
    ]);
}
$mensaje = mb_substr($mensaje, 0, 2000);

// Sin autorización no se recolecta. Es el punto central de todo esto.
if (!$autoriza) {
    responder(422, [
        'ok' => false,
        'error' => 'Debes autorizar el tratamiento de tus datos personales para continuar.',
        'campos' => ['autorizacion_datos'],
    ]);
}
// La prueba es el texto del servidor, y solo vale si coincide con el que se vio.
$aut = AUTORIZACIONES[$versionAut] ?? null;
if ($aut === null || !mismo_texto($textoVisto, $aut['texto'])) {
    responder(422, ['ok' => false, 'error' => 'No pudimos confirmar la autorización. Recarga la página, desactiva el traductor del navegador si lo usas e inténtalo de nuevo.']);
}
$textoAut = $aut['texto'];
if (!producto_valido($tipoSeguro, $aut['pagina'])) {
    responder(422, ['ok' => false, 'error' => 'Elige un producto de la lista.', 'campos' => ['tipo_seguro']]);
}

// ---- Registro de la autorización -------------------------------------------
$radicado = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
$fechaISO = date('c');

$fila = [
    $radicado,
    $fechaISO,
    $nombre,
    $telefono,
    $email,
    $tipoSeguro,
    $mensaje,
    'SI',                       // autorización otorgada
    $versionAut,
    $textoAut,                  // texto íntegro que se le mostró al titular
    $ip,
    campo($_SERVER, 'HTTP_USER_AGENT', 300),
    campo($_SERVER, 'HTTP_REFERER', 300),
];

$nuevo = !is_file(ARCHIVO_REGISTRO);
$fh = @fopen(ARCHIVO_REGISTRO, 'a');
if ($fh === false) {
    error_log('AsiSeguros: no se pudo abrir ' . ARCHIVO_REGISTRO);
    responder(500, ['ok' => false, 'error' => 'No se pudo registrar la solicitud. Escríbenos por correo.']);
}
if (flock($fh, LOCK_EX)) {
    if ($nuevo) {
        fwrite($fh, "\xEF\xBB\xBF"); // BOM, para que Excel abra bien los acentos
        fputcsv($fh, ['radicado','fecha_hora','nombre','telefono','email','tipo_seguro',
                      'mensaje','autoriza','version_autorizacion','texto_autorizacion',
                      'ip','navegador','origen'], ',', '"', '\\');
    }
    fputcsv($fh, $fila, ',', '"', '\\');
    fflush($fh);
    flock($fh, LOCK_UN);
}
fclose($fh);
@chmod(ARCHIVO_REGISTRO, 0640);

// ---- Procedencia de la visita -----------------------------------------------
// Canal por el que llegó la persona (campaña, buscador, red social...). Va en
// un archivo aparte, enlazado por radicado, para no alterar la estructura del
// registro de autorizaciones. Si falla, la solicitud sigue adelante.
$proc = is_array($datos['procedencia'] ?? null) ? $datos['procedencia'] : [];
$filaProc = [
    $radicado,
    $fechaISO,
    campo($proc, 'fuente', 80),
    campo($proc, 'medio', 80),
    campo($proc, 'campana', 120),
    campo($proc, 'anuncio', 1) === '1' ? '1' : '',
    campo($proc, 'llegada', 200),
    preg_replace('/[^a-z0-9.\-]/', '', mb_strtolower(campo($proc, 'referente', 120))),
];
$archivoProc = DIR_DATOS . '/procedencia.csv';
$nuevoProc = !is_file($archivoProc);
$fp = @fopen($archivoProc, 'a');
if ($fp !== false) {
    if (flock($fp, LOCK_EX)) {
        if ($nuevoProc) {
            fwrite($fp, "\xEF\xBB\xBF");
            fputcsv($fp, ['radicado','fecha_hora','fuente','medio','campana','anuncio',
                          'pagina_llegada','sitio_referente'], ',', '"', '\\');
        }
        fputcsv($fp, $filaProc, ',', '"', '\\');
        fflush($fp);
        flock($fp, LOCK_UN);
    }
    fclose($fp);
    @chmod($archivoProc, 0640);
} else {
    error_log('AsiSeguros: no se pudo abrir ' . $archivoProc);
}

// ---- Aviso por correo -------------------------------------------------------
$datosAviso = [
    'radicado'             => $radicado,
    'fecha_hora'           => $fechaISO,
    'nombre'               => $nombre,
    'telefono'             => $telefono,
    'email'                => $email,
    'tipo_seguro'          => $tipoSeguro,
    'mensaje'              => $mensaje,
    'texto_autorizacion'   => $textoAut,
    'version_autorizacion' => $versionAut,
];
enviar_aviso(destino_principal(), $datosAviso);

// Acuse al titular. Va después del registro y del aviso interno: si fallara el
// envío, la solicitud y su autorización ya están guardadas.
// Con tope: nadie debe poder usar el formulario para llenar el buzón de otro.
if (dentro_del_limite('acuse|' . mb_strtolower($email), ACUSES_POR_CORREO, 86400)
    && dentro_del_limite('acuses', ACUSES_POR_HORA)) {
    enviar_acuse($datosAviso);
} else {
    error_log('AsiSeguros: acuse omitido por el tope de envíos, radicado ' . $radicado);
}

responder(200, [
    'ok' => true,
    'radicado' => $radicado,
    'firma' => firmar_radicado($radicado),
    'mensaje' => 'Recibimos tu solicitud. Un asesor se comunicará contigo.',
]);
