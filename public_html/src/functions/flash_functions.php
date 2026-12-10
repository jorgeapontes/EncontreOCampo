<?php
// src/functions/flash_functions.php
// Mensagens de "uma vez só" (flash): a página que processa um formulário guarda a
// mensagem na sessão e redireciona; a próxima página mostra e apaga. Assim o aviso
// não fica na URL (?erro=...), não reaparece ao recarregar e não pode ser forjado
// por um link. Carregado pelo privado.php, vale para o site todo.
//
//   flash('sucesso', 'Alerta criado!');   header('Location: anuncios'); exit;
//   ...
//   echo flashMostrar();                   (onde a mensagem deve aparecer)

/** Guarda uma mensagem para a próxima página. $tipo: sucesso, erro, aviso ou info. */
function flash(string $tipo, string $texto): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $_SESSION['flash'][] = [in_array($tipo, ['sucesso', 'erro', 'aviso', 'info'], true) ? $tipo : 'info', $texto];
}

/** Mensagens pendentes (e as apaga da sessão). @return array<int, array{0:string, 1:string}> */
function flashPegar(): array
{
    $mensagens = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($mensagens) ? $mensagens : [];
}

/** HTML das mensagens pendentes, com estilo próprio (funciona em qualquer página). */
function flashMostrar(): string
{
    $mensagens = flashPegar();
    // Mensagens que vieram de um redirecionamento com ?erro=/?sucesso= (ex.: recusa do
    // CSRF). Só chegam aqui as que a ponte abaixo devolveu da sessão: as escritas
    // direto na URL ela já tirou de $_GET.
    foreach (['erro' => 'erro', 'error' => 'erro', 'sucesso' => 'sucesso', 'success' => 'sucesso', 'msg' => 'info', 'mensagem' => 'info'] as $parametro => $tipo) {
        if (isset($_GET[$parametro]) && is_string($_GET[$parametro]) && $_GET[$parametro] !== '') {
            $mensagens[] = [$tipo, $_GET[$parametro]];
        }
    }
    if (!$mensagens) {
        return '';
    }
    $icones = ['sucesso' => 'fa-check-circle', 'erro' => 'fa-exclamation-circle', 'aviso' => 'fa-exclamation-triangle', 'info' => 'fa-info-circle'];
    $html = '<style>.flash-msg{display:flex;gap:10px;align-items:flex-start;margin:12px auto;max-width:1200px;padding:12px 16px;border-radius:8px;font-size:.95rem;line-height:1.4}'
          . '.flash-msg button{margin-left:auto;background:none;border:0;font-size:1.2rem;line-height:1;cursor:pointer;color:inherit;opacity:.6}'
          . '.flash-sucesso{background:#e8f5e9;color:#1b5e20;border:1px solid #a5d6a7}.flash-erro{background:#fdecea;color:#8a1c14;border:1px solid #f5b5ae}'
          . '.flash-aviso{background:#fff8e1;color:#7a5b00;border:1px solid #ffe082}.flash-info{background:#e8f1fb;color:#0d3c73;border:1px solid #b3d1f2}</style>';
    foreach ($mensagens as [$tipo, $texto]) {
        $html .= '<div class="flash-msg flash-' . htmlspecialchars($tipo) . '" role="' . ($tipo === 'erro' ? 'alert' : 'status') . '">'
               . '<i class="fas ' . $icones[$tipo] . '" aria-hidden="true"></i><span>' . htmlspecialchars($texto) . '</span>'
               . '<button type="button" aria-label="Fechar aviso" onclick="this.parentNode.remove()">&times;</button></div>';
    }
    return $html;
}

// ---------------------------------------------------------------------------
// Ponte para os redirecionamentos antigos com a mensagem na URL
// ---------------------------------------------------------------------------
// Muitas páginas ainda fazem header("Location: perfil?erro=Texto") e a página de
// destino lê $_GET['erro']. Sem mexer em cada uma:
//   - na saída, o "?erro=Texto" vai para a sessão e o navegador recebe só "perfil";
//   - na chegada (próximo GET dessa página), o texto volta para $_GET['erro'];
//   - erro/sucesso/msg que cheguem escritos na URL (link forjado, favorito antigo)
//     são ignorados: ninguém consegue pôr um texto na página mandando um link.
// Ligado por flashUrlIniciar(), chamado logo depois do session_start() (pelo
// verificarSessaoEncerrada do conexao.php). Sem sessão ativa, nada muda.

const FLASH_PARAMETROS_URL = ['erro', 'sucesso', 'msg', 'mensagem', 'error', 'success'];
const FLASH_URL_VALIDADE = 300; // segundos para a mensagem ser buscada

/** Nome da página de um caminho: "/src/vendedor/perfil.php" -> "perfil" */
function flashPaginaDoCaminho(string $caminho): string
{
    $nome = basename(rtrim($caminho, '/'));
    $nome = preg_replace('/\.php$/i', '', $nome);
    return $nome === '' || $nome === 'src' || $nome === 'public_html' ? 'index' : $nome;
}

function flashUrlIniciar(): void
{
    if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_ACTIVE || defined('FLASH_URL_ATIVO')) {
        return;
    }
    define('FLASH_URL_ATIVO', true);

    // ----- Chegada -----
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        foreach (FLASH_PARAMETROS_URL as $parametro) {
            unset($_GET[$parametro], $_REQUEST[$parametro]);
        }
        // Só navegação de página (polling e AJAX não consomem a mensagem)
        if (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html') !== false && !empty($_SESSION['flash_url'])) {
            $pagina = flashPaginaDoCaminho($_SERVER['SCRIPT_NAME'] ?? '');
            foreach ($_SESSION['flash_url'] as $i => $pendente) {
                if (($pendente['quando'] ?? 0) < time() - FLASH_URL_VALIDADE) {
                    unset($_SESSION['flash_url'][$i]);
                } elseif (($pendente['pagina'] ?? '') === $pagina) {
                    foreach ((array) $pendente['parametros'] as $chave => $valor) {
                        $_GET[$chave] = $valor;
                        $_REQUEST[$chave] = $valor;
                    }
                    unset($_SESSION['flash_url'][$i]);
                    break;
                }
            }
            if (empty($_SESSION['flash_url'])) {
                unset($_SESSION['flash_url']);
            }
        }
    }

    // ----- Saída: tira a mensagem do Location antes de os cabeçalhos saírem -----
    // Função de encerramento (roda depois do exit, com a sessão ainda aberta e,
    // num redirecionamento, antes de os cabeçalhos irem para o navegador).
    register_shutdown_function(function () {
        if (headers_sent() || session_status() !== PHP_SESSION_ACTIVE) {
            return; // tarde demais ou sem sessão: a URL fica como está
        }
        foreach (headers_list() as $cabecalho) {
            if (stripos($cabecalho, 'location:') !== 0) {
                continue;
            }
            $destino = trim(substr($cabecalho, 9));
            $partes = parse_url($destino);
            if ($partes === false || empty($partes['query'])) {
                return;
            }
            parse_str($partes['query'], $consulta);
            $mensagem = array_intersect_key($consulta, array_flip(FLASH_PARAMETROS_URL));
            if (!$mensagem) {
                return;
            }
            $resto = http_build_query(array_diff_key($consulta, $mensagem));
            $novo = (isset($partes['scheme']) ? $partes['scheme'] . '://' : '') . ($partes['host'] ?? '')
                  . (isset($partes['port']) ? ':' . $partes['port'] : '') . ($partes['path'] ?? '')
                  . ($resto !== '' ? '?' . $resto : '') . (isset($partes['fragment']) ? '#' . $partes['fragment'] : '');
            if ($novo === '') {
                $novo = '?'; // "?erro=x" sozinho: a mesma página, sem parâmetros
            }
            $_SESSION['flash_url'][] = ['pagina' => flashPaginaDoCaminho($partes['path'] ?? ($_SERVER['SCRIPT_NAME'] ?? '')),
                                        'parametros' => $mensagem, 'quando' => time()];
            $_SESSION['flash_url'] = array_slice($_SESSION['flash_url'], -10);
            header('Location: ' . $novo, true);
            return;
        }
    });
}
