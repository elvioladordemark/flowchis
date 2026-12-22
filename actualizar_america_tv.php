<?php
/**
 * update_america_tv.php
 * ---------------------------------------------------------------
 * 1) Descarga el código fuente del player de Dailymotion
 * 2) Busca el único enlace .m3u8 entre comillas
 * 3) Descarga esa playlist maestra y elige la variante 1280x720
 * 4) Actualiza la URL del canal "AMERICA TV PY" en npoint (AES-128-ECB)
 *
 * Uso:
 *   CLI/cron:  php update_america_tv.php
 *   Web:       abrir update_america_tv.php directo en el navegador
 */

// ======================== CONFIG ========================
const PLAYER_URL      = 'https://geo.dailymotion.com/player/x1b5gc.html?video=x9lh4mu';
const CHANNEL_NAME    = 'AMERICA TV PY';
const NPOINT_JSON_URL = 'https://api.npoint.io/c0dcd8d48ecbd47a706e';

const ENCRYPTION_KEY    = 'e72of82ke0gu2o2k';
const ENCRYPTION_METHOD = 'aes-128-ecb';

// Backup local del JSON antes de escribir (poné '' para desactivar)
const BACKUP_FILE = __DIR__ . '/npoint_backup.json';

// Cookie jar para que Dailymotion nos vea como una sesión de navegador
define('COOKIE_FILE', sys_get_temp_dir() . '/dm_cookies_' . md5(__FILE__) . '.txt');
@unlink(COOKIE_FILE); // sesión limpia en cada corrida
// ========================================================

if (php_sapi_name() !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
}

function logmsg(string $m): void {
    echo '[' . date('Y-m-d H:i:s') . "] $m\n";
}

function fail(string $m): void {
    logmsg("ERROR: $m");
    exit(1);
}

/* ---------- Encriptación (igual que tu panel) ---------- */
function encrypt_data($data) {
    if ($data === '' || $data === null) return '';
    return openssl_encrypt($data, ENCRYPTION_METHOD, ENCRYPTION_KEY, 0, '');
}

function decrypt_data($data) {
    if (empty($data)) return '';
    $cur = $data;
    for ($i = 0; $i < 2; $i++) {
        $d = openssl_decrypt($cur, ENCRYPTION_METHOD, ENCRYPTION_KEY, 0, '');
        if ($d === false) return $cur;
        $cur = $d;
    }
    return $cur;
}

/* ---------- HTTP helper ---------- */
function http_request(string $url, ?string $postJson = null, array $extraHeaders = []): array {
    $ch = curl_init($url);
    $headers = array_merge([
        'Accept: */*',
        'Accept-Language: es-419,es;q=0.9,zh-CN;q=0.8,zh;q=0.7',
    ], $extraHeaders);

    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36',
        CURLOPT_ENCODING       => '',
        CURLOPT_HTTPHEADER     => $headers,
    ];
    if (preg_match('~dailymotion\.com|dmcdn\.net~i', $url)) {
        $opts[CURLOPT_COOKIEJAR]  = COOKIE_FILE;
        $opts[CURLOPT_COOKIEFILE] = COOKIE_FILE;
    }
    if ($postJson !== null) {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = $postJson;
        $opts[CURLOPT_HTTPHEADER] = array_merge($headers, ['Content-Type: application/json']);
    }
    curl_setopt_array($ch, $opts);

    $body = curl_exec($ch);
    if ($body === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return ['body' => null, 'status' => 0, 'url' => $url, 'error' => $err];
    }
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $eff    = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    return ['body' => $body, 'status' => $status, 'url' => $eff, 'error' => null];
}

/* ---------- 1) Source del player -> enlace .m3u8 ---------- */
logmsg('Descargando source del player...');
$r = http_request(PLAYER_URL, null, ['Referer: https://www.dailymotion.com/']);
if ($r['body'] === null || $r['status'] !== 200) {
    fail("No se pudo bajar el player (HTTP {$r['status']}) {$r['error']}");
}

logmsg('Player: HTTP ' . $r['status'] . ', ' . strlen($r['body']) . ' bytes, '
    . (strpos($r['body'], 'criticalMetadata') !== false ? 'trae criticalMetadata' : 'NO trae criticalMetadata'));

// Volcado para debug: abrí debug_player.html y mirá qué recibió tu server
@file_put_contents(__DIR__ . '/debug_player.html', $r['body']);

// El JSON puede traer las barras escapadas (\/ o \u002F), las normalizamos
$html = str_replace(['\/', '\u002F', '\u002f'], '/', $r['body']);

$candidates = [];
if (preg_match_all('~"(https?://[^"\s]+?\.m3u8[^"\s]*)"~i', $html, $m) && !empty($m[1])) {
    $candidates = array_values(array_unique($m[1]));
} else {
    // Plan B: endpoint de metadata de Dailymotion (mismo m3u8)
    logmsg('No hay .m3u8 en el source. Pruebo con el endpoint de metadata...');
    parse_str((string)parse_url(PLAYER_URL, PHP_URL_QUERY), $q);
    $videoId = $q['video'] ?? '';
    $meta = http_request(
        'https://www.dailymotion.com/player/metadata/video/' . rawurlencode($videoId),
        null,
        ['Referer: https://geo.dailymotion.com/', 'Origin: https://geo.dailymotion.com']
    );
    logmsg('Metadata: HTTP ' . $meta['status'] . ' ' . ($meta['error'] ?? ''));
    @file_put_contents(__DIR__ . '/debug_metadata.json', (string)$meta['body']);

    $j = json_decode((string)$meta['body'], true);
    if (is_array($j)) {
        if (!empty($j['error']['message'])) {
            logmsg('Dailymotion dice: ' . $j['error']['message']);
        }
        $u = $j['qualities']['auto'][0]['url'] ?? null;
        if ($u && stripos($u, '.m3u8') !== false) {
            $candidates = [$u];
        }
    }
}

if (empty($candidates)) {
    fail('No se encontró ningún .m3u8 ni en el source ni en metadata. Revisá debug_player.html y debug_metadata.json en la carpeta del script.');
}
$masterUrl = html_entity_decode($candidates[0], ENT_QUOTES);
if (count($candidates) > 1) {
    logmsg('Aviso: había ' . count($candidates) . ' .m3u8 distintos, uso el primero.');
}
logmsg("m3u8 encontrado: $masterUrl");

/* ---------- 2) Playlist maestra -> variante 720p ---------- */
$r = http_request($masterUrl, null, [
    'Origin: https://geo.dailymotion.com',
    'Referer: https://geo.dailymotion.com/',
    'Sec-Fetch-Dest: empty',
    'Sec-Fetch-Mode: cors',
    'Sec-Fetch-Site: same-site',
    'Sec-Ch-Ua: "Google Chrome";v="159", "Not/A)Brand";v="8", "Chromium";v="159"',
    'Sec-Ch-Ua-Mobile: ?0',
    'Sec-Ch-Ua-Platform: "Windows"',
]);
if ($r['body'] === null || $r['status'] !== 200) {
    $snippet = $r['body'] ? ' | cuerpo: ' . substr(preg_replace('/\s+/', ' ', $r['body']), 0, 200) : '';
    fail("No se pudo bajar la playlist maestra (HTTP {$r['status']}) {$r['error']}{$snippet}");
}
$master  = $r['body'];
$baseUrl = $r['url']; // URL final tras redirects, para resolver rutas relativas

// Volcado para debug
@file_put_contents(__DIR__ . '/debug_master.m3u8', $master);
logmsg('Master: ' . strlen($master) . ' bytes, primera línea: ' . substr(trim(strtok($master, "\n")), 0, 40));

$lines    = preg_split('/\r\n|\r|\n/', $master);
$variants = [];

for ($i = 0; $i < count($lines); $i++) {
    $l = trim($lines[$i]);
    if (strpos($l, '#EXT-X-STREAM-INF') !== 0) continue;

    $w = $h = 0;
    if (preg_match('/RESOLUTION=(\d+)x(\d+)/i', $l, $mm)) { $w = (int)$mm[1]; $h = (int)$mm[2]; }
    $bw   = preg_match('/(?<![A-Z-])BANDWIDTH=(\d+)/i', $l, $mb) ? (int)$mb[1] : 0;
    $name = preg_match('/NAME="([^"]*)"/i', $l, $mn) ? $mn[1] : '';

    for ($j = $i + 1; $j < count($lines); $j++) {
        $next = trim($lines[$j]);
        if ($next === '' || $next[0] === '#') continue;
        $variants[] = ['w' => $w, 'h' => $h, 'bw' => $bw, 'name' => $name, 'url' => $next];
        break;
    }
}

if (empty($variants)) {
    fail('La playlist no tiene variantes (#EXT-X-STREAM-INF). Revisá debug_master.m3u8 en la carpeta del script.');
}

foreach ($variants as $v) {
    logmsg("Variante: {$v['w']}x{$v['h']} name={$v['name']} bw={$v['bw']}");
}

// Orden de preferencia: 720 -> 480 -> 360 -> 240 (último recurso)
$qualityPriority = [720, 480, 360, 240];

$url720 = null;
foreach ($qualityPriority as $target) {
    foreach ($variants as $v) {
        // Coincide por NAME="720" o por alto de la resolución (tolerancia de 10px: 848x477 cuenta como 480)
        if ($v['name'] === (string)$target || ($v['h'] > 0 && abs($v['h'] - $target) <= 10)) {
            $url720 = $v['url'];
            if ($target === 720) {
                logmsg('Calidad elegida: 720p');
            } else {
                logmsg("AVISO: no hay 720p, uso {$target}p ({$v['w']}x{$v['h']})");
            }
            break 2;
        }
    }
}

if (!$url720) {
    fail('No hay ninguna variante de 720, 480, 360 ni 240. Revisá debug_master.m3u8.');
}

// Si viniera relativa, la resolvemos contra la URL base
if (!preg_match('~^https?://~i', $url720)) {
    $p    = parse_url($baseUrl);
    $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    if ($url720[0] === '/') {
        $url720 = $root . $url720;
    } else {
        $dir    = rtrim(dirname($p['path']), '/');
        $url720 = $root . $dir . '/' . $url720;
    }
}

// Sacamos el fragmento "#cell=..." (no sirve para nada en el request)
$url720 = preg_replace('~#.*$~', '', $url720);
logmsg("URL elegida: $url720");

/* ---------- 3) Leer npoint y ubicar el canal ---------- */
logmsg('Leyendo JSON de npoint...');
$r = http_request(NPOINT_JSON_URL);
if ($r['body'] === null || $r['status'] !== 200) {
    fail("npoint GET falló (HTTP {$r['status']}) {$r['error']}");
}
$data = json_decode($r['body'], true);
if (!is_array($data) || empty($data)) {
    fail('El JSON de npoint vino vacío o inválido. No toco nada.');
}

if (BACKUP_FILE !== '') {
    @file_put_contents(BACKUP_FILE, $r['body']);
}

$found   = false;
$changed = false;
$target  = mb_strtolower(trim(CHANNEL_NAME));

foreach ($data as &$section) {
    if (empty($section['samples']) || !is_array($section['samples'])) continue;
    foreach ($section['samples'] as &$sample) {
        if (mb_strtolower(trim($sample['name'] ?? '')) !== $target) continue;

        $found   = true;
        $current = decrypt_data($sample['url'] ?? '');
        if ($current === $url720) {
            logmsg('La URL ya es la misma, no hay nada que actualizar.');
        } else {
            $sample['url'] = encrypt_data($url720);
            $changed = true;
        }
    }
    unset($sample);
}
unset($section);

if (!$found) {
    fail('No existe ningún canal llamado "' . CHANNEL_NAME . '" en el JSON.');
}
if (!$changed) {
    exit(0);
}

/* ---------- 4) Subir a npoint ---------- */
$json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($json === false) {
    fail('Error al codificar JSON: ' . json_last_error_msg());
}

$r = http_request(NPOINT_JSON_URL, $json);
if ($r['body'] === null || $r['status'] < 200 || $r['status'] >= 300) {
    fail("npoint POST falló (HTTP {$r['status']}) {$r['error']} {$r['body']}");
}

logmsg('OK: "' . CHANNEL_NAME . '" actualizado en npoint (URL encriptada AES-128-ECB).');
