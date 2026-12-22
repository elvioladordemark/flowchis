<?php
/**
 * disney1.php / proxy_m3u8.php
 *
 * No usa cURL del servidor.
 * Devuelve HTML + JS que hace fetch() desde el dispositivo (WebView),
 * extrae el m3u8 con token generado para la IP del usuario y dispara:
 *   console.log('M3U8 FOUND: <url>')
 *
 * Uso:
 *   disney1.php?stream=disney1
 *   disney1.php   (deriva stream del nombre del archivo)
 */

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');

// 1) Determinar stream
$stream = isset($_GET['stream']) && trim($_GET['stream']) !== ''
    ? trim($_GET['stream'])
    : null;

if ($stream === null) {
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '', '.php');
    $excluir = ['index', 'proxy_m3u8', 'm3u8_webview', 'extractor', 'extract'];
    if ($script !== '' && !in_array(strtolower($script), $excluir)) {
        $stream = $script; // disney1.php -> disney1
    } else {
        $stream = 'disney1';
    }
}

$stream = preg_replace('/[^A-Za-z0-9_\-]/', '', $stream);
if ($stream === '') $stream = 'disney1';

$streamJson = json_encode($stream, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Extractor - <?php echo htmlspecialchars($stream); ?></title>
</head>
<body style="margin:0;background:#000;color:#eee;font-family:monospace;padding:10px">
<div id="status">Iniciando extracción con IP del dispositivo...</div>
<pre id="log" style="white-space:pre-wrap;word-break:break-all;color:#8f8;font-size:12px"></pre>

<script>
(function () {
  var stream    = <?php echo $streamJson; ?>;
  var statusEl  = document.getElementById('status');
  var logEl     = document.getElementById('log');

  function show(msg, color) {
    if (statusEl) statusEl.textContent = msg;
    if (logEl) {
      logEl.textContent += msg + '\n';
      if (color) logEl.style.color = color;
    }
  }

  // Extrae la URL .m3u8 del HTML de 5.php
  function extractM3u8(html, baseUrl) {
    var patterns = [
      /"src"\s*:\s*"([^"]+?\.m3u8[^"]*)"/i,
      /"src"\s*:\s*'([^']+?\.m3u8[^']*)'/i,
      /(https?:\/\/[^\s"'<>\\]+\.m3u8[^\s"'<>\\]*)/i,
      /<(?:video|source)[^>]+src=["']([^"']+\.m3u8[^"']*)["']/i
    ];

    for (var i = 0; i < patterns.length; i++) {
      var m = html.match(patterns[i]);
      if (m) {
        var url = m[1];
        try {
          url = new URL(url, baseUrl).href;
        } catch (e) {}
        return url;
      }
    }
    return null;
  }

  function getToken(m3u8) {
    try {
      return new URL(m3u8).searchParams.get('token') || '';
    } catch (e) {
      return '';
    }
  }

  function emitM3u8(m3u8) {
    if (!m3u8) return;

    show('M3U8 ENCONTRADO: ' + m3u8, '#7CFC00');

    // Este es el log que WebViewHelper captura en onConsoleMessage()
    console.log('M3U8 FOUND: ' + m3u8);
    console.log('[M3U8_EXTRACTOR] stream=' + stream + ' token=' + getToken(m3u8));

    // Dispara una petición al m3u8 para que shouldInterceptRequest()
    // guarde los headers reales de la petición
    try {
      fetch(m3u8, {
        mode: 'no-cors',
        cache: 'no-store',
        credentials: 'omit'
      }).catch(function () {});
    } catch (e) {}

    try {
      var xhr = new XMLHttpRequest();
      xhr.open('GET', m3u8, true);
      xhr.send();
    } catch (e) {}
  }

  function fetchText(url, referer) {
    var opts = {
      method: 'GET',
      mode: 'cors',
      credentials: 'omit',
      cache: 'no-store',
      redirect: 'follow',
      headers: {
        'Accept': 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language': 'es-419,es;q=0.9,zh-CN;q=0.8,zh;q=0.7',
        'Cache-Control': 'no-cache',
        'Pragma': 'no-cache'
      }
    };

    if (referer) {
      opts.referrer = referer;
      opts.referrerPolicy = 'unsafe-url';
    }

    return fetch(url, opts).then(function (res) {
      if (!res.ok) throw new Error('HTTP ' + res.status);
      return res.text();
    });
  }

  function attempt5() {
    var target5  = 'https://tvf90.com/5.php?stream=' + encodeURIComponent(stream);
    var referer1 = 'https://tvf90.com/1.php?stream=' + encodeURIComponent(stream);

    show('Fetching con IP del dispositivo: ' + target5);

    fetchText(target5, referer1).then(function (html) {
      var m3u8 = extractM3u8(html, target5);
      if (m3u8) {
        emitM3u8(m3u8);
      } else {
        show('No se encontró m3u8 en la respuesta de 5.php', '#f66');
        console.log('[EXTRACTOR] HTML snippet:', html.substring(0, 500));

        // Fallback: intentar vía 1.php (por si 5.php requiere referer interno)
        attempt1();
      }
    }).catch(function (err) {
      show('Error fetch 5.php: ' + err.message, '#f66');
      console.error('[EXTRACTOR] fetch 5.php error:', err);

      // Fallback a 1.php
      attempt1();
    });
  }

  function attempt1() {
    var target1 = 'https://tvf90.com/1.php?stream=' + encodeURIComponent(stream);

    show('Fallback fetch 1.php: ' + target1);

    fetchText(target1, target1).then(function (html) {
      // 1.php no trae el m3u8 directo, pero puede traer el src del iframe
      var m3u8 = extractM3u8(html, target1);
      if (m3u8) {
        emitM3u8(m3u8);
        return;
      }

      // Buscar src del iframe hacia 5.php
      var mIframe = html.match(/src=["']([^"']*5\.php[^"']*)["']/i);
      if (mIframe) {
        var nextUrl;
        try {
          nextUrl = new URL(mIframe[1], target1).href;
        } catch (e) {
          nextUrl = target1;
        }
        show('Reintentando con src del iframe: ' + nextUrl);

        fetchText(nextUrl, target1).then(function (html2) {
          var m3u8b = extractM3u8(html2, nextUrl);
          if (m3u8b) {
            emitM3u8(m3u8b);
          } else {
            show('No se encontró m3u8 tampoco desde el iframe.', '#f66');
          }
        }).catch(function (err2) {
          show('Error fetch iframe: ' + err2.message, '#f66');
        });
      } else {
        show('No se encontró m3u8 ni iframe en 1.php', '#f66');
      }
    }).catch(function (err) {
      show('Error fetch 1.php: ' + err.message, '#f66');
      console.error('[EXTRACTOR] fetch 1.php error:', err);
    });
  }

  attempt5();
})();
</script>
</body>
</html>
