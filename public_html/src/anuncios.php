<?php
// src/anuncios.php
require_once 'conexao.php';

$is_logged_in = isset($_SESSION['usuario_id']);
$usuario_tipo = $_SESSION['usuario_tipo'] ?? null;
$usuario_id = $_SESSION['usuario_id'] ?? null;
$is_comprador = $usuario_tipo === 'comprador' || $usuario_tipo === 'vendedor';



// Conexão e busca dos anúncios
$database = new Database();
$conn = $database->getConnection();
$anuncios = [];

require_once __DIR__ . '/functions/busca_functions.php';

// Filtros (pesquisa, categoria, local, raio, preço, entrega): ver busca_functions.php
$erro_carregamento = false;
try {
    $endereco_comprador = $is_logged_in ? buscaEnderecoUsuario($conn, (int) $usuario_id) : null;
} catch (PDOException $e) {
    $endereco_comprador = null;
}
$filtros = buscaFiltros($_GET, $endereco_comprador);
$termo_pesquisa = $filtros['pesquisa'];
$filtro_categoria = $filtros['categoria'];
$filtro_estado = $filtros['estado'];
$ordenacao = in_array($_GET['ordenacao'] ?? '', ['recentes', 'preco_menor', 'preco_maior', 'nome', 'estoque'], true) ? $_GET['ordenacao'] : 'recentes';

// O status='ativo' e o limite do plano ficam no SQL base (buscaSqlBase)
try {
    [$where_conditions, $params] = buscaCondicoes($conn, $filtros);
} catch (PDOException $e) {
    error_log("anuncios (filtros): " . $e->getMessage());
    $erro_carregamento = true;
    [$where_conditions, $params] = [['1 = 0'], []];
}

// Se o usuário estiver logado como vendedor, não mostrar seus próprios anúncios
if ($is_logged_in && $usuario_tipo === 'vendedor') {
    $where_conditions[] = "v.usuario_id != :usuario_id";
    $params[':usuario_id'] = $usuario_id;
}

// Ordenação
$order_by = '';
switch ($ordenacao) {
    case 'preco_menor':
        $order_by = 'COALESCE(NULLIF(p.preco_desconto, 0), p.preco) ASC';
        break;
    case 'preco_maior':
        $order_by = 'COALESCE(NULLIF(p.preco_desconto, 0), p.preco) DESC';
        break;
    case 'nome':
        $order_by = 'p.nome ASC';
        break;
    case 'estoque':
        $order_by = 'p.estoque DESC';
        break;
    default:
        $order_by = 'p.data_criacao DESC'; // Mostra os mais recentes primeiro na listagem geral
        break;
}

// Categorias e Estados disponíveis para filtros
$categorias_disponiveis = BUSCA_CATEGORIAS;
$estados_disponiveis = BUSCA_ESTADOS;

// Paginação
$por_pagina = 24;
$pagina_atual = max(1, (int)($_GET['pagina'] ?? 1));
$total_anuncios = 0;
$total_paginas = 1;

try {
    /* LÓGICA PRINCIPAL DE FILTRO POR PLANO:
       1. Uma tabela derivada (lim) numera só os ids dos produtos ativos de cada
          vendedor com ROW_NUMBER() (rn), por ID ASC (os mais antigos: 1, 2, 3...).
       2. JOIN com produtos (p) traz o resto do anúncio, e com 'planos' (pl) o limite.
       3. No WHERE final: lim.rn <= pl.limite_total_anuncios (buscaSqlBase).
       Isso oculta automaticamente os anúncios mais novos que excedem o limite do plano atual.
    */
    $sql = buscaSqlBase("
                p.id, 
                p.nome AS produto, 
                p.preco, 
                p.preco_desconto,
                p.desconto_percentual,
                p.desconto_ativo,
                p.desconto_data_inicio,
                p.desconto_data_fim,
                p.estoque AS estoque_kg,
                p.estoque_unidades,
                p.modo_precificacao,
                p.embalagem_peso_kg,
                p.embalagem_unidades,
                p.unidade_medida,
                p.paletizado,
                p.descricao, 
                p.imagem_url, 
                p.categoria,
                p.data_criacao,
                v.nome_comercial AS nome_vendedor, 
                v.estado AS estado_vendedor,
                v.cidade AS cidade_vendedor,
                u.id AS vendedor_usuario_id,
                pl.limite_total_anuncios
            ");

    // Adiciona as condições extras (pesquisa, categoria, estado) se houverem
    if (!empty($where_conditions)) {
        $sql .= " AND " . implode(' AND ', $where_conditions);
    }

    // Total de resultados (para o contador e a paginação)
    $stmt_total = $conn->prepare("SELECT COUNT(*) FROM (" . $sql . ") resultado");
    foreach ($params as $key => $value) $stmt_total->bindValue($key, $value);
    $stmt_total->execute();
    $total_anuncios = (int)$stmt_total->fetchColumn();
    $total_paginas = max(1, (int)ceil($total_anuncios / $por_pagina));
    $pagina_atual = min($pagina_atual, $total_paginas);

    // p.id como desempate deixa a ordem estável entre as páginas
    // (sem ele, itens com o mesmo preço/nome podem repetir ou sumir ao paginar).
    $sql .= " ORDER BY " . $order_by . ", p.id DESC";
    $sql .= " LIMIT " . (int)$por_pagina . " OFFSET " . (int)(($pagina_atual - 1) * $por_pagina);

    $stmt = $conn->prepare($sql);
    foreach ($params as $key => $value) $stmt->bindValue($key, $value);
    $stmt->execute();
    $anuncios = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Nota dos vendedores: numa consulta só, e só para os anúncios desta página (como
    // coluna da consulta acima, era calculada para todos os anúncios antes do LIMIT)
    $notas = buscaNotasVendedores($conn, array_column($anuncios, 'vendedor_usuario_id'));
    foreach ($anuncios as &$item) {
        $nota = $notas[(int) $item['vendedor_usuario_id']] ?? null;
        $item['nota_vendedor'] = $nota['media'] ?? null;
        $item['avaliacoes_vendedor'] = $nota['total'] ?? 0;
    }
    unset($item);
} catch (PDOException $e) {
    // Detalhe técnico só no log; o visitante vê a mensagem amigável do template.
    error_log("anuncios: " . $e->getMessage());
    $erro_carregamento = true;
    $anuncios = [];
}

/** Parâmetros da busca atual (filtros válidos + ordenação), sem os de $remover. */
function parametrosBusca(array $filtros, string $ordenacao, array $remover = []): array {
    $parametros = buscaFiltrosParaSalvar($filtros);
    if ($ordenacao !== 'recentes') {
        $parametros['ordenacao'] = $ordenacao;
    }
    foreach ($remover as $chave) {
        unset($parametros[$chave]);
    }
    return $parametros;
}

/** Link para a listagem com a busca atual, menos os filtros de $remover. */
function linkBusca(array $filtros, string $ordenacao, array $remover = [], array $extra = []): string {
    $qs = http_build_query(array_merge(parametrosBusca($filtros, $ordenacao, $remover), $extra));
    return 'anuncios' . ($qs !== '' ? '?' . $qs : '');
}

/** Campos ocultos para um formulário manter os outros filtros. */
function camposOcultosBusca(array $filtros, string $ordenacao, array $remover = []): string {
    $html = '';
    foreach (parametrosBusca($filtros, $ordenacao, $remover) as $chave => $valor) {
        if (is_float($valor)) {
            $valor = number_format($valor, 2, '.', '');
        }
        $html .= '<input type="hidden" name="' . htmlspecialchars($chave) . '" value="' . htmlspecialchars((string) $valor) . '">';
    }
    return $html;
}

/** Etiquetas dos filtros ativos: [texto, filtros que o "x" remove]. */
function etiquetasFiltros(array $f): array {
    $etiquetas = [];
    if ($f['pesquisa'] !== '') $etiquetas[] = ['"' . $f['pesquisa'] . '"', ['pesquisa']];
    if ($f['categoria'] !== '') $etiquetas[] = [$f['categoria'], ['categoria']];
    if ($f['entrega_estado'] !== '') {
        $etiquetas[] = ['Entrega em ' . ($f['entrega_cidade'] !== '' ? $f['entrega_cidade'] . '/' : '') . $f['entrega_estado'], ['entrega', 'estado', 'cidade', 'raio']];
    } elseif ($f['cidade'] !== '') {
        $etiquetas[] = [($f['raio'] ? "Até {$f['raio']} km de " : '') . $f['cidade'] . '/' . $f['estado'], ['cidade', 'raio']];
        $etiquetas[] = [$f['estado'], ['estado', 'cidade', 'raio']];
    } elseif ($f['estado'] !== '') {
        $etiquetas[] = [$f['estado'], ['estado']];
    }
    if ($f['preco_min'] !== null || $f['preco_max'] !== null) {
        $real = fn ($v) => 'R$ ' . number_format($v, 2, ',', '.');
        $texto = $f['preco_min'] !== null && $f['preco_max'] !== null ? $real($f['preco_min']) . ' a ' . $real($f['preco_max'])
               : ($f['preco_min'] !== null ? 'A partir de ' . $real($f['preco_min']) : 'Até ' . $real($f['preco_max']));
        $etiquetas[] = [$texto, ['preco_min', 'preco_max']];
    }
    return $etiquetas;
}

/** Link para outra página da listagem, mantendo pesquisa, filtros e ordenação. */
function linkPaginaAnuncios($pagina) {
    global $filtros, $ordenacao;
    return linkBusca($filtros, $ordenacao, [], $pagina > 1 ? ['pagina' => $pagina] : []);
}

// Alertas de busca: qualquer usuário logado que compra (não admin/master)
$pode_criar_alerta = $is_logged_in && in_array($usuario_tipo, ['comprador', 'vendedor', 'transportador'], true);
$csrf_alertas = '';
if ($pode_criar_alerta) {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    $csrf_alertas = $_SESSION['csrf_token'];
}

// Ajusta campos de exibição para compatibilidade com o template
foreach ($anuncios as &$a) {
    $modo = $a['modo_precificacao'] ?? 'por_quilo';
    
    // Define a quantidade disponível visual
    if (in_array($modo, ['por_unidade', 'caixa_unidades', 'saco_unidades'])) {
        $a['quantidade_disponivel'] = $a['estoque_unidades'] ?? 0;
    } else {
        $a['quantidade_disponivel'] = $a['estoque_kg'] ?? 0;
    }

    // Define unidade de medida para exibição
    switch ($modo) {
        case 'por_unidade':
            $a['unidade_medida_exib'] = 'unidade';
            break;
        case 'por_quilo':
            $a['unidade_medida_exib'] = 'kg';
            break;
        case 'caixa_unidades':
            $emb_u = $a['embalagem_unidades'] ? intval($a['embalagem_unidades']) : '';
            $a['unidade_medida_exib'] = 'caixa' . ($emb_u ? " ({$emb_u} unid)" : '');
            break;
        case 'caixa_quilos':
            $emb_k = $a['embalagem_peso_kg'] ? $a['embalagem_peso_kg'] : '';
            $a['unidade_medida_exib'] = 'caixa' . ($emb_k ? " ({$emb_k} kg)" : '');
            break;
        case 'saco_unidades':
            $emb_u = $a['embalagem_unidades'] ? intval($a['embalagem_unidades']) : '';
            $a['unidade_medida_exib'] = 'saco' . ($emb_u ? " ({$emb_u} unid)" : '');
            break;
        case 'saco_quilos':
            $emb_k = $a['embalagem_peso_kg'] ? $a['embalagem_peso_kg'] : '';
            $a['unidade_medida_exib'] = 'saco' . ($emb_k ? " ({$emb_k} kg)" : '');
            break;
        default:
            $a['unidade_medida_exib'] = $a['unidade_medida'] ?? 'kg';
    }
    $a['unidade_medida'] = $a['unidade_medida_exib'];
}
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php
    require_once __DIR__ . '/includes/seo.php';
    // Canônica: categoria, estado e página são conteúdo distinto e indexável;
    // pesquisa e ordenação só reorganizam o mesmo conteúdo (e o robots.txt as bloqueia).
    $seo_query = array_filter([
        'categoria' => in_array($filtro_categoria, $categorias_disponiveis, true) ? $filtro_categoria : null,
        'estado'    => in_array($filtro_estado, $estados_disponiveis, true) ? $filtro_estado : null,
        'pagina'    => $pagina_atual > 1 ? $pagina_atual : null,
    ]);
    $seo_titulo = 'Anúncios'
        . (isset($seo_query['categoria']) ? ' de ' . $seo_query['categoria'] : ' de frutas e produtos do campo')
        . (isset($seo_query['estado']) ? ' em ' . $seo_query['estado'] : '')
        . ($pagina_atual > 1 ? ' - Página ' . $pagina_atual : '')
        . ' | Encontre o Campo';
    seoHead([
        'title'       => $seo_titulo,
        'description' => 'Compre '
            . (isset($seo_query['categoria']) ? mb_strtolower($seo_query['categoria'], 'UTF-8') : 'frutas e produtos agrícolas')
            . ' direto do produtor'
            . (isset($seo_query['estado']) ? ' em ' . $seo_query['estado'] : ', com vendedores de todo o Brasil')
            . '. Envie sua proposta e negocie preço, quantidade e entrega sem intermediários.',
        'path'        => '/anuncios' . ($seo_query ? '?' . http_build_query($seo_query) : ''),
    ]);
    ?>
    <link rel="stylesheet" href="css/anuncios.css">
    <link rel="shortcut icon" href="../img/logo-nova-128.png" type="image/x-icon">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:ital,wght@0,100..900;1,100..900&family=Zalando+Sans+SemiExpanded:ital,wght@0,200..900;1,200..900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/navbar.css">
    <link rel="stylesheet" href="css/footer.css">
</head>
<body>
    <?php $active_nav = 'anuncios'; require __DIR__ . '/includes/navbar.php'; ?>

    <main class="main-content">
        <section class="header">
            <center>
                <h1>
                    <?php if (!empty($termo_pesquisa)): ?>
                        Resultados para "<?php echo htmlspecialchars($termo_pesquisa); ?>"
                    <?php elseif (!empty($filtro_estado)): ?>
                        Anúncios do estado <?php echo htmlspecialchars($filtro_estado); ?>
                    <?php elseif (!empty($filtro_categoria)): ?>
                        Anúncios de <?php echo htmlspecialchars($filtro_categoria); ?>
                    <?php else: ?>
                        Anúncios Ativos
                    <?php endif; ?>
                </h1>
                <p>
                    <?php if (buscaTemFiltro($filtros)): ?>
                        <?php echo $total_anuncios; ?> anúncio(s) encontrado(s) · <?php echo htmlspecialchars(buscaDescricao($filtros)); ?>
                    <?php else: ?>
                        Explore as ofertas dos nossos vendedores
                    <?php endif; ?>
                </p>
            </center>
        </section>

        <?= flashMostrar() ?>

        <div class="search-filters-area">
            <div class="search-container">
                <form action="anuncios" method="GET" class="search-form">
                    <?= camposOcultosBusca($filtros, $ordenacao, ['pesquisa']) ?>
                    <div class="search-box">
                        <input type="text" 
                               name="pesquisa" 
                               placeholder="Pesquisar produtos, vendedores..." 
                               value="<?php echo htmlspecialchars($termo_pesquisa); ?>"
                               class="search-input">
                        <?php if (!empty($termo_pesquisa)): ?>
                            <a href="anuncios" class="btn-clear-search">
                                <i class="fas fa-times"></i>
                            </a>
                        <?php endif; ?>
                        <button type="submit" class="search-btn">
                            <i class="fas fa-search"></i>
                        </button>
                    </div>
                </form>
            </div>

            <div class="filtros-simples">
                <div class="filtros-botoes">
                    <div class="dropdown">
                        <button class="filtro-btn" type="button">
                            <i class="fas fa-filter"></i>
                            Categoria
                            <?php if (!empty($filtro_categoria)): ?>
                                <span class="filtro-ativo-indicator"></span>
                            <?php endif; ?>
                        </button>
                        <div class="dropdown-content filtro-dropdown">
                            <form method="GET" action="anuncios" class="filtro-form">
                                <?= camposOcultosBusca($filtros, $ordenacao, ['categoria']) ?>
                                <div class="filtro-header">
                                    <span><i class="fas fa-apple-alt"></i> Categorias</span>
                                    <?php if (!empty($filtro_categoria)): ?>
                                        <a href="<?= htmlspecialchars(linkBusca($filtros, $ordenacao, ['categoria'])) ?>" class="remove-filtro">Limpar</a>
                                    <?php endif; ?>
                                </div>
                                <div class="categorias-list">
                                    <?php foreach ($categorias_disponiveis as $cat): ?>
                                        <label class="filtro-option">
                                            <input type="radio" name="categoria" value="<?= htmlspecialchars($cat) ?>"
                                                <?= ($filtro_categoria === $cat) ? 'checked' : '' ?> onchange="this.form.submit()">
                                            <span><?= htmlspecialchars($cat) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="dropdown">
                        <button class="filtro-btn" type="button">
                            <i class="fas fa-map-marker-alt"></i>
                            Localização
                            <?php if (!empty($filtro_estado) || $filtros['entrega_estado'] !== ''): ?>
                                <span class="filtro-ativo-indicator"></span>
                            <?php endif; ?>
                        </button>
                        <div class="dropdown-content localizacao-dropdown">
                            <form method="GET" action="anuncios" class="filtro-form filtro-local">
                                <?= camposOcultosBusca($filtros, $ordenacao, ['estado', 'cidade', 'raio', 'entrega']) ?>
                                <div class="filtro-header">
                                    <span><i class="fas fa-map"></i> Onde</span>
                                    <?php if (!empty($filtro_estado) || $filtros['entrega']): ?>
                                        <a href="<?= htmlspecialchars(linkBusca($filtros, $ordenacao, ['estado', 'cidade', 'raio', 'entrega'])) ?>" class="remove-filtro">Limpar</a>
                                    <?php endif; ?>
                                </div>
                                <div class="filtro-campos">
                                    <label for="filtroEstado">Estado</label>
                                    <select name="estado" id="filtroEstado">
                                        <option value="">Todos</option>
                                        <?php foreach ($estados_disponiveis as $est): ?>
                                            <option value="<?= $est ?>" <?= $filtro_estado === $est ? 'selected' : '' ?>><?= $est ?></option>
                                        <?php endforeach; ?>
                                    </select>

                                    <label for="filtroCidade">Cidade <small>(opcional)</small></label>
                                    <input type="text" name="cidade" id="filtroCidade" list="listaCidades" maxlength="100" autocomplete="off"
                                           value="<?= htmlspecialchars($filtros['cidade']) ?>" placeholder="Digite a cidade">
                                    <datalist id="listaCidades"></datalist>

                                    <label for="filtroRaio">Distância</label>
                                    <select name="raio" id="filtroRaio">
                                        <option value="">Só a cidade</option>
                                        <?php foreach (BUSCA_RAIOS as $km): ?>
                                            <option value="<?= $km ?>" <?= $filtros['raio'] === $km ? 'selected' : '' ?>>Até <?= $km ?> km</option>
                                        <?php endforeach; ?>
                                    </select>

                                    <label class="filtro-checkbox">
                                        <input type="checkbox" name="entrega" value="1" <?= $filtros['entrega'] ? 'checked' : '' ?>>
                                        <span>Só vendedores que <strong>entregam</strong> nesse local<?= ($endereco_comprador['estado'] ?? '') !== '' ? ' (sem estado escolhido, usa o seu endereço)' : '' ?></span>
                                    </label>
                                    <p class="filtro-dica">Sem essa opção, a busca mostra os vendedores que ficam nesse local.</p>
                                    <button type="submit" class="btn-aplicar-filtro">Aplicar</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="dropdown">
                        <button class="filtro-btn" type="button">
                            <i class="fas fa-tag"></i>
                            Preço
                            <?php if ($filtros['preco_min'] !== null || $filtros['preco_max'] !== null): ?>
                                <span class="filtro-ativo-indicator"></span>
                            <?php endif; ?>
                        </button>
                        <div class="dropdown-content preco-dropdown">
                            <form method="GET" action="anuncios" class="filtro-form">
                                <?= camposOcultosBusca($filtros, $ordenacao, ['preco_min', 'preco_max']) ?>
                                <div class="filtro-header">
                                    <span><i class="fas fa-tag"></i> Preço (R$)</span>
                                    <?php if ($filtros['preco_min'] !== null || $filtros['preco_max'] !== null): ?>
                                        <a href="<?= htmlspecialchars(linkBusca($filtros, $ordenacao, ['preco_min', 'preco_max'])) ?>" class="remove-filtro">Limpar</a>
                                    <?php endif; ?>
                                </div>
                                <div class="filtro-campos filtro-preco">
                                    <div>
                                        <label for="precoMin">Mínimo</label>
                                        <input type="text" inputmode="decimal" name="preco_min" id="precoMin" placeholder="0,00"
                                               value="<?= $filtros['preco_min'] !== null ? number_format($filtros['preco_min'], 2, ',', '') : '' ?>">
                                    </div>
                                    <div>
                                        <label for="precoMax">Máximo</label>
                                        <input type="text" inputmode="decimal" name="preco_max" id="precoMax" placeholder="sem limite"
                                               value="<?= $filtros['preco_max'] !== null ? number_format($filtros['preco_max'], 2, ',', '') : '' ?>">
                                    </div>
                                    <p class="filtro-dica">Preço por unidade de venda (kg, caixa ou unidade), já com desconto.</p>
                                    <button type="submit" class="btn-aplicar-filtro">Aplicar</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="dropdown">
                        <button class="filtro-btn" type="button">
                            <i class="fas fa-sort"></i>
                            Ordenar
                        </button>
                        <div class="dropdown-content">
                            <form method="GET" action="anuncios">
                                <?= camposOcultosBusca($filtros, $ordenacao, ['ordenacao']) ?>
                                <div class="ordenacao-options">
                                    <label class="ordenacao-option">
                                        <input type="radio" name="ordenacao" value="recentes" <?= ($ordenacao === 'recentes') ? 'checked' : '' ?> onchange="this.form.submit()">
                                        <span>Mais recentes</span>
                                    </label>
                                    <label class="ordenacao-option">
                                        <input type="radio" name="ordenacao" value="preco_menor" <?= ($ordenacao === 'preco_menor') ? 'checked' : '' ?> onchange="this.form.submit()">
                                        <span>Menor preço</span>
                                    </label>
                                    <label class="ordenacao-option">
                                        <input type="radio" name="ordenacao" value="preco_maior" <?= ($ordenacao === 'preco_maior') ? 'checked' : '' ?> onchange="this.form.submit()">
                                        <span>Maior preço</span>
                                    </label>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <?php if (buscaTemFiltro($filtros)): ?>
                    <div class="filtros-ativos">
                        <?php foreach (etiquetasFiltros($filtros) as [$rotulo, $remover]): ?>
                            <span class="filtro-ativo-tag">
                                <?= htmlspecialchars($rotulo) ?>
                                <a href="<?= htmlspecialchars(linkBusca($filtros, $ordenacao, $remover)) ?>" aria-label="Remover filtro <?= htmlspecialchars($rotulo) ?>"><i class="fas fa-times" aria-hidden="true"></i></a>
                            </span>
                        <?php endforeach; ?>
                        <a href="anuncios" class="limpar-todos">Limpar tudo</a>

                        <?php if ($pode_criar_alerta): ?>
                            <form method="POST" action="alertas" class="form-criar-alerta">
                                <input type="hidden" name="acao" value="salvar">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_alertas) ?>">
                                <?= camposOcultosBusca($filtros, $ordenacao, ['ordenacao']) ?>
                                <button type="submit" class="btn-criar-alerta"><i class="fas fa-bell" aria-hidden="true"></i> Me avise de anúncios novos assim</button>
                            </form>
                        <?php elseif (!$is_logged_in): ?>
                            <a href="login" class="btn-criar-alerta"><i class="fas fa-bell" aria-hidden="true"></i> Entre para ser avisado de anúncios novos assim</a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php if ($pode_criar_alerta): ?>
                    <p class="link-meus-alertas"><a href="alertas"><i class="fas fa-bell" aria-hidden="true"></i> Meus alertas de busca</a></p>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($erro_carregamento): ?>
            <div class="empty-state">
                <div class="empty-search">
                    <i class="fas fa-exclamation-triangle fa-3x"></i>
                    <h3>Não foi possível carregar os anúncios</h3>
                    <p>Tente novamente em instantes ou <a href="anuncios">recarregue a página</a>.</p>
                </div>
            </div>
        <?php elseif (empty($anuncios)): ?>
            <div class="empty-state">
                <div class="empty-search">
                    <?php if (buscaTemFiltro($filtros)): ?>
                        <i class="fas fa-search fa-3x" aria-hidden="true"></i>
                        <h3>Nenhum anúncio com esses filtros agora</h3>
                        <p>Experimente:</p>
                        <ul class="sugestoes-vazio">
                            <?php foreach (etiquetasFiltros($filtros) as [$rotulo, $remover]): ?>
                                <li><a href="<?= htmlspecialchars(linkBusca($filtros, $ordenacao, $remover)) ?>">tirar o filtro "<?= htmlspecialchars($rotulo) ?>"</a></li>
                            <?php endforeach; ?>
                            <?php if ($filtros['cidade'] !== '' && $filtros['raio'] < 200 && !$filtros['entrega']): ?>
                                <li><a href="<?= htmlspecialchars(linkBusca($filtros, $ordenacao, ['raio'], ['raio' => $filtros['raio'] ? min(200, $filtros['raio'] * 2) : 50])) ?>">procurar mais longe (até <?= $filtros['raio'] ? min(200, $filtros['raio'] * 2) : 50 ?> km)</a></li>
                            <?php endif; ?>
                            <li><a href="anuncios">ver todos os anúncios</a></li>
                        </ul>
                        <?php if ($pode_criar_alerta): ?>
                            <form method="POST" action="alertas" class="form-criar-alerta">
                                <input type="hidden" name="acao" value="salvar">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_alertas) ?>">
                                <?= camposOcultosBusca($filtros, $ordenacao, ['ordenacao']) ?>
                                <button type="submit" class="btn-criar-alerta"><i class="fas fa-bell" aria-hidden="true"></i> Me avise quando aparecer um anúncio assim</button>
                            </form>
                        <?php elseif (!$is_logged_in): ?>
                            <p><a href="login" class="btn-criar-alerta"><i class="fas fa-bell" aria-hidden="true"></i> Entre para ser avisado quando aparecer</a></p>
                        <?php endif; ?>
                    <?php else: ?>
                        <i class="fas fa-seedling fa-3x" aria-hidden="true"></i>
                        <h3>Ainda não há anúncios publicados</h3>
                        <p>Os produtores estão chegando à plataforma. Volte em breve<?= $pode_criar_alerta ? ' ou ative um alerta numa busca' : '' ?>.</p>
                        <?php if (!$is_logged_in): ?>
                            <p>É produtor? <a href="../index#contato">Cadastre-se e publique o primeiro anúncio</a>.</p>
                        <?php elseif ($usuario_tipo === 'vendedor'): ?>
                            <p><a href="vendedor/anuncio_novo">Publicar um anúncio</a></p>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php else: ?>
            <div class="anuncios-grid">
                <?php foreach ($anuncios as $anuncio): 
                    $tem_desconto = false;
                    $preco_final = $anuncio['preco'];
                    $percentual_off = 0;
                    if ($anuncio['desconto_ativo'] == 1) {
                        $agora = date('Y-m-d H:i:s');
                        if ((!$anuncio['desconto_data_inicio'] || $agora >= $anuncio['desconto_data_inicio']) && 
                            (!$anuncio['desconto_data_fim'] || $agora <= $anuncio['desconto_data_fim'])) {
                            if ($anuncio['preco_desconto'] > 0 && $anuncio['preco_desconto'] < $anuncio['preco']) {
                                $tem_desconto = true;
                                $preco_final = $anuncio['preco_desconto'];
                                $percentual_off = intval($anuncio['desconto_percentual']);
                            }
                        }
                    }
                ?>
                <div class="anuncio-card <?= $tem_desconto ? 'card-desconto' : '' ?>" data-url="visualizar_anuncio?anuncio_id=<?= (int)$anuncio['id'] ?>">
                    <div class="card-image">
                        <span class="categoria-badge"><?= htmlspecialchars((string) $anuncio['categoria']) ?></span>
                        <?php if ($tem_desconto): ?><div class="badge-desconto">-<?= $percentual_off ?>%</div><?php endif; ?>
                        <?php 
                            $imagePath = $anuncio['imagem_url'] ? htmlspecialchars($anuncio['imagem_url']) : '../img/placeholder.png';
                            if (strpos($imagePath, '../') === 0) $imagePath = substr($imagePath, 3);
                            if ($anuncio['imagem_url'] && !file_exists($imagePath)) $imagePath = '../img/placeholder.png';
                            $imagePath = urlMiniatura($imagePath, __DIR__); // cópia pequena, se existir
                        ?>
                        <img src="<?= $imagePath ?>" alt="<?= htmlspecialchars($anuncio['produto']) ?>" loading="lazy" decoding="async" onerror="this.src='../img/placeholder.png'">
                    </div>
                    <div class="card-content">
                        <div class="card-header">
                            <h3><?= htmlspecialchars($anuncio['produto']) ?></h3>
                            <div class="card-subheader">
                                <span class="vendedor"><i class="fas fa-store"></i> <?= htmlspecialchars((string) $anuncio['nome_vendedor']) ?> <?= notaVendedorHtml($anuncio['nota_vendedor'] ?? null, $anuncio['avaliacoes_vendedor'] ?? 0) ?></span>
                                <span><i class="fas fa-map-marker-alt"></i> <?= htmlspecialchars(trim(($anuncio['cidade_vendedor'] ? $anuncio['cidade_vendedor'] . '/' : '') . $anuncio['estado_vendedor'], '/')) ?></span>
                            </div>
                        </div>
                        <div class="card-body">
                            <div class="price-container">
                                <?php if ($tem_desconto): ?>
                                    <div class="preco-original">R$ <?= number_format($anuncio['preco'], 2, ',', '.') ?></div>
                                    <div class="price price-desconto">
                                        R$ <?= number_format($preco_final, 2, ',', '.') ?><span>/<?= htmlspecialchars($anuncio['unidade_medida']) ?></span>
                                    </div>
                                    <div class="economia-info">Economia de R$ <?= number_format($anuncio['preco'] - $preco_final, 2, ',', '.') ?></div>
                                <?php else: ?>
                                    <p class="price">R$ <?= number_format($anuncio['preco'], 2, ',', '.') ?><span>/<?= htmlspecialchars($anuncio['unidade_medida']) ?></span></p>
                                <?php endif; ?>
                            </div>
                            <p class="estoque"><i class="fas fa-box"></i> <?= htmlspecialchars($anuncio['quantidade_disponivel']) ?> disponíveis</p>
                        </div>
                        <div class="card-actions">
                            <?php if ($is_logged_in): ?>
                                <?php if ($usuario_tipo === 'comprador' || $usuario_tipo === 'vendedor'): ?>
                                    <a href="visualizar_anuncio?anuncio_id=<?= $anuncio['id'] ?>" class="btn btn-primary">
                                        <i class="fas fa-handshake"></i> Comprar
                                    </a>
                                <?php else: ?>
                                    <button class="btn btn-primary" disabled>Apenas Compradores</button>
                                <?php endif; ?>
                            <?php else: ?>
                                <a href="visualizar_anuncio?anuncio_id=<?= $anuncio['id'] ?>" class="btn btn-primary">
                                    <i class="fas fa-eye"></i> Ver Detalhes
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <?php if ($total_paginas > 1):
                // Mostra a primeira, a última e até 2 páginas de cada lado da atual.
                $paginas_visiveis = array_unique(array_merge(
                    [1, $total_paginas],
                    range(max(1, $pagina_atual - 2), min($total_paginas, $pagina_atual + 2))
                ));
                sort($paginas_visiveis);
            ?>
            <nav class="paginacao" aria-label="Paginação dos anúncios">
                <?php if ($pagina_atual > 1): ?>
                    <a href="<?= htmlspecialchars(linkPaginaAnuncios($pagina_atual - 1)) ?>" class="paginacao-item" rel="prev" aria-label="Página anterior"><i class="fas fa-chevron-left"></i></a>
                <?php endif; ?>

                <?php $anterior = 0; foreach ($paginas_visiveis as $p): ?>
                    <?php if ($p - $anterior > 1): ?><span class="paginacao-reticencias">…</span><?php endif; ?>
                    <?php if ($p == $pagina_atual): ?>
                        <span class="paginacao-item ativo" aria-current="page"><?= $p ?></span>
                    <?php else: ?>
                        <a href="<?= htmlspecialchars(linkPaginaAnuncios($p)) ?>" class="paginacao-item"><?= $p ?></a>
                    <?php endif; ?>
                <?php $anterior = $p; endforeach; ?>

                <?php if ($pagina_atual < $total_paginas): ?>
                    <a href="<?= htmlspecialchars(linkPaginaAnuncios($pagina_atual + 1)) ?>" class="paginacao-item" rel="next" aria-label="Próxima página"><i class="fas fa-chevron-right"></i></a>
                <?php endif; ?>
            </nav>
            <?php endif; ?>
        <?php endif; ?>
    </main>

    <!-- Popup para Vendedores -->
    <?php if ($is_logged_in && $usuario_tipo === 'vendedor'): ?>
    <div id="vendedor-popup" class="vendedor-popup">
        <div class="popup-content">
            <button class="popup-close">&times;</button>
            <p><strong>Atenção, Vendedor!</strong></p>
            <p>Para acessar seus chats, acesse seu painel de controle.</p>
            <div class="popup-progress-bar">
                <div class="progress-fill"></div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div id="loginModal" class="modal">
        <div class="modal-content">
            <span class="modal-close">&times;</span>
            <h3>Acesso Negociador</h3>
            <p>Faça login para continuar.</p>
            <form action="login" method="POST">
                <div class="form-group"><label>Email</label><input type="email" name="email" required></div>
                <div class="form-group"><label>Senha</label><input type="password" name="password" required></div>
                <button type="submit" class="btn btn-primary">Entrar</button>
            </form>
        </div>
    </div>

    <?php require __DIR__ . '/includes/footer.php'; ?>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        // Dropdown Logic
        document.querySelectorAll('.filtro-btn').forEach(button => {
            button.addEventListener('click', function(e) {
                e.stopPropagation();
                const dropdown = this.nextElementSibling;
                document.querySelectorAll('.dropdown-content').forEach(d => { if (d !== dropdown) d.classList.remove('show'); });
                dropdown.classList.toggle('show');
            });
        });
        window.onclick = function(e) {
            if (!e.target.matches('.filtro-btn') && !e.target.closest('.dropdown-content')) {
                document.querySelectorAll('.dropdown-content').forEach(d => d.classList.remove('show'));
            }
            if (e.target == document.getElementById('loginModal')) document.getElementById('loginModal').style.display = "none";
        }
        document.querySelector('.modal-close').onclick = () => document.getElementById('loginModal').style.display = "none";
        document.querySelectorAll('.open-login-modal').forEach(b => b.onclick = () => document.getElementById('loginModal').style.display = "block");

        // Filtro de local: sugestões de cidade do estado escolhido (lista do IBGE já usada na logística)
        const selectEstado = document.getElementById('filtroEstado');
        const campoCidade = document.getElementById('filtroCidade');
        const listaCidades = document.getElementById('listaCidades');
        let cidadesPorEstado = null;
        function atualizarCidades() {
            const uf = selectEstado.value;
            campoCidade.disabled = !uf;
            document.getElementById('filtroRaio').disabled = !uf;
            listaCidades.innerHTML = '';
            if (!uf) return;
            const preencher = () => {
                (cidadesPorEstado[uf] || []).forEach(nome => {
                    const opcao = document.createElement('option');
                    opcao.value = nome;
                    listaCidades.appendChild(opcao);
                });
            };
            if (cidadesPorEstado) return preencher();
            fetch('vendedor/cidades_data.json')
                .then(r => r.ok ? r.json() : {})
                .then(dados => { cidadesPorEstado = dados || {}; preencher(); })
                .catch(() => { cidadesPorEstado = {}; });
        }
        if (selectEstado && campoCidade) {
            selectEstado.addEventListener('change', () => { campoCidade.value = ''; atualizarCidades(); });
            atualizarCidades();
        }

        // Cards clicáveis
        document.querySelectorAll('.anuncio-card').forEach(card => {
            card.addEventListener('click', function(e) {
                // Se clicou no botão, deixa o navegador tratar normalmente
                if (e.target.closest('.btn') || e.target.closest('button')) {
                    return;
                }
                const url = this.getAttribute('data-url');
                if (url) {
                    window.location.href = url;
                }
            });
        });
        
        // Popup para Vendedores
        const vendedorPopup = document.getElementById('vendedor-popup');
        if (vendedorPopup) {
            // Verifica se o popup já foi mostrado
            const popupKey = 'vendedor_popup_shown';
            const popupShown = localStorage.getItem(popupKey);
            
            if (popupShown) {
                // Se já foi mostrado, remove o elemento
                vendedorPopup.remove();
            } else {
                // Marca como mostrado no localStorage
                localStorage.setItem(popupKey, 'true');
                
                const popupClose = vendedorPopup.querySelector('.popup-close');
                
                // Fecha o popup ao clicar no X
                popupClose.addEventListener('click', function() {
                    vendedorPopup.classList.add('hide');
                    setTimeout(() => vendedorPopup.remove(), 300);
                });
                
                // Remove o popup automaticamente após 7.5 segundos
                setTimeout(() => {
                    if (vendedorPopup.parentNode) {
                        vendedorPopup.classList.add('hide');
                        setTimeout(() => vendedorPopup.remove(), 250);
                    }
                }, 7500);
            }
        }

        // Toast de aviso para vendedores (após login)
        const toastVendedor = document.getElementById('toast-aviso-vendedor');
        if (toastVendedor) {
            // Fechar automaticamente após 7 segundos
            setTimeout(() => {
                fecharToastVendedor();
            }, 7000);
        }
    });

    // Função para fechar o toast de vendedor
    function fecharToastVendedor() {
        const toastVendedor = document.getElementById('toast-aviso-vendedor');
        if (toastVendedor) {
            toastVendedor.classList.add('hide');
            setTimeout(() => {
                toastVendedor.style.display = 'none';
            }, 300);
        }
    }
    </script>
</body>
</html>