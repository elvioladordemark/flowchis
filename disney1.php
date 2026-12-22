<?php
/**
 * m3u8_webview.php
 *
 * SIN referer ni headers falsos de iframe:
 *   1) GET https://tvf90.com/1.php?stream=X  (solo User-Agent)
 *   2) Extrae <iframe id="player-frame" src="..."> -> 5.php
 *   3) GET 5.php directo (mismas cookies, sin referer)
 *   4) Busca m3u8 (normalizando \/ , unicode, base64/atob)
 *   5) Si no está en 5.php, busca endpoint tipo "channel" y lo consulta
 *      también directo (sin referer) para sacar el m3u8/token
 *
 * Uso:
 *   proxy_m3u8.php?stream=disney1          -> HTML con hook
 *   disney1.php                            -> deriva stream
 *   proxy_m3u8.php?stream=disney1&debug=1  -> JSON
 */

// ============================================================
// 1) Stream
// ============================================================
$stream = isset($_GET['stream']) && trim($_GET['stream']) !== ''
    ? trim($_GET['stream'])
    : null;

if ($stream === null) {
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '', '.php');
    $excluir = ['index', 'proxy_m3u8', 'm3u8_webview', 'extractor', 'extract'];
    if ($script !== '' && !in_array(strtolower($script), $excluir)) {
        $stream = $script;
    } else {
        $stream = 'disney1';
    }
}

$stream = preg_replace('/[^A-Za-z0-9_\-]/', '', $stream);
if ($stream === '') $stream = 'disney1';

$debug = isset($_GET['debug']) && $_GET['debug'] === '1';

// ============================================================
// 2) Helpers
// ============================================================

/**
 * GET directo: SOLO User-Agent. Sin referer, sin sec-fetch-*,
 * sin sec-ch-ua, sin accept-language raro.
 */
function fetch_direct(string $url, string $cookieFile): array
{
    $headers = [
        'user-agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36',
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_ENCODING       => '',
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_COOKIEJAR      => $cookieFile,
        CURLOPT_COOKIEFILE     => $cookieFile,
    ]);

    $body     = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $finalUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $err      = curl_error($ch);
    curl_close($ch);

    return [$body, $httpCode, $finalUrl, $err];
}

/**
 * Normaliza el HTML/JS para encontrar URLs aunque vengan escapadas:
 *  - https:\/\/...  -> https://...
 *  - \u002F         -> /
 *  - atob('...')    -> base64 decodificado
 */
function normalize_body(string $body): string
{
    $body = str_replace('\\/', '/', $body);
    $body = preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', function ($m) {
        return mb_convert_encoding(pack('H*', $m[1]), 'UTF-8', 'UCS-2BE');
    }, $body);

    // Decodificar atob('...')
    if (preg_match_all('/atob\s*\(\s*[\'"]([A-Za-z0-9+\/=]+)[\'"]\s*\)/i', $body, $ms)) {
        foreach ($ms[1] as $b64) {
            $dec = base64_decode($b64, true);
            if ($dec !== false && $dec !== '') {
                $body .= "\n" . $dec;
            }
        }
    }

    return $body;
}

/**
 * Busca cualquier .m3u8 en un texto ya normalizado.
 */
function extract_m3u8(string $body): ?string
{
    // 1) JSON src
    if (preg_match('/"src"\s*:\s*"([^"]+?\.m3u8[^"]*)"/i', $body, $m)) return $m[1];
    if (preg_match('/"src"\s*:\s*\'([^\']+?\.m3u8[^\']*)\'/i', $body, $m)) return $m[1];

    // 2) JSON genérico url/file/source/hls/playlist
    if (preg_match('/"(?:url|file|source|hls|playlist|link)"\s*:\s*"([^"]+?\.m3u8[^"]*)"/i', $body, $m)) return $m[1];

    // 3) URL absoluta .m3u8
    if (preg_match('/https?:\/\/[^\s"\'<>]+?\.m3u8(?:\?[^\s"\'<>]*)?/i', $body, $m)) return $m[0];

    // 4) <video>/<source>
    if (preg_match('/<(?:video|source)[^>]+src=["\']([^"\']+\.m3u8[^"\']*)["\']/i', $body, $m)) return $m[1];

    return null;
}

function absolutize(string $maybeRel, string $baseUrl): string
{
    if (stripos($maybeRel, 'http') === 0) return $maybeRel;

    $p      = parse_url($baseUrl) ?: [];
    $scheme = $p['scheme'] ?? 'https';
    $host   = $p['host']   ?? '';
    $port   = isset($p['port']) ? ':' . $p['port'] : '';
    $base   = $scheme . '://' . $host . $port;

    if (strpos($maybeRel, '//') === 0) return $scheme . ':' . $maybeRel;
    if (strpos($maybeRel, '/')  === 0) return $base . $maybeRel;

    $dir = rtrim(dirname($p['path'] ?? '/'), '/');
    return $base . $dir . '/' . $maybeRel;
}

// ============================================================
// 3) GET 1.php directo (SIN referer)
// ============================================================
$entryUrl   = 'https://tvf90.com/1.php?stream=' . urlencode($stream);
$cookieFile = sys_get_temp_dir() . '/tvf90_cookie_' . md5($stream) . '.txt';

[$entryBody, $entryHttpCode, $entryFinalUrl, $entryErr] = fetch_direct($entryUrl, $cookieFile);

$m3u8       = null;
$extractErr = null;
$iframeUrl  = null;
$source     = null; // "1.php" | "iframe" | "channel"

$httpCode   = $entryHttpCode;
$finalUrl   = $entryFinalUrl;
$body       = $entryBody;

if ($entryBody === false) {
    $extractErr = 'cURL error (1.php): ' . $entryErr;
} else {
    $norm1 = normalize_body((string)$entryBody);
    $m3u8  = extract_m3u8($norm1);
    if ($m3u8) {
        $source = '1.php';
    } else {
        // Sacar iframe player-frame
        if (preg_match('/<iframe[^>]+id=["\']player-frame["\'][^>]*src=["\']([^"\']+)["\']/i', $entryBody, $m)) {
            $iframeUrl = $m[1];
        } elseif (preg_match('/<iframe[^>]+src=["\']([^"\']+)["\'][^>]*id=["\']player-frame["\']/i', $entryBody, $m)) {
            $iframeUrl = $m[1];
        } elseif (preg_match('/<iframe[^>]+src=["\']([^"\']*5\.php[^"\']*)["\']/i', $entryBody, $m)) {
            $iframeUrl = $m[1];
        } elseif (preg_match('/<iframe[^>]+src=["\']([^"\']+)["\']/i', $entryBody, $m)) {
            $iframeUrl = $m[1];
        }

        if (!$iframeUrl) {
            $extractErr = 'No se encontró m3u8 en 1.php ni el iframe player-frame.';
        } else {
            $iframeUrl = absolutize($iframeUrl, $entryFinalUrl);
        }
    }
}

// ============================================================
// 4) GET 5.php (iframe) directo, SIN referer
// ============================================================
if (!$m3u8 && $iframeUrl) {
    [$body2, $httpCode2, $finalUrl2, $err2] = fetch_direct($iframeUrl, $cookieFile);

    $body     = $body2;
    $httpCode = $httpCode2;
    $finalUrl = $finalUrl2;

    if ($body2 === false) {
        $extractErr = 'cURL error (iframe): ' . $err2;
    } else {
        $norm2 = normalize_body((string)$body2);
        $m3u8  = extract_m3u8($norm2);
        if ($m3u8) {
            $source = 'iframe';
        }
    }
}

// ============================================================
// 5) Si 5.php no trae .m3u8 literal -> buscar endpoint "channel"
//    (o similar) y pedirlo directo SIN referer
// ============================================================
$channelCandidates = [];
$channelRaw        = null;

if (!$m3u8 && $body) {
    $normBody = normalize_body((string)$body);

    // Buscar URLs/endpoints con "channel" en fetch/XHR/strings
    if (preg_match_all('/["\']([^"\']*channel[^"\']*)["\']/i', $normBody, $ms)) {
        foreach ($ms[1] as $cand) {
            $cand = trim($cand);
            if ($cand === '' || strpos($cand, ' ') !== false) continue;
            $abs = absolutize($cand, $finalUrl ?: $iframeUrl);
            $channelCandidates[$abs] = true;
        }
    }

    // Fallbacks típicos: /channel relativo a tvf90.com
    $channelCandidates['https://tvf90.com/channel'] = true;

    foreach (array_keys($channelCandidates) as $chUrl) {
        [$chBody, $chCode, $chFinal, $chErr] = fetch_direct($chUrl, $cookieFile);
        if ($chBody === false || $chCode >= 400) continue;

        $channelRaw = $chBody;
        $normCh     = normalize_body((string)$chBody);

        // 1) Si channel devuelve directamente un m3u8
        $m3u8 = extract_m3u8($normCh);
        if ($m3u8) {
            $source  = 'channel';
            $finalUrl = $chFinal;
            $httpCode = $chCode;
            break;
        }

        // 2) Si channel devuelve JSON con token/url/etc.
        $json = json_decode($chBody, true);
        if (is_array($json)) {
            $flat = json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $m3u8 = extract_m3u8($flat);
            if ($m3u8) {
                $source   = 'channel-json';
                $finalUrl = $chFinal;
                $httpCode = $chCode;
                break;
            }
            // Si devuelve "token" y en 5.php hay base "momo.m3u8"
            if (!empty($json['token']) && preg_match('/momo\.m3u8/i', (string)$body)) {
                // Intentar construir con el origen de tvf90.com o CDN detectado
                $token = $json['token'];
                $m3u8  = 'https://tvf90.com/momo.m3u8?token=' . urlencode($token);
                $source   = 'channel-token';
                $finalUrl = $chFinal;
                $httpCode = $chCode;
                break;
            }
        }
    }

    if (!$m3u8 && !$extractErr) {
        $extractErr = 'No se encontró .m3u8 en 5.php ni en channel.';
    }
}

// Absolutizar m3u8
if ($m3u8) {
    $m3u8 = absolutize($m3u8, $finalUrl ?: $entryFinalUrl);
}

$token = null;
if ($m3u8 && preg_match('/[?&]token=([^&]+)/i', $m3u8, $tm)) {
    $token = urldecode($tm[1]);
}

// ============================================================
// 6) Responder
// ============================================================

if ($debug) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    http_response_code($m3u8 ? 200 : 404);
    echo json_encode([
        'ok'               => (bool)$m3u8,
        'stream'           => $stream,
        'source'           => $source,
        'entry_url'        => $entryUrl,
        'entry_http'       => $entryHttpCode,
        'iframe_url'       => $iframeUrl,
        'channel_candidates'=> array_keys($channelCandidates),
        'channel_snippet'  => $channelRaw ? substr((string)$channelRaw, 0, 400) : null,
        'm3u8'             => $m3u8,
        'token'            => $token,
        'http_code'        => $httpCode,
        'final_url'        => $finalUrl,
        'error'            => $extractErr,
        'raw_snippet'      => !$m3u8 ? substr(strip_tags((string)($body ?: $entryBody)), 0, 400) : null,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');

if (!$m3u8) {
    http_response_code(404);
    ?>
    <!DOCTYPE html>
    <html lang="es">
    <head><meta charset="utf-8"><title>error</title></head>
    <body style="margin:0;background:#000;color:#f66;font-family:monospace;padding:20px">
      <h3>No se pudo obtener el m3u8</h3>
      <p><strong>Stream:</strong> <?php echo htmlspecialchars($stream); ?></p>
      <p><strong>Entry URL:</strong> <?php echo htmlspecialchars($entryUrl); ?></p>
      <p><strong>Iframe URL:</strong> <?php echo htmlspecialchars($iframeUrl ?: '(no encontrado)'); ?></p>
      <p><strong>Error:</strong> <?php echo htmlspecialchars($extractErr ?: 'desconocido'); ?></p>
      <p><strong>HTTP:</strong> <?php echo (int)$httpCode; ?></p>
      <p><strong>URL final:</strong> <?php echo htmlspecialchars($finalUrl); ?></p>
      <details>
        <summary>Respuesta (primeros 500 chars)</summary>
        <pre style="white-space:pre-wrap;word-break:break-all;color:#aaa"><?php
          echo htmlspecialchars(substr(strip_tags((string)($body ?: $entryBody)), 0, 500));
        ?></pre>
      </details>
    </body>
    </html>
    <?php
    exit;
}

$m3u8Json = json_encode($m3u8, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$streamJs = json_encode($stream, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>player - <?php echo htmlspecialchars($stream); ?></title>
</head>
<body style="margin:0;background:#000">
<script>
(function () {
  var m3u8   = <?php echo $m3u8Json; ?>;
  var stream = <?php echo $streamJs; ?>;

  try { console.log('M3U8 FOUND: ' + m3u8); } catch (e) {}

  try {
    fetch(m3u8, { mode: 'no-cors', cache: 'no-store', credentials: 'omit' })
      .catch(function () {});
  } catch (e) {}

  try {
    var xhr = new XMLHttpRequest();
    xhr.open('GET', m3u8, true);
    xhr.send();
  } catch (e) {}

  try {
    var tok = '';
    try { tok = new URL(m3u8).searchParams.get('token') || ''; } catch (e) {}
    console.log('[M3U8_EXTRACTOR] stream=' + stream + ' token=' + tok);
  } catch (e) {}
})();
</script>
</body>
</html>
