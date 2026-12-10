<?php
// src/alertas.php — alertas de busca do usuário logado
// GET: lista os alertas. POST acao=salvar (vem do botão da página de anúncios, com os
// filtros da busca) ou acao=apagar (alerta_id). Os avisos chegam como notificação no
// site quando um anúncio novo combina (src/functions/busca_functions.php).
require_once 'conexao.php';
require_once __DIR__ . '/functions/busca_functions.php';

if (!isset($_SESSION['usuario_id'])) {
    header('Location: login');
    exit();
}
$usuario_id = (int) $_SESSION['usuario_id'];
$usuario_tipo = $_SESSION['usuario_tipo'] ?? '';
if (!in_array($usuario_tipo, ['comprador', 'vendedor', 'transportador'], true)) {
    header('Location: anuncios');
    exit();
}
$conn = (new Database())->getConnection();
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';
    $voltar = 'alertas';
    if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        flash('erro', 'Sua sessão foi atualizada. Tente de novo.');
    } else {
        try {
            if ($acao === 'salvar') {
                $filtros = buscaFiltros($_POST, buscaEnderecoUsuario($conn, $usuario_id));
                [$ok, $mensagem] = alertaSalvar($conn, $usuario_id, $filtros);
                flash($ok ? 'sucesso' : 'aviso', $mensagem);
                // Volta para a mesma busca
                $voltar = 'anuncios?' . http_build_query(buscaFiltrosParaSalvar($filtros));
            } elseif ($acao === 'apagar') {
                $apagou = alertaApagar($conn, $usuario_id, (int) ($_POST['alerta_id'] ?? 0));
                flash($apagou ? 'sucesso' : 'aviso', $apagou ? 'Alerta apagado.' : 'Esse alerta já não existe.');
            }
        } catch (PDOException $e) {
            error_log('alertas: ' . $e->getMessage());
            flash('erro', 'Não foi possível salvar agora. Tente de novo em instantes.');
        }
    }
    header('Location: ' . $voltar);
    exit();
}

$alertas = [];
try {
    $alertas = alertasDoUsuario($conn, $usuario_id);
} catch (PDOException $e) {
    error_log('alertas: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Meus alertas de busca - Encontre o Campo</title>
    <link rel="stylesheet" href="css/notificacoes.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="shortcut icon" href="../img/logo-nova-128.png" type="image/x-icon">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:ital,wght@0,100..900;1,100..900&family=Zalando+Sans+SemiExpanded:ital,wght@0,200..900;1,200..900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/navbar.css">
    <style>
        .alerta-acoes { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
        .alerta-acoes form { margin: 0; }
        .alerta-acoes button { background: none; border: 0; color: #c62828; cursor: pointer; font: inherit; padding: 0; }
        .alerta-dica { max-width: 800px; margin: 0 auto 16px; color: #555; text-align: center; }
    </style>
</head>
<body>
    <?php
    $active_nav = 'anuncios';
    require __DIR__ . '/includes/navbar.php';
    ?>

    <main class="notificacoes-container">
        <center>
            <div class="header">
                <h1>Meus alertas de busca</h1>
            </div>
        </center>
        <?= flashMostrar() ?>
        <p class="alerta-dica">
            Quando sair um anúncio novo que combine com um alerta, você recebe uma notificação aqui no site.
            Para criar um alerta, faça uma busca em <a href="anuncios">Anúncios</a> e clique em "Me avise de anúncios novos assim".
            Você pode ter até <?= ALERTAS_MAXIMO_POR_USUARIO ?> alertas.
        </p>

        <?php if (!$alertas): ?>
            <div class="empty-state">
                <i class="fas fa-bell" aria-hidden="true"></i>
                <h3>Nenhum alerta ainda</h3>
                <p>Procure o que você quer comprar, use os filtros e salve a busca: avisamos quando aparecer.</p>
                <p><a href="anuncios" class="btn-ler-todas">Ir para os anúncios</a></p>
            </div>
        <?php else: ?>
            <div class="notificacoes-list">
                <?php foreach ($alertas as $alerta): ?>
                    <?php $filtrosAlerta = json_decode((string) $alerta['filtros'], true) ?: []; ?>
                    <div class="notificacao-item">
                        <div class="notificacao-mensagem">
                            <i class="fas fa-bell" aria-hidden="true"></i> <?= htmlspecialchars($alerta['descricao']) ?>
                        </div>
                        <div class="notificacao-data">
                            Criado em <?= date('d/m/Y', strtotime($alerta['criado_em'])) ?>
                            · <?= $alerta['ultimo_aviso'] ? 'último aviso em ' . date('d/m/Y H:i', strtotime($alerta['ultimo_aviso'])) : 'nenhum anúncio novo ainda' ?>
                        </div>
                        <div class="notificacao-actions alerta-acoes">
                            <a href="anuncios?<?= htmlspecialchars(http_build_query($filtrosAlerta)) ?>">Ver anúncios</a>
                            <form method="POST" action="alertas" onsubmit="return confirm('Apagar este alerta?');">
                                <input type="hidden" name="acao" value="apagar">
                                <input type="hidden" name="alerta_id" value="<?= (int) $alerta['id'] ?>">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                <button type="submit"><i class="fas fa-trash" aria-hidden="true"></i> Apagar</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </main>
</body>
</html>
