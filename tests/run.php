<?php
// tests/run.php — testes automáticos dos fluxos críticos
//
//   1. Proposta → estoque (src/chat/responder_proposta.php e salvar_assinatura.php):
//      aceite direto, aceite com assinatura das duas partes, cancelamento,
//      estoque insuficiente, CSRF, permissão.
//   2. Webhook do Stripe (src/vendedor/webhook_stripe.php): assinatura do Stripe,
//      pagamento recebido/recusado, assinatura cancelada/pausada/retomada.
//      Não fala com o Stripe de verdade: os eventos são montados aqui e assinados
//      com um segredo de teste, como o Stripe faria.
//   3. Busca de anúncios (estado, cidade, raio, preço, entrega) e alertas de busca.
//   4. App instalável: manifest e service worker nas páginas.
//   5. Mensagens de redirecionamento: ?erro= da URL passa pela sessão.
//
// Uso (na raiz do repositório, com o MySQL/MariaDB local ligado):
//   php tests/run.php
// Banco: cria e apaga o banco "eoc_testes_auto" (nunca toca em outro). Acesso pelas
// variáveis EOC_TESTE_DB_HOST (127.0.0.1), EOC_TESTE_DB_PORT (3306),
// EOC_TESTE_DB_USUARIO (root) e EOC_TESTE_DB_SENHA (vazia).
//
// Como funciona: copia o public_html para uma pasta temporária, troca lá o
// src/conexao.php pelo tests/conexao_teste.php e o .env por um de teste, instala o
// vendor com o Composer (só na primeira vez ou quando o composer.lock muda), sobe o
// servidor embutido do PHP e chama os endpoints de verdade por HTTP.
// Sai com código 1 se algum teste falhar.

declare(strict_types=1);

date_default_timezone_set('America/Sao_Paulo'); // o mesmo fuso do site (conexao.php)

const DB_NOME = 'eoc_testes_auto';
const SEGREDO_WEBHOOK = 'whsec_teste_automatico';

$raizRepo = dirname(__DIR__);
$publicHtml = $raizRepo . '/public_html';
$config = [
    'host'    => getenv('EOC_TESTE_DB_HOST') ?: '127.0.0.1',
    'porta'   => getenv('EOC_TESTE_DB_PORT') ?: '3306',
    'usuario' => getenv('EOC_TESTE_DB_USUARIO') ?: 'root',
    'senha'   => (string) (getenv('EOC_TESTE_DB_SENHA') ?: ''),
];

// ---------------------------------------------------------------------------
// Mini framework de testes
// ---------------------------------------------------------------------------
$resultados = ['ok' => 0, 'falhou' => 0, 'falhas' => []];

function teste(string $nome, callable $corpo): void
{
    global $resultados;
    try {
        $corpo();
        $resultados['ok']++;
        echo "  \u{2714} $nome\n";
    } catch (Throwable $e) {
        $resultados['falhou']++;
        $resultados['falhas'][] = "$nome: " . $e->getMessage();
        echo "  \u{2718} $nome\n      " . $e->getMessage() . "\n";
    }
}

function confere($obtido, $esperado, string $oque): void
{
    if ($obtido != $esperado) {
        throw new RuntimeException("$oque: esperado " . var_export($esperado, true) . ', veio ' . var_export($obtido, true));
    }
}

function secao(string $titulo): void
{
    echo "\n$titulo\n";
}

// ---------------------------------------------------------------------------
// Banco de testes a partir do db/schema.sql
// ---------------------------------------------------------------------------
function conectar(array $config, ?string $banco = null): PDO
{
    $dsn = "mysql:host={$config['host']};port={$config['porta']};charset=utf8mb4" . ($banco ? ";dbname=$banco" : '');
    return new PDO($dsn, $config['usuario'], $config['senha'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

function criarBanco(array $config, string $arquivoSchema): PDO
{
    $servidor = conectar($config);
    $servidor->exec('DROP DATABASE IF EXISTS `' . DB_NOME . '`');
    $servidor->exec('CREATE DATABASE `' . DB_NOME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db = conectar($config, DB_NOME);

    // Separa os comandos: ";" no fim da linha, ou o delimitador trocado por DELIMITER (gatilhos)
    $delimitador = ';';
    $comando = '';
    foreach (preg_split('/\R/', (string) file_get_contents($arquivoSchema)) as $linha) {
        if (preg_match('/^DELIMITER\s+(\S+)/i', trim($linha), $m)) {
            $delimitador = $m[1];
            continue;
        }
        if ($comando === '' && (trim($linha) === '' || strpos(ltrim($linha), '--') === 0)) {
            continue;
        }
        $comando .= $linha . "\n";
        if (substr(rtrim($linha), -strlen($delimitador)) === $delimitador) {
            $db->exec(substr(rtrim($comando), 0, -strlen($delimitador)));
            $comando = '';
        }
    }
    return $db;
}

// ---------------------------------------------------------------------------
// Cópia do site com conexão e .env de teste
// ---------------------------------------------------------------------------
function copiarPasta(string $origem, string $destino, array $ignorar): void
{
    @mkdir($destino, 0777, true);
    foreach (new DirectoryIterator($origem) as $item) {
        if ($item->isDot() || in_array($item->getFilename(), $ignorar, true)) {
            continue;
        }
        $alvo = $destino . '/' . $item->getFilename();
        $item->isDir() ? copiarPasta($item->getPathname(), $alvo, $ignorar) : copy($item->getPathname(), $alvo);
    }
}

function apagarPasta(string $pasta): void
{
    if (!is_dir($pasta)) {
        return;
    }
    $itens = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pasta, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($itens as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($pasta);
}

function montarSite(string $publicHtml, string $base): string
{
    $site = $base . '/public_html';
    // O vendor fica entre execuções (instalar leva tempo); o resto é copiado de novo
    $vendorGuardado = $base . '/vendor_guardado';
    if (is_dir("$site/vendor")) {
        apagarPasta($vendorGuardado);
        rename("$site/vendor", $vendorGuardado);
    }
    apagarPasta($site);
    apagarPasta($base . '/privado');
    copiarPasta($publicHtml, $site, ['vendor', 'uploads', 'node_modules', '.git', '.env', 'conexao.php', 'logs']);
    if (is_dir($vendorGuardado)) {
        rename($vendorGuardado, "$site/vendor");
    }
    copy(__DIR__ . '/conexao_teste.php', "$site/src/conexao.php");
    // Só na cópia: uma página que redireciona com ?erro= e outra que mostra o $_GET
    file_put_contents("$site/src/teste_redirecionar.php", "<?php require 'conexao.php'; header('Location: teste_receber.php?id=7&erro=' . urlencode('Falhou X')); exit;");
    file_put_contents("$site/src/teste_receber.php", "<?php require 'conexao.php'; header('Content-Type: application/json'); echo json_encode(\$_GET);");
    file_put_contents("$site/.env", "APP_ENV=testing\nSTRIPE_SECRET_KEY=sk_test_automatico\nSTRIPE_PUBLISHABLE_KEY=pk_test_automatico\nSTRIPE_WEBHOOK_SECRET=" . SEGREDO_WEBHOOK . "\n");
    foreach (['uploads', 'src/uploads'] as $pasta) {
        @mkdir("$site/$pasta", 0777, true);
    }
    @mkdir($base . '/privado/logs', 0777, true);
    @mkdir($base . '/sessoes', 0777, true);

    // Composer: só quando falta o vendor ou o composer.lock mudou
    $hashLock = md5_file("$site/composer.lock");
    if (!is_file("$site/vendor/autoload.php") || @file_get_contents("$site/vendor/.lock_testes") !== $hashLock) {
        echo "Instalando dependências do Composer (só na primeira vez)...\n";
        $pasta = ' --working-dir=' . escapeshellarg($site);
        exec('composer install --no-dev --no-interaction --quiet' . $pasta . ' 2>&1', $saida, $codigo);
        if ($codigo !== 0) {
            // composer.lock fora de sincronia com o composer.json, ou pacote barrado por
            // aviso de segurança (PHPMailer 6.x): só NESTA cópia, resolve de novo sem a trava.
            // Os testes não usam o PHPMailer; o composer.lock do repositório não muda.
            exec('composer config audit.block-insecure false' . $pasta . ' 2>&1');
            exec('composer update --no-dev --no-interaction --quiet' . $pasta . ' 2>&1', $saida, $codigo);
        }
        if ($codigo !== 0) {
            throw new RuntimeException("composer falhou (o Composer está instalado e há internet?):\n" . implode("\n", array_slice($saida, -10)));
        }
        file_put_contents("$site/vendor/.lock_testes", $hashLock);
    }
    return $site;
}

// ---------------------------------------------------------------------------
// Servidor embutido do PHP e requisições
// ---------------------------------------------------------------------------
function portaLivre(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $porta = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    return $porta;
}

function subirServidor(string $site, string $base, array $config, int $porta)
{
    $ambiente = array_merge(getenv(), [
        'EOC_TESTE_DB_HOST' => $config['host'], 'EOC_TESTE_DB_PORT' => $config['porta'],
        'EOC_TESTE_DB_USUARIO' => $config['usuario'], 'EOC_TESTE_DB_SENHA' => $config['senha'],
        'EOC_TESTE_DB_NOME' => DB_NOME,
    ]);
    $comando = [PHP_BINARY, '-S', "127.0.0.1:$porta", '-t', $site,
        '-d', 'session.save_path=' . $base . '/sessoes', '-d', 'display_errors=0', '-d', 'log_errors=1',
        '-d', 'error_log=' . $base . '/servidor_erros.log'];
    $processo = proc_open($comando, [0 => ['pipe', 'r'], 1 => ['file', $base . '/servidor.log', 'w'], 2 => ['file', $base . '/servidor.log', 'a']], $pipes, $site, $ambiente);
    for ($i = 0; $i < 50; $i++) {
        $conexao = @fsockopen('127.0.0.1', $porta);
        if ($conexao) {
            fclose($conexao);
            return $processo;
        }
        usleep(100000);
    }
    throw new RuntimeException('o servidor embutido do PHP não subiu (veja ' . $base . '/servidor.log)');
}

/** Cria uma sessão já logada direto no arquivo de sessão. Retorna o id. */
function criarSessao(string $base, array $dados): string
{
    $id = bin2hex(random_bytes(16));
    $conteudo = '';
    foreach ($dados as $chave => $valor) {
        $conteudo .= $chave . '|' . serialize($valor);
    }
    file_put_contents("$base/sessoes/sess_$id", $conteudo);
    return $id;
}

/** @return array{status:int, corpo:string, json:mixed} */
function requisicao(int $porta, string $metodo, string $caminho, string $corpo = '', array $cabecalhos = [], ?string $sessao = null, bool $seguir = true): array
{
    if ($sessao) {
        $cabecalhos[] = "Cookie: EOC_SESSID=$sessao";
    }
    if (!preg_grep('/^Content-Type:/i', $cabecalhos)) {
        $cabecalhos[] = 'Content-Type: application/json';
    }
    $contexto = stream_context_create(['http' => [
        'method' => $metodo, 'header' => implode("\r\n", $cabecalhos), 'content' => $corpo,
        'ignore_errors' => true, 'timeout' => 30, 'follow_location' => $seguir ? 1 : 0,
    ]]);
    $resposta = (string) @file_get_contents("http://127.0.0.1:$porta/$caminho", false, $contexto);
    $status = 0;
    $location = null;
    foreach ($http_response_header ?? [] as $linha) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $linha, $m)) {
            $status = (int) $m[1];
        } elseif (stripos($linha, 'Location:') === 0) {
            $location = trim(substr($linha, 9));
        }
    }
    return ['status' => $status, 'corpo' => $resposta, 'json' => json_decode($resposta, true), 'location' => $location];
}

// ---------------------------------------------------------------------------
// Dados de teste
// ---------------------------------------------------------------------------
function criarUsuario(PDO $db, string $tipo, string $nome): int
{
    $db->prepare("INSERT INTO usuarios (email, senha, tipo, nome, status) VALUES (?, ?, ?, ?, 'ativo')")
       ->execute([uniqid($tipo) . '@teste.local', password_hash('x', PASSWORD_DEFAULT), $tipo, $nome]);
    return (int) $db->lastInsertId();
}

/** Vendedor, comprador, produto com $estoque, conversa e proposta de $quantidade. */
function criarCenario(PDO $db, int $estoque, int $quantidade, string $status = 'negociacao'): array
{
    $vendedorUsuario = criarUsuario($db, 'vendedor', 'Vendedor Teste');
    $db->prepare("INSERT INTO vendedores (usuario_id, cpf_cnpj, nome_comercial) VALUES (?, '00000000000191', 'Sítio Teste')")->execute([$vendedorUsuario]);
    $vendedorId = (int) $db->lastInsertId();
    $compradorUsuario = criarUsuario($db, 'comprador', 'Comprador Teste');
    $db->prepare("INSERT INTO compradores (usuario_id, cpf_cnpj) VALUES (?, '00000000000')")->execute([$compradorUsuario]);
    $db->prepare("INSERT INTO produtos (vendedor_id, nome, preco, estoque, status) VALUES (?, 'Laranja', 10.00, ?, 'ativo')")->execute([$vendedorId, $estoque]);
    $produtoId = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO chat_conversas (produto_id, comprador_id, vendedor_id) VALUES (?, ?, ?)")->execute([$produtoId, $compradorUsuario, $vendedorUsuario]);
    $conversaId = (int) $db->lastInsertId();
    $propostaId = criarProposta($db, $compradorUsuario, $vendedorUsuario, $produtoId, $quantidade, $status);
    return compact('vendedorUsuario', 'vendedorId', 'compradorUsuario', 'produtoId', 'conversaId', 'propostaId');
}

function criarProposta(PDO $db, int $comprador, int $vendedor, int $produto, int $quantidade, string $status = 'negociacao'): int
{
    $db->prepare("INSERT INTO propostas (comprador_id, vendedor_id, produto_id, preco_proposto, quantidade_proposta, forma_pagamento, opcao_frete, status)
                  VALUES (?, ?, ?, 10.00, ?, 'à vista', 'comprador', ?)")->execute([$comprador, $vendedor, $produto, $quantidade, $status]);
    return (int) $db->lastInsertId();
}

function valor(PDO $db, string $sql, array $parametros = [])
{
    $consulta = $db->prepare($sql);
    $consulta->execute($parametros);
    return $consulta->fetchColumn();
}

// ---------------------------------------------------------------------------
// Execução
// ---------------------------------------------------------------------------
$base = sys_get_temp_dir() . '/eoc_testes';
@mkdir($base, 0777, true);
$servidor = null;
try {
    echo "Montando banco de testes (" . DB_NOME . ") a partir do db/schema.sql...\n";
    $db = criarBanco($config, $publicHtml . '/db/schema.sql');
    echo "Copiando o site para $base...\n";
    $site = montarSite($publicHtml, $base);
    $porta = portaLivre();
    $servidor = subirServidor($site, $base, $config, $porta);

    $csrf = bin2hex(random_bytes(16));
    $sessaoDe = function (int $usuarioId, string $tipo) use ($base, $csrf): string {
        return criarSessao($base, ['usuario_id' => $usuarioId, 'usuario_tipo' => $tipo, 'usuario_nome' => "Teste $tipo", 'csrf_token' => $csrf]);
    };
    $responder = function (string $sessao, int $propostaId, string $acao, bool $comCsrf = true) use ($porta, $csrf): array {
        return requisicao($porta, 'POST', 'src/chat/responder_proposta.php',
            json_encode(['proposta_id' => $propostaId, 'acao' => $acao]), $comCsrf ? ["X-CSRF-Token: $csrf"] : [], $sessao);
    };
    $assinar = function (string $sessao, array $c) use ($porta, $csrf): array {
        return requisicao($porta, 'POST', 'src/chat/salvar_assinatura.php',
            json_encode(['proposta_id' => $c['propostaId'], 'assinatura_imagem' => 'data:image/png;base64,iVBORw0KGgo=', 'conversa_id' => $c['conversaId']]),
            ["X-CSRF-Token: $csrf"], $sessao);
    };
    $estoque = fn (array $c) => (int) valor($db, 'SELECT estoque FROM produtos WHERE id = ?', [$c['produtoId']]);
    $statusProposta = fn (int $id) => valor($db, 'SELECT status FROM propostas WHERE ID = ?', [$id]);

    // =======================================================================
    secao('Proposta → estoque');
    // =======================================================================
    teste('vendedor aceita: proposta "aceita" e estoque baixa a quantidade', function () use ($db, $sessaoDe, $responder, $estoque, $statusProposta) {
        $c = criarCenario($db, 10, 3);
        $r = $responder($sessaoDe($c['vendedorUsuario'], 'vendedor'), $c['propostaId'], 'aceitar');
        confere($r['json']['success'] ?? null, true, 'success (resposta: ' . $r['corpo'] . ')');
        confere($statusProposta($c['propostaId']), 'aceita', 'status da proposta');
        confere($estoque($c), 7, 'estoque');
    });

    teste('estoque insuficiente: recusa e não mexe em nada (rollback)', function () use ($db, $sessaoDe, $responder, $estoque, $statusProposta) {
        $c = criarCenario($db, 2, 3);
        $r = $responder($sessaoDe($c['vendedorUsuario'], 'vendedor'), $c['propostaId'], 'aceitar');
        confere($r['json']['success'] ?? null, false, 'success');
        confere($statusProposta($c['propostaId']), 'negociacao', 'status da proposta');
        confere($estoque($c), 2, 'estoque');
    });

    teste('duas propostas do mesmo produto: a segunda que não cabe no saldo é recusada', function () use ($db, $sessaoDe, $responder, $estoque, $statusProposta) {
        $c = criarCenario($db, 10, 6);
        $segunda = criarProposta($db, $c['compradorUsuario'], $c['vendedorUsuario'], $c['produtoId'], 6);
        $sessao = $sessaoDe($c['vendedorUsuario'], 'vendedor');
        confere($responder($sessao, $c['propostaId'], 'aceitar')['json']['success'] ?? null, true, 'primeiro aceite');
        confere($responder($sessao, $segunda, 'aceitar')['json']['success'] ?? null, false, 'segundo aceite');
        confere($estoque($c), 4, 'estoque');
        confere($statusProposta($segunda), 'negociacao', 'status da segunda proposta');
    });

    teste('comprador cancela proposta já aceita: estoque volta', function () use ($db, $sessaoDe, $responder, $estoque, $statusProposta) {
        $c = criarCenario($db, 10, 3);
        $responder($sessaoDe($c['vendedorUsuario'], 'vendedor'), $c['propostaId'], 'aceitar');
        $r = $responder($sessaoDe($c['compradorUsuario'], 'comprador'), $c['propostaId'], 'cancelar');
        confere($r['json']['success'] ?? null, true, 'success (resposta: ' . $r['corpo'] . ')');
        confere($statusProposta($c['propostaId']), 'cancelada', 'status da proposta');
        confere($estoque($c), 10, 'estoque');
    });

    teste('vendedor recusa: estoque não muda', function () use ($db, $sessaoDe, $responder, $estoque, $statusProposta) {
        $c = criarCenario($db, 10, 3);
        $r = $responder($sessaoDe($c['vendedorUsuario'], 'vendedor'), $c['propostaId'], 'recusar');
        confere($r['json']['success'] ?? null, true, 'success (resposta: ' . $r['corpo'] . ')');
        confere($statusProposta($c['propostaId']), 'recusada', 'status da proposta');
        confere($estoque($c), 10, 'estoque');
    });

    teste('sem token CSRF: 403 e nada muda', function () use ($db, $sessaoDe, $responder, $estoque, $statusProposta) {
        $c = criarCenario($db, 10, 3);
        $r = $responder($sessaoDe($c['vendedorUsuario'], 'vendedor'), $c['propostaId'], 'aceitar', false);
        confere($r['status'], 403, 'status HTTP');
        confere($statusProposta($c['propostaId']), 'negociacao', 'status da proposta');
        confere($estoque($c), 10, 'estoque');
    });

    teste('vendedor de outra proposta não consegue aceitar', function () use ($db, $sessaoDe, $responder, $estoque) {
        $c = criarCenario($db, 10, 3);
        $intruso = criarUsuario($db, 'vendedor', 'Outro Vendedor');
        $r = $responder($sessaoDe($intruso, 'vendedor'), $c['propostaId'], 'aceitar');
        confere($r['json']['success'] ?? null, false, 'success');
        confere($estoque($c), 10, 'estoque');
    });

    teste('sem login: não autenticado', function () use ($db, $porta) {
        $c = criarCenario($db, 10, 3);
        $r = requisicao($porta, 'POST', 'src/chat/responder_proposta.php', json_encode(['proposta_id' => $c['propostaId'], 'acao' => 'aceitar']));
        confere($r['json']['success'] ?? null, false, 'success');
    });

    teste('acordo com assinatura: estoque só baixa quando as duas partes assinam', function () use ($db, $sessaoDe, $responder, $assinar, $estoque, $statusProposta) {
        $c = criarCenario($db, 10, 3);
        $vendedor = $sessaoDe($c['vendedorUsuario'], 'vendedor');
        $comprador = $sessaoDe($c['compradorUsuario'], 'comprador');
        confere($responder($vendedor, $c['propostaId'], 'aceitar_para_assinatura')['json']['success'] ?? null, true, 'aceitar para assinatura');
        confere($statusProposta($c['propostaId']), 'assinando', 'status depois do aceite');
        confere($estoque($c), 10, 'estoque antes das assinaturas');

        $r = $assinar($comprador, $c);
        confere($r['json']['success'] ?? null, true, 'assinatura do comprador (resposta: ' . $r['corpo'] . ')');
        confere($r['json']['ambas_assinadas'] ?? null, false, 'ambas assinadas depois do comprador');
        confere($estoque($c), 10, 'estoque com uma assinatura');

        $r = $assinar($vendedor, $c);
        confere($r['json']['ambas_assinadas'] ?? null, true, 'ambas assinadas depois do vendedor (resposta: ' . $r['corpo'] . ')');
        confere($statusProposta($c['propostaId']), 'aceita', 'status final');
        confere($estoque($c), 7, 'estoque final');
        confere((int) valor($db, "SELECT COUNT(*) FROM chat_mensagens WHERE conversa_id = ? AND mensagem LIKE '%ACORDO CONCLU%'", [$c['conversaId']]), 1, 'mensagem de acordo no chat');
    });

    teste('assinar duas vezes a mesma proposta é recusado', function () use ($db, $sessaoDe, $responder, $assinar) {
        $c = criarCenario($db, 10, 3);
        $comprador = $sessaoDe($c['compradorUsuario'], 'comprador');
        $responder($sessaoDe($c['vendedorUsuario'], 'vendedor'), $c['propostaId'], 'aceitar_para_assinatura');
        $assinar($comprador, $c);
        confere($assinar($comprador, $c)['json']['success'] ?? null, false, 'segunda assinatura');
        confere((int) valor($db, 'SELECT COUNT(*) FROM propostas_assinaturas WHERE proposta_id = ?', [$c['propostaId']]), 1, 'assinaturas gravadas');
    });

    teste('assinatura final sem estoque: desfaz tudo (proposta segue "assinando")', function () use ($db, $sessaoDe, $responder, $assinar, $estoque, $statusProposta) {
        $c = criarCenario($db, 10, 3);
        $vendedor = $sessaoDe($c['vendedorUsuario'], 'vendedor');
        $responder($vendedor, $c['propostaId'], 'aceitar_para_assinatura');
        $assinar($sessaoDe($c['compradorUsuario'], 'comprador'), $c);
        $db->prepare('UPDATE produtos SET estoque = 1 WHERE id = ?')->execute([$c['produtoId']]); // vendido em outro acordo
        confere($assinar($vendedor, $c)['json']['success'] ?? null, false, 'assinatura do vendedor');
        confere($statusProposta($c['propostaId']), 'assinando', 'status da proposta');
        confere($estoque($c), 1, 'estoque');
        confere((int) valor($db, 'SELECT COUNT(*) FROM propostas_assinaturas WHERE proposta_id = ?', [$c['propostaId']]), 1, 'assinaturas gravadas');
    });

    // =======================================================================
    secao('Webhook do Stripe');
    // =======================================================================
    $webhook = function (array $evento, ?string $segredo = SEGREDO_WEBHOOK, ?int $momento = null) use ($porta): array {
        $evento += ['id' => 'evt_' . bin2hex(random_bytes(8)), 'object' => 'event', 'api_version' => '2024-06-20', 'created' => time(), 'livemode' => false];
        $corpo = json_encode($evento);
        $momento = $momento ?? time();
        $cabecalhos = $segredo === null ? [] : ['Stripe-Signature: t=' . $momento . ',v1=' . hash_hmac('sha256', "$momento.$corpo", $segredo)];
        return requisicao($porta, 'POST', 'src/vendedor/webhook_stripe.php', $corpo, $cabecalhos);
    };
    $vendedorStripe = function (string $statusAssinatura = 'ativo', int $plano = 2) use ($db): array {
        $usuario = criarUsuario($db, 'vendedor', 'Vendedor Stripe');
        $cliente = 'cus_' . bin2hex(random_bytes(6));
        $assinatura = 'sub_' . bin2hex(random_bytes(6));
        $db->prepare("INSERT INTO vendedores (usuario_id, cpf_cnpj, plano_id, status_assinatura, stripe_customer_id, stripe_subscription_id, data_vencimento_assinatura)
                      VALUES (?, '00000000000191', ?, ?, ?, ?, '2030-01-01 00:00:00')")->execute([$usuario, $plano, $statusAssinatura, $cliente, $assinatura]);
        return ['id' => (int) $db->lastInsertId(), 'cliente' => $cliente, 'assinatura' => $assinatura];
    };
    $vendedor = fn (int $id) => $db->query("SELECT plano_id, status_assinatura, data_vencimento_assinatura FROM vendedores WHERE id = $id")->fetch();
    $registro = fn (string $eventoTipo) => $db->query('SELECT status, tipo FROM pagamentos_stripe WHERE tipo = ' . $db->quote($eventoTipo) . ' ORDER BY id DESC LIMIT 1')->fetch();

    teste('GET no webhook: 405', function () use ($porta) {
        confere(requisicao($porta, 'GET', 'src/vendedor/webhook_stripe.php')['status'], 405, 'status HTTP');
    });

    teste('POST sem assinatura do Stripe: 400, nada muda e fica registrado como recusado', function () use ($webhook, $vendedorStripe, $vendedor, $db) {
        $v = $vendedorStripe('ativo');
        $antes = (int) valor($db, "SELECT COUNT(*) FROM pagamentos_stripe WHERE status = 'recusado'");
        $r = $webhook(['type' => 'customer.subscription.deleted', 'data' => ['object' => ['object' => 'subscription', 'id' => $v['assinatura'], 'customer' => $v['cliente']]]], null);
        confere($r['status'], 400, 'status HTTP');
        confere($vendedor($v['id'])['status_assinatura'], 'ativo', 'status da assinatura');
        confere((int) valor($db, "SELECT COUNT(*) FROM pagamentos_stripe WHERE status = 'recusado'"), $antes + 1, 'registros recusados');
    });

    teste('assinatura com segredo errado: 400 e nada muda', function () use ($webhook, $vendedorStripe, $vendedor) {
        $v = $vendedorStripe('ativo');
        $r = $webhook(['type' => 'customer.subscription.deleted', 'data' => ['object' => ['object' => 'subscription', 'id' => $v['assinatura'], 'customer' => $v['cliente']]]], 'whsec_errado');
        confere($r['status'], 400, 'status HTTP');
        confere($vendedor($v['id'])['plano_id'], 2, 'plano');
    });

    teste('evento antigo reenviado (mais de 5 min): 400', function () use ($webhook, $vendedorStripe, $vendedor) {
        $v = $vendedorStripe('ativo');
        $r = $webhook(['type' => 'customer.subscription.deleted', 'data' => ['object' => ['object' => 'subscription', 'id' => $v['assinatura'], 'customer' => $v['cliente']]]], SEGREDO_WEBHOOK, time() - 3600);
        confere($r['status'], 400, 'status HTTP');
        confere($vendedor($v['id'])['status_assinatura'], 'ativo', 'status da assinatura');
    });

    teste('invoice.paid: assinatura ativa e vencimento = fim do período pago', function () use ($webhook, $vendedorStripe, $vendedor, $registro) {
        $v = $vendedorStripe('atrasado');
        $fimPeriodo = strtotime('+1 month 12:00');
        $r = $webhook(['type' => 'invoice.paid', 'data' => ['object' => [
            'object' => 'invoice', 'id' => 'in_teste', 'customer' => $v['cliente'], 'subscription' => $v['assinatura'],
            'amount_paid' => 4990, 'currency' => 'brl', 'customer_email' => 'v@teste.local',
            'lines' => ['object' => 'list', 'data' => [['object' => 'line_item', 'period' => ['start' => time(), 'end' => $fimPeriodo]]]],
        ]]]);
        confere($r['status'], 200, 'status HTTP');
        $dados = $vendedor($v['id']);
        confere($dados['status_assinatura'], 'ativo', 'status da assinatura');
        confere($dados['data_vencimento_assinatura'], date('Y-m-d H:i:s', $fimPeriodo), 'vencimento');
        confere($registro('invoice.paid')['status'] ?? null, 'ok', 'histórico de pagamentos');
    });

    teste('invoice.payment_failed: assinatura fica "atrasado" e o histórico registra a falha', function () use ($webhook, $vendedorStripe, $vendedor, $registro) {
        $v = $vendedorStripe('ativo');
        $r = $webhook(['type' => 'invoice.payment_failed', 'data' => ['object' => [
            'object' => 'invoice', 'id' => 'in_falha', 'customer' => $v['cliente'], 'subscription' => $v['assinatura'],
            'amount_due' => 4990, 'currency' => 'brl',
        ]]]);
        confere($r['status'], 200, 'status HTTP');
        confere($vendedor($v['id'])['status_assinatura'], 'atrasado', 'status da assinatura');
        confere($vendedor($v['id'])['plano_id'], 2, 'plano (continua até o Stripe desistir)');
        confere($registro('invoice.payment_failed')['status'] ?? null, 'falha', 'histórico de pagamentos');
    });

    teste('customer.subscription.deleted: volta para o plano grátis, expirado, sem vencimento', function () use ($webhook, $vendedorStripe, $vendedor) {
        $v = $vendedorStripe('ativo', 3);
        $r = $webhook(['type' => 'customer.subscription.deleted', 'data' => ['object' => ['object' => 'subscription', 'id' => $v['assinatura'], 'customer' => $v['cliente']]]]);
        confere($r['status'], 200, 'status HTTP');
        confere($vendedor($v['id']), ['plano_id' => 1, 'status_assinatura' => 'expirado', 'data_vencimento_assinatura' => null], 'vendedor');
    });

    teste('cancelamento de outra assinatura do mesmo cliente não derruba o plano atual', function () use ($webhook, $vendedorStripe, $vendedor) {
        $v = $vendedorStripe('ativo', 3);
        $r = $webhook(['type' => 'customer.subscription.deleted', 'data' => ['object' => ['object' => 'subscription', 'id' => 'sub_antiga', 'customer' => $v['cliente']]]]);
        confere($r['status'], 200, 'status HTTP');
        confere($vendedor($v['id'])['plano_id'], 3, 'plano');
    });

    teste('customer.subscription.paused e resumed', function () use ($webhook, $vendedorStripe, $vendedor) {
        $v = $vendedorStripe('ativo');
        $evento = fn (string $tipo) => ['type' => $tipo, 'data' => ['object' => ['object' => 'subscription', 'id' => $v['assinatura'], 'customer' => $v['cliente']]]];
        $webhook($evento('customer.subscription.paused'));
        confere($vendedor($v['id'])['status_assinatura'], 'pausado', 'depois de pausar');
        $webhook($evento('customer.subscription.resumed'));
        confere($vendedor($v['id'])['status_assinatura'], 'ativo', 'depois de retomar');
    });

    teste('evento que o site não usa: 200 e não entra no histórico', function () use ($webhook, $db) {
        $antes = (int) valor($db, 'SELECT COUNT(*) FROM pagamentos_stripe');
        $r = $webhook(['type' => 'customer.created', 'data' => ['object' => ['object' => 'customer', 'id' => 'cus_novo']]]);
        confere($r['status'], 200, 'status HTTP');
        confere((int) valor($db, 'SELECT COUNT(*) FROM pagamentos_stripe'), $antes, 'registros no histórico');
    });

    // =======================================================================
    secao('Busca de anúncios e alertas');
    // =======================================================================
    // Vendedores com plano 4 (até 4 anúncios visíveis) em cidades conhecidas
    $vendedorEm = function (string $estado, string $cidade, ?array $estados = null, ?array $cidades = null) use ($db): array {
        $usuario = criarUsuario($db, 'vendedor', "Vendedor $cidade");
        $db->prepare("INSERT INTO vendedores (usuario_id, cpf_cnpj, nome_comercial, plano_id, estado, cidade, estados_atendidos, cidades_atendidas)
                      VALUES (?, '00000000000191', ?, 4, ?, ?, ?, ?)")
           ->execute([$usuario, "Sítio $cidade", $estado, $cidade,
                      $estados === null ? null : json_encode($estados), $cidades === null ? null : json_encode($cidades, JSON_UNESCAPED_UNICODE)]);
        return ['usuario' => $usuario, 'id' => (int) $db->lastInsertId()];
    };
    $produto = function (array $vendedor, string $nome, float $preco, string $categoria = 'Frutas Cítricas') use ($db): int {
        $db->prepare("INSERT INTO produtos (vendedor_id, nome, preco, estoque, status, categoria) VALUES (?, ?, ?, 50, 'ativo', ?)")
           ->execute([$vendedor['id'], $nome, $preco, $categoria]);
        return (int) $db->lastInsertId();
    };
    $campinas = $vendedorEm('SP', 'Campinas', ['SP', 'MG'], ['SP' => ['Campinas', 'Valinhos']]);
    $sorocaba = $vendedorEm('SP', 'Sorocaba');
    $bh = $vendedorEm('MG', 'Belo Horizonte', ['MG']);
    $produto($campinas, 'Pokan de Campinas', 5.00);
    $produto($sorocaba, 'Lima de Sorocaba', 12.00);
    $produto($bh, 'Manga de BH', 30.00, 'Frutas Tropicais');

    // Quais dos três produtos aparecem na listagem com estes filtros
    $listar = function (array $parametros) use ($porta): array {
        $r = requisicao($porta, 'GET', 'src/anuncios.php?' . http_build_query($parametros));
        if ($r['status'] !== 200) {
            throw new RuntimeException("listagem respondeu {$r['status']}");
        }
        return array_values(array_filter(['Pokan de Campinas', 'Lima de Sorocaba', 'Manga de BH'], fn ($n) => strpos($r['corpo'], $n) !== false));
    };

    teste('estado: vendedores que ficam no estado', function () use ($listar) {
        confere($listar(['estado' => 'SP']), ['Pokan de Campinas', 'Lima de Sorocaba'], 'anúncios');
    });
    teste('cidade: só a cidade (sem diferenciar maiúsculas e acentos)', function () use ($listar) {
        confere($listar(['estado' => 'SP', 'cidade' => 'campinas']), ['Pokan de Campinas'], 'anúncios');
    });
    teste('raio: 25 km de Valinhos pega Campinas, 100 km pega Sorocaba também', function () use ($listar) {
        confere($listar(['estado' => 'SP', 'cidade' => 'Valinhos', 'raio' => 25]), ['Pokan de Campinas'], 'com 25 km');
        confere($listar(['estado' => 'SP', 'cidade' => 'Valinhos', 'raio' => 100]), ['Pokan de Campinas', 'Lima de Sorocaba'], 'com 100 km');
        confere($listar(['estado' => 'SP', 'cidade' => 'Valinhos']), [], 'só Valinhos');
    });
    teste('preço mínimo e máximo (aceita vírgula)', function () use ($listar) {
        confere($listar(['preco_min' => '10,00', 'preco_max' => '20']), ['Lima de Sorocaba'], 'entre 10 e 20');
        confere($listar(['preco_max' => '5']), ['Pokan de Campinas'], 'até 5');
    });
    teste('entrega: só quem entrega no local escolhido', function () use ($listar) {
        confere($listar(['estado' => 'SP', 'cidade' => 'Valinhos', 'entrega' => 1]), ['Pokan de Campinas'], 'entrega em Valinhos');
        confere($listar(['estado' => 'SP', 'cidade' => 'Santos', 'entrega' => 1]), [], 'entrega em Santos (fora da lista de cidades)');
        confere($listar(['estado' => 'MG', 'cidade' => 'Uberlândia', 'entrega' => 1]), ['Pokan de Campinas', 'Manga de BH'], 'entrega em Uberlândia (MG inteiro)');
    });
    teste('categoria e pesquisa combinadas com local', function () use ($listar) {
        confere($listar(['categoria' => 'Frutas Tropicais']), ['Manga de BH'], 'categoria');
        confere($listar(['pesquisa' => 'Lima', 'estado' => 'SP']), ['Lima de Sorocaba'], 'pesquisa + estado');
    });
    teste('parâmetros da URL não voltam sem escape na página (XSS)', function () use ($porta) {
        $r = requisicao($porta, 'GET', 'src/anuncios.php?' . http_build_query(['pesquisa' => '"><script>alert(1)</script>', 'ordenacao' => "'><b>x", 'outro' => '"><i>y']));
        confere(strpos($r['corpo'], '<script>alert(1)') === false && strpos($r['corpo'], "'><b>x") === false && strpos($r['corpo'], '"><i>y') === false, true, 'HTML injetado ausente');
    });

    teste('alerta: salvar pela página, avisar só quem combina, sem duplicar', function () use ($db, $porta, $sessaoDe, $csrf, $produto, $campinas, $sorocaba, $site) {
        $comprador = criarUsuario($db, 'comprador', 'Comprador Alerta');
        $sessao = $sessaoDe($comprador, 'comprador');
        $salvar = fn () => requisicao($porta, 'POST', 'src/alertas.php',
            http_build_query(['acao' => 'salvar', 'csrf_token' => $csrf, 'estado' => 'SP', 'cidade' => 'Valinhos', 'raio' => 25]),
            ['Content-Type: application/x-www-form-urlencoded'], $sessao);
        $salvar();
        $salvar(); // a mesma busca de novo não cria outro alerta
        confere((int) valor($db, 'SELECT COUNT(*) FROM alertas_busca WHERE usuario_id = ?', [$comprador]), 1, 'alertas salvos');

        require_once $site . '/src/functions/busca_functions.php';
        $longe = $produto($sorocaba, 'Ponkan Sorocaba Nova', 8.00);
        confere(alertasAvisarNovoAnuncio($db, $longe), 0, 'avisos para anúncio a 80 km');
        $perto = $produto($campinas, 'Laranja Campinas Nova', 8.00);
        confere(alertasAvisarNovoAnuncio($db, $perto), 1, 'avisos para anúncio a 12 km');
        confere((string) valor($db, 'SELECT url FROM notificacoes WHERE usuario_id = ? ORDER BY id DESC LIMIT 1', [$comprador]), "visualizar_anuncio?anuncio_id=$perto", 'link da notificação');

        $sem = requisicao($porta, 'POST', 'src/alertas.php', http_build_query(['acao' => 'salvar', 'csrf_token' => 'errado', 'estado' => 'MG']),
            ['Content-Type: application/x-www-form-urlencoded'], $sessao);
        confere((int) valor($db, 'SELECT COUNT(*) FROM alertas_busca WHERE usuario_id = ?', [$comprador]), 1, 'alertas depois de POST sem CSRF válido');
    });
    // =======================================================================
    secao('App instalável (PWA)');
    // =======================================================================
    teste('páginas HTML recebem manifest e service worker; arquivos existem', function () use ($porta) {
        $pagina = requisicao($porta, 'GET', 'src/anuncios.php', '', ['Accept: text/html']);
        confere(substr_count($pagina['corpo'], 'rel="manifest"'), 1, 'link do manifest na página');
        confere(strpos($pagina['corpo'], 'serviceWorker') !== false, true, 'registro do service worker');
        $json = requisicao($porta, 'GET', 'src/chat/responder_proposta.php', '', ['Accept: text/html']);
        confere(strpos($json['corpo'], 'rel="manifest"'), false, 'resposta JSON não recebe o manifest');
        $manifest = json_decode(requisicao($porta, 'GET', 'manifest.webmanifest')['corpo'], true);
        confere($manifest['display'] ?? null, 'standalone', 'manifest');
        confere(requisicao($porta, 'GET', 'sw.js')['status'], 200, 'sw.js');
        confere(requisicao($porta, 'GET', 'offline.html')['status'], 200, 'offline.html');
    });
    // =======================================================================
    secao('Mensagens de redirecionamento (?erro= sai da URL)');
    // =======================================================================
    teste('a mensagem vai pela sessão, aparece uma vez e não pode ser forjada pela URL', function () use ($porta, $base, $db) {
        $sessao = criarSessao($base, ['usuario_id' => criarUsuario($db, 'comprador', 'Flash'), 'usuario_tipo' => 'comprador']);
        $html = ['Accept: text/html'];
        $r = requisicao($porta, 'GET', 'src/teste_redirecionar.php', '', $html, $sessao, false);
        confere($r['location'], 'teste_receber.php?id=7', 'Location sem a mensagem');
        confere(requisicao($porta, 'GET', 'src/teste_receber.php?id=7', '', $html, $sessao)['json'], ['id' => '7', 'erro' => 'Falhou X'], 'primeira visita');
        confere(requisicao($porta, 'GET', 'src/teste_receber.php?id=7', '', $html, $sessao)['json'], ['id' => '7'], 'ao recarregar');
        confere(requisicao($porta, 'GET', 'src/teste_receber.php?erro=Forjado&sucesso=x', '', $html, $sessao)['json'], [], 'mensagem escrita na URL');
    });
    // =======================================================================
    secao('Páginas alteradas abrem sem erro de PHP');
    // =======================================================================
    teste('páginas de comprador, vendedor e master: 200 e nenhum erro/aviso novo no log', function () use ($db, $porta, $base, $sessaoDe) {
        $log = $base . '/privado/logs/erros_site.log';
        $tamanhoAntes = is_file($log) ? filesize($log) : 0;
        $c = criarCenario($db, 10, 3);
        $master = criarUsuario($db, 'master', 'Master Teste');
        $paginas = [
            ['comprador', $c['compradorUsuario'], ['src/comprador/favoritos.php', 'src/comprador/negociacoes.php', 'src/comprador/meus_chats.php', 'src/notificacoes.php', 'src/alertas.php', 'src/anuncios.php']],
            ['vendedor', $c['vendedorUsuario'], ['src/vendedor/anuncios.php', 'src/vendedor/negociacoes.php', 'src/vendedor/historico_compras.php', 'src/anuncios.php?estado=SP&cidade=Campinas&raio=50']],
            ['master', $master, ['src/master/monitoramento.php?aba=erros']], // fora: checklist.php, que chama o próprio site por HTTP e trava o servidor embutido (atende 1 requisição por vez)
        ];
        $falhas = [];
        foreach ($paginas as [$tipo, $usuario, $lista]) {
            $sessao = $sessaoDe($usuario, $tipo);
            foreach ($lista as $pagina) {
                $r = requisicao($porta, 'GET', $pagina, '', ['Accept: text/html'], $sessao);
                if ($r['status'] !== 200) {
                    $falhas[] = "$pagina ($tipo): HTTP {$r['status']}";
                }
            }
        }
        clearstatcache();
        $novos = is_file($log) ? (string) file_get_contents($log, false, null, $tamanhoAntes) : '';
        preg_match_all('/PHP (Fatal error|Parse error|Warning|Deprecated|Notice).*/', $novos, $m);
        confere(array_merge($falhas, array_unique($m[0])), [], 'falhas');
    });
} catch (Throwable $e) {
    echo "\nERRO ao preparar os testes: " . $e->getMessage() . "\n";
    $resultados['falhou']++;
} finally {
    if ($servidor) {
        proc_terminate($servidor);
        proc_close($servidor);
    }
    try {
        conectar($config)->exec('DROP DATABASE IF EXISTS `' . DB_NOME . '`');
    } catch (Throwable $e) {
    }
}

// O privado.php manda os erros do PHP para o log da pasta privada (aqui, a da cópia)
$arquivoErros = $base . '/privado/logs/erros_site.log';
$errosServidor = is_file($arquivoErros) ? trim((string) file_get_contents($arquivoErros)) : '';
echo "\n{$resultados['ok']} ok, {$resultados['falhou']} falha(s).\n";
if ($errosServidor !== '') {
    echo "Erros registrados pelo PHP durante os testes ($arquivoErros):\n" . mb_substr($errosServidor, -3000) . "\n";
}
exit($resultados['falhou'] > 0 ? 1 : 0);
