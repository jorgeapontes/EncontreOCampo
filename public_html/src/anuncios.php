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

// Parâmetros de filtro e ordenação
$termo_pesquisa = $_GET['pesquisa'] ?? '';
$filtro_categoria = $_GET['categoria'] ?? '';
$filtro_estado = $_GET['estado'] ?? '';
$ordenacao = $_GET['ordenacao'] ?? 'recentes';

// Inicializamos o array de condições
// O status='ativo' será tratado dentro da subquery para gerar o ranking correto
$where_conditions = [];
$params = [];

// Filtro por pesquisa
if (!empty(trim($termo_pesquisa))) {
    $termo_pesquisa = trim($termo_pesquisa);
    // Nota: p.nome refere-se à tabela derivada 'p' definida no SQL abaixo
    $where_conditions[] = "(p.nome LIKE :pesquisa OR p.descricao LIKE :pesquisa OR u.nome LIKE :pesquisa)";
    $params[':pesquisa'] = '%' . $termo_pesquisa . '%';
}

// Filtro por categoria
if (!empty($filtro_categoria)) {
    $where_conditions[] = "p.categoria = :categoria";
    $params[':categoria'] = $filtro_categoria;
}

// Filtro por estado
if (!empty($filtro_estado)) {
    $where_conditions[] = "v.estado = :estado";
    $params[':estado'] = $filtro_estado;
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
$categorias_disponiveis = [
    'Frutas Cítricas', 'Frutas Tropicais', 'Frutas de Caroço',
    'Frutas Vermelhas', 'Frutas Secas', 'Frutas Exóticas',
];

$estados_disponiveis = [
    'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 
    'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 
    'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'
];

// Paginação
$por_pagina = 24;
$pagina_atual = max(1, (int)($_GET['pagina'] ?? 1));
$total_anuncios = 0;
$total_paginas = 1;
$erro_carregamento = false;

try {
    /* LÓGICA PRINCIPAL DE FILTRO POR PLANO:
       1. Criamos uma tabela derivada (p) que seleciona todos os produtos ativos.
       2. Usamos ROW_NUMBER() para numerar os anúncios de cada vendedor (rn), 
          ordenando por ID ASC (os mais antigos recebem números menores: 1, 2, 3...).
       3. Fazemos JOIN com a tabela 'planos' (pl).
       4. No WHERE final, filtramos: p.rn <= pl.limite_total_anuncios.
       Isso oculta automaticamente os anúncios mais novos que excedem o limite do plano atual.
    */
    $sql = "SELECT 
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
                u.id AS vendedor_usuario_id,
                pl.limite_total_anuncios
            FROM (
                SELECT 
                    produtos.*,
                    ROW_NUMBER() OVER (PARTITION BY vendedor_id ORDER BY id ASC) as rn
                FROM produtos 
                WHERE status = 'ativo'
            ) p
            JOIN vendedores v ON p.vendedor_id = v.id 
            JOIN planos pl ON v.plano_id = pl.id
            JOIN usuarios u ON v.usuario_id = u.id 
            WHERE p.rn <= pl.limite_total_anuncios";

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
} catch (PDOException $e) {
    // Detalhe técnico só no log; o visitante vê a mensagem amigável do template.
    error_log("anuncios: " . $e->getMessage());
    $erro_carregamento = true;
    $anuncios = [];
}

/** Link para outra página da listagem, mantendo pesquisa, filtros e ordenação. */
function linkPaginaAnuncios($pagina) {
    $query = array_merge($_GET, ['pagina' => $pagina > 1 ? $pagina : null]);
    $qs = http_build_query($query);
    return 'anuncios' . ($qs !== '' ? '?' . $qs : '');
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
                    <?php if (!empty($termo_pesquisa)): ?>
                        <?php echo $total_anuncios; ?> anúncio(s) encontrado(s)
                    <?php else: ?>
                        Explore as ofertas dos nossos vendedores
                    <?php endif; ?>
                </p>
            </center>
        </section>

        <div class="search-filters-area">
            <div class="search-container">
                <form action="anuncios" method="GET" class="search-form">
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
                        <button class="filtro-btn">
                            <i class="fas fa-filter"></i>
                            Filtrar
                            <?php if (!empty($filtro_categoria)): ?>
                                <span class="filtro-ativo-indicator"></span>
                            <?php endif; ?>
                        </button>
                        <div class="dropdown-content filtro-dropdown">
                            <form method="GET" action="anuncios" class="filtro-form">
                                <?php if (!empty($termo_pesquisa)): ?> <input type="hidden" name="pesquisa" value="<?= htmlspecialchars($termo_pesquisa) ?>"> <?php endif; ?>
                                <?php if (!empty($filtro_estado)): ?> <input type="hidden" name="estado" value="<?= htmlspecialchars($filtro_estado) ?>"> <?php endif; ?>
                                <input type="hidden" name="ordenacao" value="<?= htmlspecialchars($ordenacao) ?>">
                                
                                <div class="filtro-header">
                                    <span><i class="fas fa-apple-alt"></i> Categorias</span>
                                    <?php if (!empty($filtro_categoria)): ?>
                                        <a href="anuncios?<?= http_build_query(array_merge($_GET, ['categoria' => null])) ?>" class="remove-filtro">Limpar</a>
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
                        <button class="filtro-btn">
                            <i class="fas fa-map-marker-alt"></i>
                            Localização
                            <?php if (!empty($filtro_estado)): ?>
                                <span class="filtro-ativo-indicator"></span>
                            <?php endif; ?>
                        </button>
                        <div class="dropdown-content localizacao-dropdown">
                            <form method="GET" action="anuncios" class="filtro-form">
                                <?php if (!empty($termo_pesquisa)): ?> <input type="hidden" name="pesquisa" value="<?= htmlspecialchars($termo_pesquisa) ?>"> <?php endif; ?>
                                <?php if (!empty($filtro_categoria)): ?> <input type="hidden" name="categoria" value="<?= htmlspecialchars($filtro_categoria) ?>"> <?php endif; ?>
                                <input type="hidden" name="ordenacao" value="<?= htmlspecialchars($ordenacao) ?>">
                                
                                <div class="filtro-header">
                                    <span><i class="fas fa-map"></i> Estados</span>
                                    <?php if (!empty($filtro_estado)): ?>
                                        <a href="anuncios?<?= http_build_query(array_merge($_GET, ['estado' => null])) ?>" class="remove-filtro">Limpar</a>
                                    <?php endif; ?>
                                </div>
                                <div class="estados-grid">
                                    <?php foreach ($estados_disponiveis as $est): ?>
                                        <label class="estado-option">
                                            <input type="radio" name="estado" value="<?= htmlspecialchars($est) ?>" 
                                                <?= ($filtro_estado === $est) ? 'checked' : '' ?> onchange="this.form.submit()">
                                            <span class="estado-sigla"><?= htmlspecialchars($est) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="dropdown">
                        <button class="filtro-btn">
                            <i class="fas fa-sort"></i>
                            Ordenar
                        </button>
                        <div class="dropdown-content">
                            <form method="GET" action="anuncios">
                                <?php foreach($_GET as $key => $val): if($key != 'ordenacao') echo "<input type='hidden' name='$key' value='$val'>"; endforeach; ?>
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

                <?php if (!empty($filtro_categoria) || !empty($filtro_estado)): ?>
                    <div class="filtros-ativos">
                        <?php if (!empty($filtro_categoria)): ?>
                            <span class="filtro-ativo-tag">
                                <?= htmlspecialchars($filtro_categoria) ?>
                                <a href="anuncios?<?= http_build_query(array_merge($_GET, ['categoria' => null])) ?>"><i class="fas fa-times"></i></a>
                            </span>
                        <?php endif; ?>
                        
                        <?php if (!empty($filtro_estado)): ?>
                            <span class="filtro-ativo-tag">
                                <?= htmlspecialchars($filtro_estado) ?>
                                <a href="anuncios?<?= http_build_query(array_merge($_GET, ['estado' => null])) ?>"><i class="fas fa-times"></i></a>
                            </span>
                        <?php endif; ?>
                        
                        <a href="anuncios" class="limpar-todos">Limpar tudo</a>
                    </div>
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
                    <i class="fas fa-search fa-3x"></i>
                    <h3>Nenhum resultado encontrado</h3>
                    <p>Tente outros filtros ou <a href="anuncios">veja todos os anúncios</a></p>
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
                        <span class="categoria-badge"><?= htmlspecialchars($anuncio['categoria']) ?></span>
                        <?php if ($tem_desconto): ?><div class="badge-desconto">-<?= $percentual_off ?>%</div><?php endif; ?>
                        <?php 
                            $imagePath = $anuncio['imagem_url'] ? htmlspecialchars($anuncio['imagem_url']) : '../img/placeholder.png';
                            if (strpos($imagePath, '../') === 0) $imagePath = substr($imagePath, 3);
                            if ($anuncio['imagem_url'] && !file_exists($imagePath)) $imagePath = '../img/placeholder.png';
                        ?>
                        <img src="<?= $imagePath ?>" alt="<?= htmlspecialchars($anuncio['produto']) ?>" loading="lazy" decoding="async" onerror="this.src='../img/placeholder.png'">
                    </div>
                    <div class="card-content">
                        <div class="card-header">
                            <h3><?= htmlspecialchars($anuncio['produto']) ?></h3>
                            <div class="card-subheader">
                                <span class="vendedor"><i class="fas fa-store"></i> <?= htmlspecialchars($anuncio['nome_vendedor']) ?></span>
                                <span><i class="fas fa-map-marker-alt"></i> <?= htmlspecialchars($anuncio['estado_vendedor']) ?></span>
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