<?php
// src/comprador/dashboard.php

require_once __DIR__ . '/../conexao.php'; 
require_once __DIR__ . '/../permissions.php'; 

// 1. VERIFICAÇÃO DE ACESSO E SEGURANÇA
if (!isset($_SESSION['usuario_tipo']) || $_SESSION['usuario_tipo'] !== 'comprador') {
    header("Location: ../login?erro=" . urlencode("Acesso restrito. Faça login como Comprador."));
    exit();
}

// Verificar se o usuário tem permissão para ver dashboard completo
$usuario_status = $_SESSION['usuario_status'] ?? 'pendente';
$is_pendente = ($usuario_status === 'pendente');

$usuario_nome = htmlspecialchars($_SESSION['usuario_nome'] ?? 'Comprador');
$usuario_id = $_SESSION['usuario_id'];

$database = new Database();
$conn = $database->getConnection();

//
$usuario_nome = htmlspecialchars($_SESSION['usuario_nome'] ?? 'Comprador');
$usuario_id = $_SESSION['usuario_id'];

$database = new Database();
$conn = $database->getConnection();

$dashboard_data = [
    'favoritos' => 0,
    'total_chats' => 0,
    'chats_nao_lidos' => 0,
    'procurando_nao_lidas' => 0
];

$comprador_id = null;

// 2. OBTENDO O ID DO COMPRADOR
try {
    $sql_comprador = "SELECT id FROM compradores WHERE usuario_id = :usuario_id";
    $stmt_comprador = $conn->prepare($sql_comprador);
    $stmt_comprador->bindParam(':usuario_id', $usuario_id, PDO::PARAM_INT);
    $stmt_comprador->execute();
    $resultado_comprador = $stmt_comprador->fetch(PDO::FETCH_ASSOC);

    if ($resultado_comprador) {
        $comprador_id = $resultado_comprador['id'];
    } else {
        error_log("Comprador não encontrado para usuario_id: " . ($_SESSION['usuario_id'] ?? 'desconhecido'));
   die("Ocorreu um erro ao carregar seu painel. Entre em contato com o suporte.");

    }
} catch (PDOException $e) {
    error_log("Erro ao buscar ID do comprador: " . $e->getMessage());
   die("Ocorreu um erro ao carregar seu painel. Tente novamente mais tarde.");
}

// 3. BUSCA DO TOTAL DE FAVORITOS
try {
    $sql_favoritos = "SELECT COUNT(id) AS total_favoritos FROM favoritos 
                      WHERE usuario_id = :usuario_id";
    
    $stmt_favoritos = $conn->prepare($sql_favoritos);
    $stmt_favoritos->bindParam(':usuario_id', $usuario_id, PDO::PARAM_INT);
    $stmt_favoritos->execute();
    $resultado_favoritos = $stmt_favoritos->fetch(PDO::FETCH_ASSOC);

    $dashboard_data['favoritos'] = $resultado_favoritos ? $resultado_favoritos['total_favoritos'] : 0;

} catch (PDOException $e) {
    error_log("Erro ao carregar total de favoritos: " . $e->getMessage());
    $dashboard_data['favoritos'] = 0;
}

// 4. BUSCAR TOTAL DE CHATS E MENSAGENS NÃO LIDAS
try {
    // Total de chats do comprador
    // Contar apenas conversas ativas que envolvam um vendedor (excluir apenas conversas com transportador)
    // Contar apenas conversas ativas que envolvam um vendedor (excluir conversas com transportador)
    $sql_chats = "SELECT COUNT(DISTINCT cc.id) as total_chats
                  FROM chat_conversas cc
                  WHERE cc.comprador_id = :usuario_id
                  AND cc.status = 'ativo'
                  AND cc.vendedor_id IS NOT NULL
                  AND cc.vendedor_id != 0
                  AND (cc.transportador_id IS NULL OR cc.transportador_id = 0)";
    
    $stmt_chats = $conn->prepare($sql_chats);
    $stmt_chats->bindParam(':usuario_id', $usuario_id, PDO::PARAM_INT);
    $stmt_chats->execute();
    $chats_result = $stmt_chats->fetch(PDO::FETCH_ASSOC);
    
    $dashboard_data['total_chats'] = $chats_result['total_chats'] ?? 0;
    
    // Chats com mensagens não lidas (contar apenas mensagens enviadas pelo vendedor)
    $sql_nao_lidos = "SELECT COUNT(DISTINCT cm.conversa_id) as chats_nao_lidos
                      FROM chat_mensagens cm
                      INNER JOIN chat_conversas cc ON cm.conversa_id = cc.id
                      WHERE cc.comprador_id = :usuario_id
                      AND cm.remetente_id = cc.vendedor_id
                      AND cm.lida = 0";
    
    $stmt_nao_lidos = $conn->prepare($sql_nao_lidos);
    $stmt_nao_lidos->bindParam(':usuario_id', $usuario_id, PDO::PARAM_INT);
    $stmt_nao_lidos->execute();
    $nao_lidos_result = $stmt_nao_lidos->fetch(PDO::FETCH_ASSOC);
    
    $dashboard_data['chats_nao_lidos'] = $nao_lidos_result['chats_nao_lidos'] ?? 0;
    
} catch (PDOException $e) {
    error_log("Erro ao carregar dados de chats: " . $e->getMessage());
    $dashboard_data['total_chats'] = 0;
    $dashboard_data['chats_nao_lidos'] = 0;
}

// 5. CONTAR NÃO-LIDAS ESPECÍFICAS DE CONVERSAS COM TRANSPORTADOR (para o card "Procurando transportador")
try {
    $sql_procurando = "SELECT COUNT(DISTINCT cm.conversa_id) as procurando_nao_lidas
                       FROM chat_mensagens cm
                       INNER JOIN chat_conversas cc ON cm.conversa_id = cc.id
                       WHERE cc.comprador_id = :usuario_id
                       AND cc.transportador_id IS NOT NULL
                       AND cc.transportador_id != 0
                       AND cm.remetente_id != :usuario_id
                       AND cm.lida = 0";

    $stmt_procurando = $conn->prepare($sql_procurando);
    $stmt_procurando->bindParam(':usuario_id', $usuario_id, PDO::PARAM_INT);
    $stmt_procurando->execute();
    $res_procurando = $stmt_procurando->fetch(PDO::FETCH_ASSOC);
    $dashboard_data['procurando_nao_lidas'] = $res_procurando['procurando_nao_lidas'] ?? 0;
} catch (PDOException $e) {
    error_log("Erro ao contar não-lidas procurando transportador: " . $e->getMessage());
    $dashboard_data['procurando_nao_lidas'] = 0;
}

// 6. LEMBRETE DE AVALIAÇÃO: vendedores de compras fechadas que o comprador ainda não avaliou.
// Aparece 3 dias depois do acordo (ou antes, se a entrega já foi marcada como entregue).
$avaliar_vendedores = [];
if (!$is_pendente) {
    try {
        $sql_avaliar = "SELECT p.vendedor_id AS vendedor_usuario_id,
                               COALESCE(NULLIF(v.nome_comercial, ''), u.nome) AS vendedor_nome,
                               SUBSTRING_INDEX(GROUP_CONCAT(pr.nome ORDER BY p.data_atualizacao DESC SEPARATOR '\n'), '\n', 1) AS produto_nome,
                               MAX(p.data_atualizacao) AS quando
                        FROM propostas p
                        JOIN usuarios u ON u.id = p.vendedor_id
                        LEFT JOIN vendedores v ON v.usuario_id = p.vendedor_id
                        LEFT JOIN produtos pr ON pr.id = p.produto_id
                        WHERE p.comprador_id = :usuario_id
                          AND p.status = 'aceita'
                          AND (p.status_entrega = 'entregue' OR p.data_atualizacao <= NOW() - INTERVAL 3 DAY)
                          AND NOT EXISTS (SELECT 1 FROM avaliacoes a
                                          WHERE a.tipo = 'vendedor' AND a.avaliador_usuario_id = :usuario_id2
                                            AND a.vendedor_id = p.vendedor_id)
                        GROUP BY p.vendedor_id, vendedor_nome
                        ORDER BY quando DESC
                        LIMIT 3";
        $stmt_avaliar = $conn->prepare($sql_avaliar);
        $stmt_avaliar->execute([':usuario_id' => $usuario_id, ':usuario_id2' => $usuario_id]);
        $avaliar_vendedores = $stmt_avaliar->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Erro ao buscar vendedores para avaliar: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard do Comprador</title>
    <link rel="stylesheet" href="../css/comprador/navbar.css">
    <link rel="stylesheet" href="../css/comprador/dashboard.css">
    <link rel="shortcut icon" href="../../img/logo-nova-128.png" type="image/x-icon">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:ital,wght@0,100..900;1,100..900&family=Zalando+Sans+SemiExpanded:ital,wght@0,200..900;1,200..900&display=swap" rel="stylesheet">
</head>
<body>
    <?php
    $active_nav = 'painel';
    require __DIR__ . '/includes/navbar.php';
    ?>
    <br>

    <div class="main-content">
        <section class="header">
            <h1>Olá, <?php echo $usuario_nome; /* já escapado no topo */ ?>!</h1>
            <?php if ($is_pendente): ?>
                <p class="subtitulo">(Cadastro aguardando aprovação)</p>
            <?php endif; ?>
        </section>

        <?php if ($is_pendente): ?>
            <div class="aviso-status">
                <i class="fas fa-info-circle"></i>
                <strong>Seu cadastro está aguardando aprovação.</strong>
                Enquanto isso, você pode visualizar anúncios, favoritar produtos e editar seus dados.
            </div>
        <?php endif; ?>

        <form class="busca-painel" action="../anuncios" method="get" role="search">
            <i class="fas fa-search" aria-hidden="true"></i>
            <input type="search" name="pesquisa" placeholder="Buscar produtos (ex.: laranja)" aria-label="Buscar produtos" maxlength="100">
            <button type="submit">Buscar</button>
        </form>

        <section class="info-cards">
            <?php if (!$is_pendente):
                $nao_lidas = (int) $dashboard_data['chats_nao_lidos'];
                $frete_nao_lidas = (int) $dashboard_data['procurando_nao_lidas'];
            ?>
                <a href="meus_chats<?php echo $nao_lidas > 0 ? '?filtro=nao-lidos' : ''; ?>" class="card">
                    <i class="fas fa-comments"></i>
                    <h3>Conversas</h3>
                    <p><?php echo (int) $dashboard_data['total_chats']; ?></p>
                    <?php if ($nao_lidas > 0): ?>
                        <span class="card-selo"><?php echo $nao_lidas . ($nao_lidas === 1 ? ' nova' : ' novas'); ?></span>
                    <?php endif; ?>
                </a>

                <a href="negociacoes" class="card">
                    <i class="fa-solid fa-bag-shopping"></i>
                    <h3>Compras</h3>
                    <p class="card-ver">Ver</p>
                </a>
            <?php endif; ?>

            <a href="favoritos" class="card">
                <i class="fas fa-heart"></i>
                <h3>Favoritos</h3>
                <p><?php echo (int) $dashboard_data['favoritos']; ?></p>
            </a>

            <?php if (!$is_pendente): ?>
                <a href="../procurando_transportador" class="card">
                    <i class="fa-solid fa-truck"></i>
                    <h3>Frete</h3>
                    <p class="card-ver">Ver</p>
                    <?php if ($frete_nao_lidas > 0): ?>
                        <span class="card-selo"><?php echo $frete_nao_lidas . ($frete_nao_lidas === 1 ? ' nova' : ' novas'); ?></span>
                    <?php endif; ?>
                </a>
            <?php endif; ?>
        </section>

        <?php if (!empty($avaliar_vendedores)): ?>
        <section class="painel-bloco" id="bloco-avaliar">
            <h2><i class="fas fa-star"></i> Como foi a sua compra?</h2>
            <p class="painel-bloco-sub">Sua avaliação ajuda outros compradores a escolher com quem negociar.</p>
            <?php foreach ($avaliar_vendedores as $av): ?>
                <div class="avaliar-item" data-vendedor="<?php echo (int) $av['vendedor_usuario_id']; ?>">
                    <div class="avaliar-texto">
                        <strong><?php echo htmlspecialchars((string) $av['vendedor_nome']); ?></strong>
                        <?php if (!empty($av['produto_nome'])): ?>
                            <span><?php echo htmlspecialchars((string) $av['produto_nome']); ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="avaliar-acoes">
                        <a href="../avaliar?tipo=vendedor&vendedor_id=<?php echo (int) $av['vendedor_usuario_id']; ?>" class="btn-avaliar-vendedor">Avaliar</a>
                        <button type="button" class="btn-agora-nao" aria-label="Agora não">Agora não</button>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>

        <section class="painel-bloco" id="bloco-vistos" hidden>
            <h2><i class="fas fa-clock-rotate-left"></i> Vistos recentemente</h2>
            <div class="vistos-lista" id="vistos-lista"></div>
        </section>
    </div>

    <script>
        // "Agora não" no lembrete de avaliação: some por 30 dias neste aparelho
        (function () {
            const bloco = document.getElementById('bloco-avaliar');
            if (!bloco) return;
            const chave = (id) => 'eoc_avaliar_depois_' + id;
            const agora = Date.now();
            bloco.querySelectorAll('.avaliar-item').forEach((item) => {
                const id = item.dataset.vendedor;
                try {
                    if (Number(localStorage.getItem(chave(id)) || 0) > agora) item.remove();
                } catch (e) {}
                const botao = item.querySelector('.btn-agora-nao');
                if (botao) botao.addEventListener('click', () => {
                    try { localStorage.setItem(chave(id), String(agora + 30 * 864e5)); } catch (e) {}
                    item.remove();
                    if (!bloco.querySelector('.avaliar-item')) bloco.remove();
                });
            });
            if (!bloco.querySelector('.avaliar-item')) bloco.remove();
        })();

        // "Vistos recentemente": anúncios guardados neste aparelho por visualizar_anuncio
        (function () {
            let lista = [];
            try { lista = JSON.parse(localStorage.getItem('eoc_vistos') || '[]'); } catch (e) {}
            if (!Array.isArray(lista)) return;
            lista = lista.filter(v => v && Number.isInteger(v.id) && v.id > 0).slice(0, 8);
            if (!lista.length) return;
            const caixa = document.getElementById('vistos-lista');
            const imgOk = (u) => typeof u === 'string' && /^\/(?!\/)/.test(u) ? u : '/img/placeholder.png';
            lista.forEach((v) => {
                const a = document.createElement('a');
                a.className = 'visto-card';
                a.href = '../visualizar_anuncio?anuncio_id=' + v.id;
                const img = document.createElement('img');
                img.src = imgOk(v.img);
                img.alt = '';
                img.loading = 'lazy';
                img.onerror = () => { img.onerror = null; img.src = '../../img/placeholder.png'; };
                const nome = document.createElement('strong');
                nome.textContent = String(v.nome || 'Anúncio');
                const preco = document.createElement('span');
                preco.textContent = String(v.preco || '');
                a.append(img, nome, preco);
                caixa.appendChild(a);
            });
            document.getElementById('bloco-vistos').hidden = false;
        })();
    </script>
</body>
</html>