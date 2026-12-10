<?php
// src/functions/pwa_functions.php
// App instalável (PWA): em toda página HTML, coloca antes do </head> o manifest
// (manifest.webmanifest), a cor do tema, o ícone para iPhone e o registro do
// service worker (sw.js, que só mostra uma página "sem internet"). Assim o celular
// oferece "Instalar app" / "Adicionar à tela inicial".
// Incluído pelo privado.php; mesmo esquema de buffer do monitor_erros.php.

if (defined('PWA_ATIVO') || PHP_SAPI === 'cli'
    || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
    || strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html') === false) {
    return;
}
define('PWA_ATIVO', true);

// Endereço do site (raiz em produção, subpasta no XAMPP)
$pwaRelativo = str_replace('\\', '/', substr(realpath($_SERVER['SCRIPT_FILENAME'] ?? '') ?: '', strlen(realpath(dirname(__DIR__, 2)))));
$pwaScript = $_SERVER['SCRIPT_NAME'] ?? '';
$pwaBase = rtrim(($pwaRelativo !== '' && substr($pwaScript, -strlen($pwaRelativo)) === $pwaRelativo) ? substr($pwaScript, 0, -strlen($pwaRelativo)) : '', '/');
$pwaBaseHtml = htmlspecialchars($pwaBase, ENT_QUOTES);

$GLOBALS['PWA_TAGS'] = '<link rel="manifest" href="' . $pwaBaseHtml . '/manifest.webmanifest">'
    . '<meta name="theme-color" content="#2e7d32">'
    . '<link rel="apple-touch-icon" href="' . $pwaBaseHtml . '/img/icone-192.png">'
    . '<script>if("serviceWorker" in navigator){addEventListener("load",function(){navigator.serviceWorker.register('
    . json_encode($pwaBase . '/sw.js') . ',{scope:' . json_encode($pwaBase . '/') . '}).catch(function(){})})}</script>';
$GLOBALS['PWA_INJETADO'] = false;
unset($pwaRelativo, $pwaScript, $pwaBase, $pwaBaseHtml);

ob_start(function ($pedaco) {
    if ($GLOBALS['PWA_INJETADO']) {
        return $pedaco;
    }
    foreach (headers_list() as $cabecalho) {
        if (stripos($cabecalho, 'content-type:') === 0 && stripos($cabecalho, 'text/html') === false) {
            $GLOBALS['PWA_INJETADO'] = true; // JSON, imagem, PDF...
            return $pedaco;
        }
    }
    $pos = stripos($pedaco, '</head>');
    if ($pos === false) {
        return $pedaco;
    }
    $GLOBALS['PWA_INJETADO'] = true;
    if (stripos(substr($pedaco, 0, $pos), 'rel="manifest"') !== false) {
        return $pedaco; // a página já declarou o próprio manifest
    }
    return substr_replace($pedaco, $GLOBALS['PWA_TAGS'], $pos, 0);
}, 8192);
