<?php
declare(strict_types=1);

const JSON_URL   = 'https://puntoplaytv.one/puntoplaytv/superadmin/paneltv/tv3.json';
const AES_KEY    = 'e72of82ke0gu2o2k';
const NPOINT_URL = 'https://api.npoint.io/e3487c9f19048fbf0b5c';
const MAX_TOKENS = 30;   // ⬅️ antes 100

set_time_limit(180);

/* ===================== LOGGING CRUDO ===================== */
$GLOBALS['RAW_LOGS'] = [];

function addRawLog(string $level, string $message, $extra = null): void
{
    $entry = [
        'time'    => date('Y-m-d H:i:s'),
        'level'   => $level,
        'message' => $message,
        'extra'   => $extra,
    ];
    $GLOBALS['RAW_LOGS'][] = $entry;

    $line = '[' . $entry['time'] . '] [' . $level . '] ' . $message;
    if ($extra !== null) {
        $extraStr = is_string($extra) ? $extra : json_encode($extra, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $line .= ' | EXTRA: ' . substr((string)$extraStr, 0, 2000);
    }

    if (PHP_SAPI === 'cli') {
        echo $line . PHP_EOL;
        flush();
    } else {
        error_log($line);
    }
}

function logInfo(string $m, $e = null): void  { addRawLog('INFO', $m, $e); }
function logWarn(string $m, $e = null): void  { addRawLog('WARN', $m, $e); }
function logError(string $m, $e = null): void { addRawLog('ERROR', $m, $e); }

/* ===================== OBTENER JSON ORIGEN ===================== */
function getJson(string $url): array
{
    logInfo("Descargando JSON origen", ['url' => $url]);

    $verboseStream   = fopen('php://temp', 'w+');
    $responseHeaders = [];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0',
        CURLOPT_ENCODING       => '',
        CURLOPT_VERBOSE        => true,
        CURLOPT_STDERR         => $verboseStream,
        CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use (&$responseHeaders) {
            $responseHeaders[] = rtrim($headerLine, "\r\n");
            return strlen($headerLine);
        },
    ]);

    $response = curl_exec($ch);
    $errno    = curl_errno($ch);
    $error    = curl_error($ch);
    $info     = curl_getinfo($ch);
    curl_close($ch);

    rewind($verboseStream);
    $verboseLog = stream_get_contents($verboseStream);
    fclose($verboseStream);

    logInfo("Respuesta de descarga JSON origen", [
        'curl_errno'       => $errno,
        'curl_error'       => $error,
        'http_code'        => $info['http_code'] ?? null,
        'primary_ip'       => $info['primary_ip'] ?? null,
        'connect_time'     => $info['connect_time'] ?? null,
        'total_time'       => $info['total_time'] ?? null,
        'size_download'    => $info['size_download'] ?? null,
        'effective_url'    => $info['effective_url'] ?? null,
        'response_headers' => $responseHeaders,
        'verbose_curl_log' => $verboseLog,
        'raw_body'         => is_string($response) ? substr($response, 0, 4000) : null,
    ]);

    if ($response === false || $errno !== 0) {
        throw new RuntimeException("Error cURL al obtener JSON (#{$errno}): {$error}");
    }

    $status = (int)($info['http_code'] ?? 0);
    if ($status !== 200) {
        throw new RuntimeException("HTTP {$status} al obtener JSON. Body: " . substr((string)$response, 0, 500));
    }

    $data = json_decode((string)$response, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException('Error JSON: ' . json_last_error_msg());
    }

    logInfo("JSON origen decodificado OK", [
        'bytes'          => strlen((string)$response),
        'top_level_keys' => is_array($data) ? array_keys($data) : null,
    ]);

    return $data;
}

/* ===================== DESENCRIPTAR ===================== */
function decryptAesEcb(string $encrypted, string $key): ?string
{
    $binary = base64_decode($encrypted, true);
    if ($binary === false) {
        logError("Base64 inválido", ['preview' => substr($encrypted, 0, 120)]);
        return null;
    }
    $decrypted = openssl_decrypt($binary, 'AES-128-ECB', $key, OPENSSL_RAW_DATA);
    if ($decrypted === false) {
        logError("Fallo AES-128-ECB", [
            'preview'     => substr($encrypted, 0, 120),
            'openssl_err' => openssl_error_string(),
        ]);
        return null;
    }
    return $decrypted;
}

function decryptAllUrls(array &$data, string $key): void
{
    foreach ($data as $field => &$value) {
        if ($field === 'url' && is_string($value)) {
            $plain = decryptAesEcb($value, $key);
            if ($plain !== null) {
                $value = $plain;
            }
        } elseif (is_array($value)) {
            decryptAllUrls($value, $key);
        }
    }
    unset($value);
}

/* ===================== NORMALIZAR TOKEN ===================== */
function normalizeFlowTokenUrl(string $candidate): ?string
{
    $candidate = trim($candidate, " \t\n\r\0\x0B\"'<>");

    $posTok = strpos($candidate, 'tok_ey');
    if ($posTok === false) {
        return null;
    }

    $start = strrpos(substr($candidate, 0, $posTok), 'https://');
    if ($start === false) {
        return null;
    }

    $url = substr($candidate, $start);

    if (strpos($url, '.cvattv.com.ar/') === false) {
        return null;
    }

    $tokPosInUrl = strpos($url, 'tok_ey');
    $slashPos    = strpos($url, '/', $tokPosInUrl);
    if ($slashPos !== false) {
        $url = substr($url, 0, $slashPos);
    }

    $url = preg_replace('~[\s"\'<>?,;\\\\].*$~', '', $url);

    return ($url !== '' && $url !== false) ? $url : null;
}

/* ===================== EXTRAER TOKENS ===================== */
function findAllFlowTokens(array $data): array
{
    $tokens = [];

    $regex = '~https://edge-[^/\s]+?\.cvattv\.com\.ar/tok_ey[^/\s"\'<>]+~';

    $walk = function ($node) use (&$walk, &$tokens, $regex) {
        if (is_array($node)) {
            foreach ($node as $v) {
                $walk($v);
            }
        } elseif (is_string($node)) {
            if (preg_match_all($regex, $node, $matches)) {
                foreach ($matches[0] as $raw) {
                    $norm = normalizeFlowTokenUrl($raw);
                    if ($norm !== null) {
                        $tokens[] = $norm;
                    }
                }
            }

            $offset = 0;
            while (($pos = strpos($node, 'tok_ey', $offset)) !== false) {
                $start = strrpos(substr($node, 0, $pos), 'https://');
                if ($start !== false) {
                    $chunk = substr($node, $start, 2000);
                    $norm  = normalizeFlowTokenUrl($chunk);
                    if ($norm !== null) {
                        $tokens[] = $norm;
                    }
                }
                $offset = $pos + 6;
            }
        }
    };

    $walk($data);

    return array_values(array_unique($tokens));
}

/* ===================== CARGAR LISTA ACTUAL DESDE NPOINT ===================== */
function loadTokensFromNpoint(string $url): array
{
    logInfo("Leyendo lista actual desde npoint", ['url' => $url]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
        CURLOPT_ENCODING       => '',
    ]);

    $response = curl_exec($ch);
    if ($response === false) {
        $err = curl_error($ch);
        curl_close($ch);
        logWarn("No se pudo leer npoint; se usará lista vacía", ['err' => $err]);
        return [];
    }
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($status !== 200) {
        logWarn("npoint respondió HTTP {$status} al leer; se usará lista vacía");
        return [];
    }

    if (trim((string)$response) === '') {
        logInfo("npoint devolvió vacío; se usará lista vacía");
        return [];
    }

    $data = json_decode((string)$response, true);
    if (!is_array($data)) {
        logWarn("npoint no devolvió un array; se usará lista vacía", ['raw' => substr((string)$response, 0, 300)]);
        return [];
    }

    $clean = [];
    foreach ($data as $t) {
        if (is_string($t) && trim($t) !== '') {
            $norm = normalizeFlowTokenUrl($t);
            $clean[] = $norm !== null ? $norm : trim($t);
        }
    }
    $clean = array_values(array_unique($clean));
    logInfo("Lista actual desde npoint cargada", ['count' => count($clean)]);
    return $clean;
}

/* ===================== ACTUALIZAR NPOINT.IO (ARRAY DE TOKENS) ===================== */
function updateNpointBin(string $url, string $json): string
{
    logInfo("Actualizando bin en npoint", [
        'url'      => $url,
        'bytes'    => strlen($json),
        'preview'  => substr($json, 0, 500),
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => $json,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
    ]);

    $response = curl_exec($ch);
    if ($response === false) {
        $err = curl_error($ch);
        curl_close($ch);
        logError("Error cURL al actualizar npoint", ['err' => $err]);
        throw new RuntimeException('Error cURL al actualizar npoint: ' . $err);
    }

    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    logInfo("npoint respondió", [
        'http_code' => $status,
        'body'      => substr((string)$response, 0, 500),
    ]);

    if ($status === 404) {
        throw new RuntimeException('No existe ningún bin con ese token/link.');
    }
    if ($status === 401 || $status === 402) {
        throw new RuntimeException('El bin pertenece a una cuenta con login y no se puede editar.');
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException("npoint.io respondió con código {$status}: " . substr((string)$response, 0, 300));
    }

    logInfo("Bin actualizado correctamente");
    return (string)$response;
}

function mergeTokensAtTop(array $existing, array $extracted, int $max = 30): array   // ⬅️ antes 100
{
    $uniqueExtracted = [];
    $seen = [];
    foreach ($extracted as $t) {
        if (!isset($seen[$t])) {
            $seen[$t] = true;
            $uniqueExtracted[] = $t;
        }
    }

    $extractedSet = array_flip($uniqueExtracted);
    $filteredExisting = [];
    foreach ($existing as $t) {
        if (!isset($extractedSet[$t])) {
            $filteredExisting[] = $t;
        }
    }

    $merged = array_merge($uniqueExtracted, $filteredExisting);

    $removed = [];
    if (count($merged) > $max) {
        $removed = array_slice($merged, $max);
        $merged = array_slice($merged, 0, $max);
    }

    return [$merged, $removed];
}

/* ===================== EJECUCIÓN ===================== */
$isJsonOutput  = isset($_GET['json']) && $_GET['json'] === '1';
$success       = false;
$errorMsg      = '';
$extractedList = [];
$selectedToken = null;
$totalTokens   = 0;
$removedList   = [];
$beforeCount   = 0;
$afterTokens   = [];
$npointPayload = null;
$npointResponse = null;

$debugInfo = [
    'php_version'  => PHP_VERSION,
    'curl_version' => function_exists('curl_version') ? curl_version()['version'] ?? null : null,
    'npoint_url'   => NPOINT_URL,
];

try {
    logInfo("=== INICIO EJECUCIÓN ===", $debugInfo);

    $data = getJson(JSON_URL);

    logInfo("Aplicando desencriptado AES-128-ECB a campos 'url'...");
    decryptAllUrls($data, AES_KEY);

    $extractedList = findAllFlowTokens($data);

    logInfo("Tokens únicos extraídos del JSON origen", [
        'cantidad' => count($extractedList),
        'tokens'   => $extractedList,
    ]);

    if (empty($extractedList)) {
        throw new RuntimeException('No se encontró ningún token Flow en el JSON origen.');
    }

    $selectedToken = $extractedList[0];

    $existing    = loadTokensFromNpoint(NPOINT_URL);
    $beforeCount = count($existing);

    [$afterTokens, $removedList] = mergeTokensAtTop($existing, $extractedList, MAX_TOKENS);

    // Convertir array de tokens al JSON que espera el bin (array plano, igual que tokens.json)
    $npointPayload = json_encode(
        array_values($afterTokens),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
    );
    if ($npointPayload === false) {
        throw new RuntimeException('Error codificando tokens JSON: ' . json_last_error_msg());
    }

    $npointResponse = updateNpointBin(NPOINT_URL, $npointPayload);

    $totalTokens = count($afterTokens);

    logInfo("Lista actualizada en npoint", [
        'antes'         => $beforeCount,
        'despues'       => $totalTokens,
        'tokens_nuevos' => $extractedList,
        'eliminados'    => $removedList,
    ]);

    $success = true;

} catch (Throwable $e) {
    logError("EXCEPCIÓN: " . $e->getMessage(), [
        'file'  => $e->getFile(),
        'line'  => $e->getLine(),
        'trace' => $e->getTraceAsString(),
    ]);
    $errorMsg = $e->getMessage();
}

if ($isJsonOutput) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok'              => $success,
        'extracted'       => $extractedList,
        'primary_token'   => $selectedToken,
        'before_count'    => $beforeCount,
        'total_tokens'    => $totalTokens,
        'removed'         => $removedList,
        'current_list'    => $afterTokens,
        'npoint_url'      => NPOINT_URL,
        'npoint_response' => $npointResponse,
        'error'           => $errorMsg ?: null,
        'debug'           => $debugInfo,
        'raw_logs'        => $GLOBALS['RAW_LOGS'],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Extracción y Guardado de Tokens Flow en npoint.io</title>
<style>
    * { box-sizing: border-box; }
    body { font-family: system-ui, -apple-system, sans-serif; max-width: 1100px;
           margin: 25px auto; padding: 20px; background: #0f172a; color: #e2e8f0; }
    h1 { color: #38bdf8; margin-bottom: 10px; }
    h3 { margin-top: 0; color: #94a3b8; }
    .card { background: #1e293b; border-radius: 12px; padding: 20px;
            margin: 16px 0; border: 1px solid #334155; }
    .token { font-family: ui-monospace, monospace; font-size: 12px; word-break: break-all;
             background: #0f172a; padding: 12px; border-radius: 8px;
             border: 1px solid #334155; color: #38bdf8; line-height: 1.5; }
    .token a { color: #38bdf8; text-decoration: underline; }
    .result { margin-top: 12px; padding: 14px; border-radius: 8px;
              font-family: ui-monospace, monospace; font-size: 12.5px;
              white-space: pre-wrap; word-break: break-word; line-height: 1.5; }
    .result.ok   { background: rgba(34,197,94,0.12);  border: 1px solid #22c55e; color: #86efac; }
    .result.err  { background: rgba(239,68,68,0.12);  border: 1px solid #ef4444; color: #fca5a5; }
    .muted { color: #94a3b8; font-size: 13px; }
    pre { background: #020617; color: #cbd5e1; padding: 12px; border-radius: 6px; overflow-x: auto;
          font-size: 11.5px; line-height: 1.45; border: 1px solid #1e293b; white-space: pre-wrap; word-break: break-word; }
    ol { margin: 8px 0 0; padding-left: 20px; font-family: ui-monospace, monospace; font-size: 12px; }
    ol li { padding: 4px 0; word-break: break-all; border-bottom: 1px solid #1e293b; }
</style>
</head>
<body>

<h1>⚡ Extracción Automática de Tokens Flow → npoint.io</h1>
<p class="muted">Destino: <code><?= htmlspecialchars(NPOINT_URL, ENT_QUOTES, 'UTF-8') ?></code> · Máx: <?= MAX_TOKENS ?> tokens · Formato del bin: array JSON de tokens (igual que <code>tokens.json</code>)</p>

<?php if ($success): ?>
    <div class="card">
        <h3>✅ Lista actualizada correctamente en npoint.io</h3>
        <p class="muted">Token actual extraído (posición #1 arriba del todo):</p>
        <div class="token">
            <a href="<?= htmlspecialchars((string)$selectedToken, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer">
                <?= htmlspecialchars((string)$selectedToken, ENT_QUOTES, 'UTF-8') ?>
            </a>
        </div>

        <div class="result ok">
            📦 Tokens antes: <?= (int)$beforeCount ?>

            📦 Tokens ahora: <?= (int)$totalTokens ?> / <?= MAX_TOKENS ?>

            🆕 Tokens únicos extraídos en esta ejecución (<?= count($extractedList) ?>):
<?= htmlspecialchars(implode("\n", $extractedList), ENT_QUOTES, 'UTF-8') ?>

            <?php if (!empty($removedList)): ?>
🗑️ Eliminados por límite de <?= MAX_TOKENS ?> (los de más abajo):
<?= htmlspecialchars(implode("\n", $removedList), ENT_QUOTES, 'UTF-8') ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <h3>📋 Lista actual en npoint.io (orden actual)</h3>
        <ol>
            <?php foreach ($afterTokens as $t): ?>
                <li><?= htmlspecialchars($t, ENT_QUOTES, 'UTF-8') ?></li>
            <?php endforeach; ?>
        </ol>
    </div>
<?php else: ?>
    <div class="card">
        <h3>❌ Error durante la extracción</h3>
        <div class="result err"><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></div>
    </div>
<?php endif; ?>

<div class="card">
    <h3>📜 Logs crudos completos</h3>
    <pre><?php
        foreach ($GLOBALS['RAW_LOGS'] as $log) {
            $line = '[' . $log['time'] . '] [' . $log['level'] . '] ' . $log['message'];
            echo htmlspecialchars($line, ENT_QUOTES, 'UTF-8') . "\n";
            if ($log['extra'] !== null) {
                $extraStr = is_string($log['extra'])
                    ? $log['extra']
                    : json_encode($log['extra'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
                echo htmlspecialchars((string)$extraStr, ENT_QUOTES, 'UTF-8') . "\n";
            }
            echo "------------------------------------------------------------------------\n";
        }
    ?></pre>
</div>

</body>
</html>
