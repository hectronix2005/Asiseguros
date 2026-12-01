<?php
/**
 * Defensas del formulario público: origen de la petición (CSRF), límite de
 * envíos, validación de campos, captcha y firma del paso 2.
 *
 * Las páginas del sitio son HTML estático, sin sesión de PHP: contra CSRF se
 * comprueban las cabeceras Origin, Sec-Fetch-Site y Referer, que pone el
 * navegador y una página ajena no puede falsificar.
 */

declare(strict_types=1);

const SITIOS_PROPIOS = ['www.asiseguros.com', 'asiseguros.com'];

// Texto de cada autorización, tal como lo muestra su página, y de dónde salen
// los productos que admite. El que se guarda como prueba y se envía en el acuse
// es este, nunca el que mande el navegador. Si cambia el texto de una página,
// hay que cambiarlo aquí y subir la versión.
const AUTORIZACIONES = [
    '2026-08-19' => [
        'pagina' => 'cotizar.html',
        'texto'  => 'Autorizo a AsiSeguros el tratamiento de mis datos personales para ser contactado con fines de cotización y asesoría en seguros, conforme a la Ley 1581 de 2012 y a la Política de Tratamiento de Datos.',
    ],
    '2026-11-30-asistencias' => [
        'pagina' => 'asistencias/index.html',
        'texto'  => 'Autorizo a AsiSeguros el tratamiento de mis datos personales para ser contactado con información sobre planes de asistencia, conforme a la Ley 1581 de 2012 y a la Política de Tratamiento de Datos.',
    ],
];

/** Solo pruebas en el propio equipo: la conexión y el sitio pedido son locales. */
function es_local(): bool
{
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        && preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', (string)($_SERVER['HTTP_HOST'] ?? '')) === 1;
}

function sitio_propio(string $url): bool
{
    $p = parse_url($url);
    if (!is_array($p)) return false;
    $esquema = $p['scheme'] ?? '';
    $host    = strtolower($p['host'] ?? '');
    if (es_local() && in_array($host, ['localhost', '127.0.0.1'], true)) return true;
    return $esquema === 'https' && in_array($host, SITIOS_PROPIOS, true);
}

/** La petición la inició una página de este sitio. */
function origen_permitido(): bool
{
    if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') return false;
    $origen = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origen !== '') return sitio_propio($origen);
    return sitio_propio((string)($_SERVER['HTTP_REFERER'] ?? ''));
}

/**
 * IP de la conexión. El visitante llega directo al servidor, así que cabeceras
 * como X-Forwarded-For las escribe quien envía y no sirven para limitar.
 */
function ip_cliente(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

/** En IPv6 una sola conexión dispone de un bloque /64 entero: se cuenta junto. */
function clave_ip(string $ip): string
{
    $bin = @inet_pton($ip);
    return ($bin !== false && strlen($bin) === 16) ? bin2hex(substr($bin, 0, 8)) : $ip;
}

/**
 * Anota un uso de $clave y dice si cabe dentro del máximo por ventana. La
 * lectura y la escritura van bajo el mismo bloqueo, para que varios envíos
 * simultáneos no se cuelen. Si no se puede contar, no se permite.
 */
function dentro_del_limite(string $clave, int $max, int $ventana = 3600): bool
{
    $fh = @fopen(DIR_DATOS . '/.tasa-' . hash('sha256', $clave) . '.txt', 'c+');
    if ($fh === false || !flock($fh, LOCK_EX)) {
        error_log('AsiSeguros: no se pudo llevar el límite de envíos.');
        if ($fh !== false) fclose($fh);
        return false;
    }
    $ahora  = time();
    $marcas = array_map('intval', explode("\n", (string)stream_get_contents($fh)));
    $marcas = array_values(array_filter($marcas, fn($t) => $t > $ahora - $ventana));
    $cabe   = count($marcas) < $max;
    if ($cabe) {
        $marcas[] = $ahora;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, implode("\n", $marcas));
        fflush($fh);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $cabe;
}

/**
 * Texto de un campo. Devuelve null si no es un valor de texto (una lista, un
 * objeto) o no es UTF-8 válido. Sin caracteres de control ni marcas invisibles;
 * los saltos de línea solo se conservan donde tienen sentido. La barra invertida
 * se cambia por «/»: en los CSV de registro puede descuadrar las columnas.
 */
function texto_limpio(mixed $v, bool $multilinea = false): ?string
{
    if ($v === null) return '';
    if (!is_string($v) && !is_int($v)) return null;
    $v = (string)$v;
    if (!mb_check_encoding($v, 'UTF-8')) return null;
    $v = str_replace(["\r", '\\'], ['', '/'], $v);
    $v = (string)preg_replace(
        ['/[\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '/\p{Zs}/u'],
        ['', ' '], $v);
    $patron = $multilinea ? '/[^\P{Cc}\n\t]/u' : '/\p{Cc}+/u';
    return trim((string)preg_replace($patron, $multilinea ? '' : ' ', $v));
}

/**
 * Nombre de persona, empresa o copropiedad («Edificio Torre # 5»). Se acepta con
 * amplitud para no perder clientes; el acuse omite el saludo con nombre si este
 * parece una dirección web.
 */
function nombre_valido(string $n): bool
{
    return preg_match('/^[\p{L}\p{M}\p{N}\p{Pd} .,\'’"“”&()+\/#°º]{2,200}$/u', $n) === 1
        && preg_match('/\p{L}{2}/u', $n) === 1;
}

/** Admite uno o dos números, con indicativo, paréntesis o guiones. */
function telefono_valido(string $t): bool
{
    if (preg_match('/^[0-9+ ().\/\p{Pd}]{7,40}$/u', $t) !== 1) return false;
    $digitos = strlen((string)preg_replace('/\D/', '', $t));
    return $digitos >= 7 && $digitos <= 30;
}

function correo_valido(string $c): bool
{
    return strlen($c) <= 160 && filter_var($c, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Productos que ofrece el formulario de una página, leídos de la propia página
 * publicada para que nunca se desfasen del catálogo.
 */
function productos_de_pagina(string $pagina): array
{
    $html = (string)@file_get_contents(dirname(__DIR__) . '/' . $pagina);
    if (!preg_match('/<select[^>]*\bname="tipo_seguro".*?<\/select>/s', $html, $sel)) return [];
    preg_match_all('/<option value="([^"]+)"/', $sel[0], $m);
    return array_map(fn($v) => html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $m[1]);
}

/** Si la lista no se pudiera leer, se exige al menos que parezca un producto. */
function producto_valido(string $tipo, string $pagina): bool
{
    $lista = productos_de_pagina($pagina);
    if ($lista) return in_array($tipo, $lista, true);
    error_log('AsiSeguros: no se pudo leer la lista de productos de ' . $pagina);
    return preg_match('/^[\p{L}\p{M}\p{N}\p{Pd} :.,()+&\/]{3,120}$/u', $tipo) === 1;
}

function mismo_texto(string $a, string $b): bool
{
    $n = fn($t) => trim((string)preg_replace(['/[\s\x{00A0}]+/u', '/\s*\*\s*$/u'], [' ', ''], $t));
    return $n($a) === $n($b);
}

/* ---------- Firma del paso 2 ---------- */

/** Clave propia del servidor; se crea sola y nunca entra en el repositorio. */
function clave_formulario(): string
{
    $ruta = DIR_DATOS . '/.secreto-formulario.php';
    if (!is_file($ruta)) {
        $fh = @fopen($ruta, 'x');   // 'x': si dos peticiones coinciden, gana una
        if ($fh !== false) {
            fwrite($fh, "<?php return '" . bin2hex(random_bytes(32)) . "';\n");
            fclose($fh);
            @chmod($ruta, 0600);
        }
    }
    $clave = is_file($ruta) ? include $ruta : '';
    if (is_string($clave) && strlen($clave) === 64) return $clave;
    error_log('AsiSeguros: clave del formulario ilegible; el paso 2 no funcionará.');
    return '';
}

/** Permiso para completar el paso 2 de un radicado, válido un día. */
function firmar_radicado(string $radicado, ?int $momento = null): string
{
    $clave = clave_formulario();
    if ($clave === '') return '';
    $momento ??= time();
    return $momento . '.' . hash_hmac('sha256', $radicado . '|' . $momento, $clave);
}

function firma_valida(string $radicado, string $firma): bool
{
    if (preg_match('/^(\d{10})\.[0-9a-f]{64}$/', $firma, $m) !== 1) return false;
    $momento = (int)$m[1];
    if ($momento < time() - 86400 || $momento > time() + 60) return false;
    $esperada = firmar_radicado($radicado, $momento);
    return $esperada !== '' && hash_equals($esperada, $firma);
}

/* ---------- Captcha (Cloudflare Turnstile) ---------- */

/**
 * Se activa dejando turnstile.json, con "sitekey" y "secreto", en la carpeta de
 * datos que está fuera de public_html. Sin ese archivo no se pide captcha. Solo
 * se lee de fuera de la web, para que el secreto nunca quede a la vista.
 */
function config_captcha(): ?array
{
    $ruta = dirname(__DIR__, 2) . '/asiseguros-datos/turnstile.json';
    if (!is_file($ruta)) return null;
    $c = json_decode((string)file_get_contents($ruta), true);
    if (!is_array($c) || !is_string($c['sitekey'] ?? null) || !is_string($c['secreto'] ?? null)
        || $c['sitekey'] === '' || $c['secreto'] === '') {
        error_log('AsiSeguros: turnstile.json está mal formado; el captcha queda apagado.');
        return null;
    }
    return $c;
}

function captcha_valido(string $respuesta, string $secreto, string $ip): bool
{
    if ($respuesta === '' || strlen($respuesta) > 2048) return false;
    $opciones = stream_context_create(['http' => [
        'method'  => 'POST',
        'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => http_build_query(['secret' => $secreto, 'response' => $respuesta, 'remoteip' => $ip]),
        'timeout' => 8,
    ]]);
    $url = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['secret' => $secreto, 'response' => $respuesta, 'remoteip' => $ip]),
        ]);
        $crudo = curl_exec($ch);
    } else {
        $crudo = @file_get_contents($url, false, $opciones);
    }
    $r = is_string($crudo) ? json_decode($crudo, true) : null;
    if (!is_array($r)) {
        error_log('AsiSeguros: no se pudo verificar el captcha con Cloudflare.');
        return false;
    }
    if (($r['success'] ?? false) !== true) return false;
    return es_local() || in_array($r['hostname'] ?? '', SITIOS_PROPIOS, true);
}
