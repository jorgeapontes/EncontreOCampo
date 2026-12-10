<?php
// src/functions/csrf_functions.php
// Proteção contra requisições forjadas (CSRF) para o site todo, sem mexer em cada
// formulário:
//   - um token por sessão ($_SESSION['csrf_token'], o mesmo do login, do chat e dos
//     alertas). Por ser um só para a sessão inteira, não importa a página nem o tipo
//     de usuário (comprador, vendedor, transportador, admin) que envia;
//   - nas páginas HTML, todo <form method="post"> recebe o campo oculto csrf_token, e
//     um script no começo do <head> faz o fetch() e o XMLHttpRequest para o próprio
//     site mandarem o cabeçalho X-CSRF-Token;
//   - todo POST (e PUT/PATCH/DELETE) sem o token certo é recusado antes de a página
//     rodar: formulário volta para a página anterior com um aviso; chamada AJAX recebe
//     403 em JSON. Cada recusa vai para o log de erros (aba Erros do master);
//   - ações feitas por link (GET) que mudam dados chamam csrfExigirNoLink() e os links
//     levam ?csrf=... (csrfParametro()).
// Ligado por csrfIniciar(), chamado logo depois do session_start() (pelo
// verificarSessaoEncerrada do conexao.php).

// Chamados por outros servidores ou por sendBeacon (que não manda cabeçalho)
const CSRF_ISENTOS = ['vendedor/webhook_stripe.php', 'registrar_erro_js.php'];
const CSRF_MENSAGEM = 'Sua sessão foi atualizada. Recarregue a página e tente de novo.';

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** "csrf=..." para acrescentar a links de ação. */
function csrfParametro(): string
{
    return 'csrf=' . urlencode(csrfToken());
}

function csrfValido(?string $enviado): bool
{
    return is_string($enviado) && $enviado !== '' && !empty($_SESSION['csrf_token'])
        && hash_equals((string) $_SESSION['csrf_token'], $enviado);
}

/** A requisição espera JSON (fetch/AJAX) em vez de uma página? */
function csrfPedidoAjax(): bool
{
    return stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false
        || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false
        || !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
        || !empty($_SERVER['HTTP_X_CSRF_TOKEN'])
        || (($_SERVER['HTTP_SEC_FETCH_MODE'] ?? 'navigate') !== 'navigate');
}

/** Recusa a requisição: aviso + volta para a página anterior, ou 403 em JSON. */
function csrfRecusar(string $motivo): void
{
    // Endereço e usuário o monitor_erros.php já acrescenta na linha de baixo
    error_log('CSRF recusado (' . $motivo . ') · veio de: '
        . mb_substr(strtok((string) ($_SERVER['HTTP_REFERER'] ?? 'nenhuma'), '?'), 0, 200));
    if (csrfPedidoAjax()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        // As várias chaves cobrem os formatos de resposta já usados pelo JS do site
        echo json_encode(['success' => false, 'erro' => CSRF_MENSAGEM, 'error' => CSRF_MENSAGEM, 'message' => CSRF_MENSAGEM]);
        exit;
    }
    // Volta para a página de onde veio (só do próprio site); sem isso, a própria URL por GET.
    // O aviso vai como ?erro= (as páginas já mostram esse parâmetro); a ponte do
    // flash_functions.php tira ele da URL e o guarda na sessão.
    $voltar = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $aqui = strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?');
    if ($voltar === '' || parse_url($voltar, PHP_URL_HOST) !== parse_url('//' . $host, PHP_URL_HOST)) {
        $voltar = $aqui;
    }
    // Link de ação (GET) recusado não pode voltar para ele mesmo: seria recusado de
    // novo, em laço. Vai para o início.
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET'
        && rtrim((string) parse_url($voltar, PHP_URL_PATH), '/') === rtrim($aqui, '/')) {
        $voltar = '/';
    }
    $voltar = preg_replace('/([?&])(erro|sucesso|msg|mensagem|error|success)=[^&#]*&?/', '$1', $voltar);
    $voltar = rtrim($voltar, '?&');
    $voltar .= (strpos($voltar, '?') === false ? '?' : '&') . 'erro=' . rawurlencode(CSRF_MENSAGEM);
    header('Location: ' . $voltar, true, 303);
    exit;
}

/** Para ações por link (GET) que mudam dados: exige ?csrf= válido. */
function csrfExigirNoLink(): void
{
    if (!csrfValido($_GET['csrf'] ?? null)) {
        csrfRecusar('link sem token');
    }
}

/** Tamanho em bytes de um valor do php.ini como "8M". */
function csrfBytesIni(string $valor): int
{
    $valor = trim($valor);
    $numero = (int) $valor;
    switch (strtolower(substr($valor, -1))) {
        case 'g': return $numero * 1073741824;
        case 'm': return $numero * 1048576;
        case 'k': return $numero * 1024;
    }
    return $numero;
}

function csrfIniciar(): void
{
    if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_ACTIVE || defined('CSRF_ATIVO')) {
        return;
    }
    define('CSRF_ATIVO', true);
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    foreach (CSRF_ISENTOS as $isento) {
        if (substr($script, -strlen('/' . $isento)) === '/' . $isento) {
            return;
        }
    }

    // ----- Verificação de quem altera dados -----
    $metodo = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($metodo, ['GET', 'HEAD', 'OPTIONS'], true)) {
        $limite = csrfBytesIni((string) ini_get('post_max_size'));
        $excedeu = $limite > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $limite;
        // Envio maior que o limite do servidor chega vazio (sem token e sem dados):
        // deixa a página tratar ("arquivo grande demais"), nada é gravado sem dados.
        if (!$excedeu) {
            $enviado = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
            if (!csrfValido(is_string($enviado) ? $enviado : null)) {
                csrfRecusar(empty($_SESSION['csrf_token']) ? 'sessão sem token' : 'token ausente ou diferente');
            }
        }
    }

    // ----- Páginas HTML: token nos formulários e no fetch/XHR -----
    csrfToken();
    ob_start('csrfInjetarNaPagina'); // buffer da página inteira: um <form> nunca fica partido
}

function csrfInjetarNaPagina(string $html): string
{
    foreach (headers_list() as $cabecalho) {
        if (stripos($cabecalho, 'content-type:') === 0 && stripos($cabecalho, 'text/html') === false) {
            return $html; // JSON, imagem, PDF...
        }
    }
    if ($html === '' || stripos($html, '<html') === false || empty($_SESSION['csrf_token'])) {
        return $html;
    }
    $token = htmlspecialchars((string) $_SESSION['csrf_token'], ENT_QUOTES);
    $campo = '<input type="hidden" name="csrf_token" value="' . $token . '">';

    // Formulários POST: campo oculto logo depois da tag <form ...>
    $html = preg_replace_callback('/<form\b[^>]*>/i', function ($m) use ($campo) {
        return preg_match('/\bmethod\s*=\s*["\']?post\b/i', $m[0]) ? $m[0] . $campo : $m[0];
    }, $html);

    // fetch() e XMLHttpRequest para o próprio site levam o cabeçalho X-CSRF-Token
    $script = '<meta name="csrf-token" content="' . $token . '"><script>(function(){var t=' . json_encode((string) $_SESSION['csrf_token']) . ';'
        . 'function mesmo(u){try{return new URL(u,location.href).origin===location.origin}catch(e){return false}}'
        . 'function altera(m){m=(m||"GET").toUpperCase();return m!=="GET"&&m!=="HEAD"&&m!=="OPTIONS"}'
        . 'if(window.fetch){var f=window.fetch;window.fetch=function(e,o){try{var u=typeof e==="string"?e:(e&&e.url)||String(e),'
        . 'm=(o&&o.method)||(e&&e.method);if(mesmo(u)&&altera(m)){o=Object.assign({},o||{});var h=new Headers((o&&o.headers)||(e&&e.headers)||{});'
        . 'if(!h.has("X-CSRF-Token"))h.set("X-CSRF-Token",t);o.headers=h}}catch(x){}return f.call(this,e,o)}}'
        . 'var a=XMLHttpRequest.prototype.open,s=XMLHttpRequest.prototype.send,r=XMLHttpRequest.prototype.setRequestHeader;'
        . 'XMLHttpRequest.prototype.open=function(m,u){this._eocM=m;this._eocU=u;this._eocH=false;return a.apply(this,arguments)};'
        . 'XMLHttpRequest.prototype.setRequestHeader=function(n){if(String(n).toLowerCase()==="x-csrf-token")this._eocH=true;return r.apply(this,arguments)};'
        . 'XMLHttpRequest.prototype.send=function(){try{if(!this._eocH&&altera(this._eocM)&&mesmo(this._eocU))r.call(this,"X-CSRF-Token",t)}catch(x){}return s.apply(this,arguments)};'
        . '})();</script>';
    $html = preg_replace('/<head\b[^>]*>/i', '$0' . $script, $html, 1, $trocas);
    return $html;
}
