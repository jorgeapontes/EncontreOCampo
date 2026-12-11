<?php
declare(strict_types=1);
// tests/funcoes.php
// Funções usadas pelos testes automáticos (tests/run.php) e pelo teste de carga
// (tests/carga.php). Quem inclui define antes DB_NOME e SEGREDO_WEBHOOK.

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
    // Página lenta de propósito (1,1 s) e a limpeza do registro de lentidão, para os testes
    file_put_contents("$site/src/teste_lento.php", "<?php require 'conexao.php'; usleep(1100000); echo 'ok';");
    file_put_contents("$site/src/teste_lentidao_limpar.php", "<?php require 'conexao.php'; header('Content-Type: application/json'); echo json_encode(lentidaoLimpar());");
    file_put_contents("$site/.env", "APP_ENV=testing\nSTRIPE_SECRET_KEY=sk_test_automatico\nSTRIPE_PUBLISHABLE_KEY=pk_test_automatico\nSTRIPE_WEBHOOK_SECRET=" . SEGREDO_WEBHOOK . "\n"
        // SMTP numa porta fechada: o envio falha na hora e fica no log (prova que foi tentado)
        . "SMTP_HOST=127.0.0.1\nSMTP_PORT=1\nSMTP_USERNAME=site@teste.local\nSMTP_PASSWORD=x\nSMTP_ENCRYPTION=tls\n");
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
        // Sem "update" de reserva: se o composer.lock não instala aqui, também não
        // instalaria em produção, e o teste precisa falhar
        exec('composer install --no-dev --no-interaction --quiet' . $pasta . ' 2>&1', $saida, $codigo);
        if ($codigo !== 0) {
            throw new RuntimeException("composer install falhou (composer.lock fora de sincronia, pacote barrado por aviso de segurança ou sem internet):\n" . implode("\n", array_slice($saida, -10)));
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
