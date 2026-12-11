<?php
// tests/carga.php — teste de carga: o site com o banco cheio, como depois de crescer
//
// Cria (uma vez) o banco "eoc_carga" com dados falsos em volume:
//   8 mil vendedores, 16 mil compradores, 500 transportadores, ~24 mil anúncios,
//   80 mil conversas, 1,6 milhão de mensagens, 40 mil propostas, 400 mil notificações,
//   150 mil favoritos e 20 mil avaliações; e um vendedor e um comprador "pesados"
//   (com milhares de conversas), que são o pior caso das listas de conversas.
// Depois sobe a cópia do site (igual ao tests/run.php) apontando para esse banco e
// mede, várias vezes, o tempo de resposta das páginas e das verificações periódicas.
//
// Uso (na raiz do repositório, com o MySQL/MariaDB local ligado):
//   php tests/carga.php              usa o banco eoc_carga se já existir
//   php tests/carga.php --recriar    apaga e gera os dados de novo (alguns minutos)
//   php tests/carga.php --vezes=30   repetições por página (padrão 15)
//
// Só mexe no banco "eoc_carga". Para o teste ficar mais perto de produção, aumenta o
// cache do InnoDB do MariaDB local para 512 MB (volta ao normal ao reiniciar o XAMPP).

declare(strict_types=1);

date_default_timezone_set('America/Sao_Paulo');
set_time_limit(0);

const DB_NOME = 'eoc_carga';
const SEGREDO_WEBHOOK = 'whsec_teste_automatico';

$raizRepo = dirname(__DIR__);
$publicHtml = $raizRepo . '/public_html';
$config = [
    'host'    => getenv('EOC_TESTE_DB_HOST') ?: '127.0.0.1',
    'porta'   => getenv('EOC_TESTE_DB_PORT') ?: '3306',
    'usuario' => getenv('EOC_TESTE_DB_USUARIO') ?: 'root',
    'senha'   => (string) (getenv('EOC_TESTE_DB_SENHA') ?: ''),
];
require __DIR__ . '/funcoes.php';

$recriar = in_array('--recriar', $argv, true);
$vezes = 15;
foreach ($argv as $arg) {
    if (preg_match('/^--vezes=(\d+)$/', $arg, $m)) {
        $vezes = max(3, (int) $m[1]);
    }
}

// Quantidades
const N_VENDEDORES = 8000;
const N_COMPRADORES = 16000;
const N_TRANSPORTADORES = 500;
const N_CONVERSAS = 80000;
const MSGS_POR_CONVERSA = 20;
const N_PROPOSTAS = 40000;
const N_NOTIFICACOES = 400000;
const N_FAVORITOS = 150000;
const N_AVALIACOES = 20000;
// Usuários "pesados" (pior caso): conversas a mais só para eles
const CONVERSAS_VENDEDOR_PESADO = 3000;
const CONVERSAS_COMPRADOR_PESADO = 800;

function etapa(string $texto): void
{
    static $inicio = null;
    $inicio = $inicio ?? microtime(true);
    printf("  [%5.1fs] %s\n", microtime(true) - $inicio, $texto);
}

function popular(PDO $db): void
{
    $V = N_VENDEDORES;
    $C = N_COMPRADORES;
    $T = N_TRANSPORTADORES;
    $senha = password_hash('carga', PASSWORD_DEFAULT);
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    $db->exec('SET unique_checks = 0');

    // Cidades com coordenadas no src/data/municipios_coordenadas.php (filtro de raio)
    $cidades = "ELT(1 + MOD(seq, 12), 'Campinas', 'Valinhos', 'Sorocaba', 'Jundiaí', 'Piracicaba', 'Limeira',
                    'Ribeirão Preto', 'Bauru', 'São Paulo', 'Atibaia', 'Bragança Paulista', 'Indaiatuba')";
    $categorias = "ELT(1 + MOD(seq, 6), 'Frutas Cítricas', 'Frutas Tropicais', 'Frutas de Caroço', 'Frutas Vermelhas', 'Frutas Secas', 'Frutas Exóticas')";
    $frutas = "ELT(1 + MOD(seq * 7, 15), 'Laranja', 'Limão', 'Manga', 'Banana', 'Abacaxi', 'Pêssego', 'Morango', 'Uva',
                   'Mamão', 'Goiaba', 'Maracujá', 'Tangerina', 'Acerola', 'Caqui', 'Ameixa')";

    // Usuários: ids 1..V vendedores, V+1..V+C compradores, depois transportadores
    $total = $V + $C + $T;
    $db->exec("INSERT INTO usuarios (id, email, senha, tipo, nome, status)
               SELECT seq, CONCAT('carga', seq, '@teste.local'), '$senha',
                      IF(seq <= $V, 'vendedor', IF(seq <= $V + $C, 'comprador', 'transportador')),
                      CONCAT(IF(seq <= $V, 'Vendedor ', IF(seq <= $V + $C, 'Comprador ', 'Transportador ')), seq), 'ativo'
               FROM seq_1_to_$total");
    etapa("$total usuários");

    $db->exec("INSERT INTO vendedores (usuario_id, tipo_pessoa, cpf_cnpj, nome_comercial, estado, cidade, plano_id, estados_atendidos, cidades_atendidas)
               SELECT seq, 'cnpj', LPAD(seq, 14, '0'), CONCAT('Sítio ', seq), 'SP', $cidades, 1 + MOD(seq, 4),
                      IF(MOD(seq, 2) = 0, '[\"SP\",\"MG\"]', '[\"SP\"]'),
                      IF(MOD(seq, 3) = 0, '{\"SP\":[\"Campinas\",\"Sorocaba\"]}', '{}')
               FROM seq_1_to_$V");
    $db->exec("INSERT INTO compradores (usuario_id, tipo_pessoa, cpf_cnpj, estado, cidade)
               SELECT $V + seq, 'cpf', LPAD(seq, 11, '0'), 'SP', $cidades FROM seq_1_to_$C");
    $db->exec("INSERT INTO transportadores (usuario_id) SELECT $V + $C + seq FROM seq_1_to_$T");
    etapa('perfis de vendedor, comprador e transportador');

    // Anúncios: 1 a 4 por vendedor (o limite dos planos é de 1 a 4), vendedores.id = usuario_id
    $db->exec("INSERT INTO produtos (vendedor_id, nome, descricao, preco, modo_precificacao, categoria, estoque, unidade_medida, status, data_criacao)
               SELECT v.id, CONCAT($frutas, ' ', IF(MOD(seq, 2) = 0, 'orgânica', 'selecionada'), ' lote ', seq),
                      CONCAT('Colheita da semana, produção própria. Lote ', seq, '. Entrega na região.'),
                      ROUND(2 + MOD(seq * 13, 4000) / 100, 2), 'por_quilo', $categorias, 100 + MOD(seq, 900), 'kg',
                      IF(MOD(seq, 10) = 0, 'inativo', 'ativo'), NOW() - INTERVAL MOD(seq * 37, 365 * 24) HOUR
               FROM vendedores v JOIN seq_1_to_4 s ON s.seq <= v.plano_id");
    $nProdutos = (int) $db->query('SELECT COUNT(*) FROM produtos')->fetchColumn();
    etapa("$nProdutos anúncios");

    // Conversas: comprador aleatório x produto aleatório; o vendedor 1 e o comprador V+1
    // recebem conversas a mais (pior caso)
    $db->exec("INSERT INTO chat_conversas (produto_id, comprador_id, vendedor_id, ultima_mensagem, ultima_mensagem_data, status, data_criacao)
               SELECT p.id, $V + 1 + MOD(s.seq * 7919, $C), p.vendedor_id, 'Olá, ainda tem disponível?',
                      NOW() - INTERVAL MOD(s.seq * 31, 90 * 24 * 60) MINUTE, 'ativo', NOW() - INTERVAL 90 DAY
               FROM seq_1_to_" . N_CONVERSAS . " s JOIN produtos p ON p.id = 1 + MOD(s.seq * 104729, $nProdutos)");
    $db->exec("INSERT INTO chat_conversas (produto_id, comprador_id, vendedor_id, ultima_mensagem, ultima_mensagem_data, status, data_criacao)
               SELECT (SELECT MIN(id) FROM produtos WHERE vendedor_id = 1), $V + 2 + MOD(seq, $C - 1), 1, 'Tenho interesse',
                      NOW() - INTERVAL seq MINUTE, 'ativo', NOW() - INTERVAL 60 DAY
               FROM seq_1_to_" . CONVERSAS_VENDEDOR_PESADO);
    $db->exec("INSERT INTO chat_conversas (produto_id, comprador_id, vendedor_id, ultima_mensagem, ultima_mensagem_data, status, data_criacao)
               SELECT p.id, $V + 1, p.vendedor_id, 'Qual o prazo de entrega?', NOW() - INTERVAL s.seq MINUTE, 'ativo', NOW() - INTERVAL 60 DAY
               FROM seq_1_to_" . CONVERSAS_COMPRADOR_PESADO . " s JOIN produtos p ON p.id = 1 + MOD(s.seq * 7, $nProdutos)");
    // vendedor_id das conversas é o usuario_id do vendedor (vendedores.id = usuario_id aqui)
    $nConversas = (int) $db->query('SELECT COUNT(*) FROM chat_conversas')->fetchColumn();
    etapa("$nConversas conversas");

    // Mensagens: 20 por conversa, alternando comprador e vendedor; 5% não lidas.
    // O gatilho do chat (chat_auditoria) roda para cada uma, como em produção.
    $porLote = 10000;
    $maiorId = (int) $db->query('SELECT MAX(id) FROM chat_conversas')->fetchColumn(); // os ids podem ter buracos
    for ($inicio = 0; $inicio < $maiorId; $inicio += $porLote) {
        $db->exec("INSERT INTO chat_mensagens (conversa_id, remetente_id, mensagem, tipo, lida, data_envio)
                   SELECT c.id, IF(MOD(s.seq, 2) = 0, c.comprador_id, c.vendedor_id),
                          CONCAT('Mensagem ', s.seq, ' sobre o pedido: quantidade, preço e entrega.'), 'texto',
                          IF(MOD(c.id + s.seq, 20) = 0, 0, 1), c.ultima_mensagem_data - INTERVAL (" . MSGS_POR_CONVERSA . " - s.seq) HOUR
                   FROM chat_conversas c JOIN seq_1_to_" . MSGS_POR_CONVERSA . " s
                   WHERE c.id > $inicio AND c.id <= " . ($inicio + $porLote));
    }
    etapa((int) $db->query('SELECT COUNT(*) FROM chat_mensagens')->fetchColumn() . ' mensagens (+ chat_auditoria pelo gatilho)');

    $db->exec("INSERT INTO propostas (comprador_id, vendedor_id, produto_id, preco_proposto, quantidade_proposta, forma_pagamento, opcao_frete, valor_total, status, data_inicio)
               SELECT c.comprador_id, c.vendedor_id, c.produto_id, 10, 1 + MOD(c.id, 50), 'à vista', 'comprador', 10 * (1 + MOD(c.id, 50)),
                      ELT(1 + MOD(c.id, 5), 'aceita', 'recusada', 'negociacao', 'cancelada', 'aceita'), c.ultima_mensagem_data
               FROM chat_conversas c WHERE MOD(c.id, 2) = 0 LIMIT " . N_PROPOSTAS);
    etapa('propostas');

    $db->exec("INSERT INTO notificacoes (usuario_id, mensagem, tipo, lida, url, data_criacao)
               SELECT 1 + MOD(seq * 7919, $V + $C), CONCAT('Você recebeu uma nova mensagem (', seq, ')'), 'info',
                      IF(MOD(seq, 10) = 0, 0, 1), 'notificacoes', NOW() - INTERVAL MOD(seq, 60 * 24 * 60) MINUTE
               FROM seq_1_to_" . N_NOTIFICACOES);
    $db->exec("INSERT IGNORE INTO favoritos (usuario_id, produto_id)
               SELECT $V + 1 + MOD(seq * 31, $C), 1 + MOD(seq * 104729, $nProdutos) FROM seq_1_to_" . N_FAVORITOS);
    $db->exec("INSERT INTO avaliacoes (avaliador_usuario_id, vendedor_id, nota, tipo)
               SELECT $V + 1 + MOD(seq, $C), 1 + MOD(seq * 13, $V), 3 + MOD(seq, 3), 'vendedor' FROM seq_1_to_" . N_AVALIACOES);
    etapa('notificações, favoritos e avaliações');

    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    $db->exec('SET unique_checks = 1');
    $db->query('ANALYZE TABLE usuarios, vendedores, compradores, produtos, chat_conversas, chat_mensagens, propostas, notificacoes, favoritos, avaliacoes')->fetchAll();
    $db->exec('CREATE TABLE carga_pronta (criado_em datetime)');
    $db->exec('INSERT INTO carga_pronta VALUES (NOW())');
    etapa('pronto');
}

/** Mede uma URL $vezes vezes; devolve [mediana_ms, p95_ms, status, bytes]. */
function medir(int $porta, string $caminho, ?string $sessao, int $vezes, array $cabecalhos = ['Accept: text/html']): array
{
    requisicao($porta, 'GET', $caminho, '', $cabecalhos, $sessao); // aquece (opcache, cache do banco)
    $tempos = [];
    $r = null;
    for ($i = 0; $i < $vezes; $i++) {
        $t = microtime(true);
        $r = requisicao($porta, 'GET', $caminho, '', $cabecalhos, $sessao);
        $tempos[] = (microtime(true) - $t) * 1000;
    }
    sort($tempos);
    return [$tempos[intdiv(count($tempos), 2)], $tempos[(int) floor(0.95 * (count($tempos) - 1))], $r['status'], strlen($r['corpo'])];
}

// ---------------------------------------------------------------------------
$base = sys_get_temp_dir() . '/eoc_carga';
@mkdir($base, 0777, true);
$servidor = null;
try {
    echo "Teste de carga — banco " . DB_NOME . "\n";
    $servidorDb = conectar($config);
    $servidorDb->exec('SET GLOBAL innodb_buffer_pool_size = ' . (512 * 1024 * 1024));
    $existe = (bool) $servidorDb->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '" . DB_NOME . "' AND table_name = 'carga_pronta'")->fetchColumn();
    if ($recriar || !$existe) {
        echo "Gerando os dados (alguns minutos)...\n";
        $db = criarBanco($config, $publicHtml . '/db/schema.sql');
        popular($db);
    } else {
        $db = conectar($config, DB_NOME);
        echo "Usando os dados já gerados (--recriar para gerar de novo).\n";
    }

    $site = montarSite($publicHtml, $base);
    @mkdir($base . '/sessoes', 0777, true);
    $porta = portaLivre();
    $servidor = subirServidor($site, $base, $config, $porta);

    $V = N_VENDEDORES;
    $tamanhos = [];
    foreach (['chat_mensagens', 'chat_auditoria', 'notificacoes', 'chat_conversas', 'produtos'] as $tabela) {
        $tamanhos[] = $tabela . ' ' . number_format((int) $db->query("SELECT COUNT(*) FROM $tabela")->fetchColumn(), 0, ',', '.');
    }
    echo 'Linhas: ' . implode(' · ', $tamanhos) . "\n";

    $csrf = bin2hex(random_bytes(16));
    $sessao = function (int $id, string $tipo) use ($base, $csrf): string {
        return criarSessao($base, ['usuario_id' => $id, 'usuario_tipo' => $tipo, 'usuario_nome' => "Carga $tipo", 'usuario_status' => 'ativo', 'csrf_token' => $csrf]);
    };
    $vendedorPesado = $sessao(1, 'vendedor');
    $vendedorTipico = $sessao(4321, 'vendedor');
    $compradorPesado = $sessao($V + 1, 'comprador');
    $compradorTipico = $sessao($V + 5000, 'comprador');
    $conversaPesada = (int) $db->query('SELECT id FROM chat_conversas WHERE vendedor_id = 1 ORDER BY id DESC LIMIT 1')->fetchColumn();
    $produtoPesado = (int) $db->query("SELECT produto_id FROM chat_conversas WHERE id = $conversaPesada")->fetchColumn();
    $agora = time();
    $json = ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'];

    $casos = [
        'Páginas públicas' => [
            ['Início', 'index.php', null, null],
            ['Anúncios (lista, página 1)', 'src/anuncios.php', null, null],
            ['Anúncios (página 40)', 'src/anuncios.php?pagina=40', null, null],
            ['Anúncios: busca por texto "manga"', 'src/anuncios.php?pesquisa=manga', null, null],
            ['Anúncios: Campinas + 50 km + preço', 'src/anuncios.php?estado=SP&cidade=Campinas&raio=50&preco_max=30', null, null],
            ['Anúncios: entrega em Campinas/SP', 'src/anuncios.php?entrega_estado=SP&entrega_cidade=Campinas', null, null],
            ['Anúncio (detalhe)', "src/visualizar_anuncio.php?anuncio_id=$produtoPesado", null, null],
            ['Perfil do vendedor', 'src/perfil_vendedor.php?vendedor_id=1', null, null],
        ],
        'Vendedor com 3 mil conversas (pior caso)' => [
            ['Painel', 'src/vendedor/dashboard.php', $vendedorPesado, null],
            ['Lista de conversas (página)', 'src/vendedor/chats.php', $vendedorPesado, null],
            ['Lista de conversas (carga via AJAX)', 'src/vendedor/carregar_conversas_ajax.php?aba=ativos', $vendedorPesado, $json],
            ['Verificação da lista, sem novidade', 'src/vendedor/atualizar_chats_ajax.php?aba=ativos&ultima_verificacao=' . $agora, $vendedorPesado, $json],
            ['Verificação da lista, com novidade', 'src/vendedor/atualizar_chats_ajax.php?aba=ativos&ultima_verificacao=' . ($agora - 3600), $vendedorPesado, $json],
            ['Conversa aberta (página)', "src/chat/chat.php?produto_id=$produtoPesado&conversa_id=$conversaPesada", $vendedorPesado, null],
            ['Conversa: verificação de mensagens', "src/chat/get_messages.php?conversa_id=$conversaPesada&ultimo_id=999999999&marcar_lidas=0", $vendedorPesado, $json],
            ['Notificações (página)', 'src/notificacoes.php', $vendedorPesado, null],
            ['Verificação de notificações', 'src/verificar_notificacoes.php', $vendedorPesado, $json],
        ],
        'Vendedor típico' => [
            ['Painel', 'src/vendedor/dashboard.php', $vendedorTipico, null],
            ['Verificação da lista, sem novidade', 'src/vendedor/atualizar_chats_ajax.php?aba=ativos&ultima_verificacao=' . $agora, $vendedorTipico, $json],
            ['Meus anúncios', 'src/vendedor/anuncios.php', $vendedorTipico, null],
        ],
        'Comprador com 800 conversas (pior caso)' => [
            ['Minhas conversas', 'src/comprador/meus_chats.php', $compradorPesado, null],
            ['Verificação da lista, sem novidade', 'src/comprador/atualizar_chats_ajax.php?aba=ativos&ultima_verificacao=' . $agora, $compradorPesado, $json],
            ['Verificação da lista, com novidade', 'src/comprador/atualizar_chats_ajax.php?aba=ativos&ultima_verificacao=' . ($agora - 3600), $compradorPesado, $json],
            ['Favoritos', 'src/comprador/favoritos.php', $compradorPesado, null],
        ],
        'Comprador típico' => [
            ['Minhas conversas', 'src/comprador/meus_chats.php', $compradorTipico, null],
            ['Verificação da lista, sem novidade', 'src/comprador/atualizar_chats_ajax.php?aba=ativos&ultima_verificacao=' . $agora, $compradorTipico, $json],
        ],
    ];

    $lentas = [];
    foreach ($casos as $grupo => $lista) {
        echo "\n$grupo\n";
        foreach ($lista as [$nome, $caminho, $sessaoId, $cab]) {
            [$mediana, $p95, $status, $bytes] = medir($porta, $caminho, $sessaoId, $vezes, $cab ?? ['Accept: text/html']);
            $marca = $status !== 200 ? '  ⚠ HTTP ' . $status : ($mediana > 300 ? '  ⚠ lenta' : '');
            printf("  %-42s %7.0f ms  (p95 %5.0f ms)  %6.1f KB%s\n", $nome, $mediana, $p95, $bytes / 1024, $marca);
            if ($status !== 200 || $mediana > 300) {
                $lentas[] = "$grupo / $nome: " . round($mediana) . " ms (HTTP $status) — $caminho";
            }
        }
    }
    echo "\n" . ($lentas ? "Acima de 300 ms ou com erro:\n  - " . implode("\n  - ", $lentas) . "\n" : "Nenhuma página acima de 300 ms.\n");
    $log = @file_get_contents($base . '/privado/logs/erros_site.log');
    if ($log) {
        preg_match_all('/PHP (Fatal error|Warning|Deprecated|Notice)[^\n]*/', $log, $m);
        $unicos = array_unique($m[0]);
        echo "\nAvisos do PHP durante o teste (" . count($unicos) . " diferentes):\n  " . implode("\n  ", array_slice($unicos, 0, 15)) . "\n";
    }
} catch (Throwable $e) {
    echo "\nERRO: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    exit(1);
} finally {
    if ($servidor) {
        proc_terminate($servidor);
    }
}
