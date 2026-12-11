<?php
require_once __DIR__ . '/../permissions.php';
require_once __DIR__ . '/../conexao.php';

if (!isset($_SESSION['usuario_tipo']) || $_SESSION['usuario_tipo'] !== 'transportador') {
    header("Location: ../login?erro=" . urlencode("Acesso restrito. Faça login como Transportador."));
    exit();
}

$usuario_id = $_SESSION['usuario_id'];
$database = new Database();
$db = $database->getConnection();

// Buscar o id do transportador pelo usuario_id
$transportador_id = null;
try {
    $sql_transportador = "SELECT id FROM transportadores WHERE usuario_id = :usuario_id";
    $stmt_transportador = $db->prepare($sql_transportador);
    $stmt_transportador->bindParam(':usuario_id', $usuario_id, PDO::PARAM_INT);
    $stmt_transportador->execute();
    $row = $stmt_transportador->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $transportador_id = $row['id'];
    }
} catch (PDOException $e) {
    error_log("Erro ao buscar id do transportador: " . $e->getMessage());
}

$id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$entrega = null;
if ($id > 0 && $transportador_id) {
        $sql = "SELECT e.*, p.nome AS produto_nome,
                       v.nome_comercial AS vendedor_nome, v.usuario_id AS vendedor_usuario_id, v.telefone1 AS vendedor_telefone,
                       v.cep AS vendedor_cep, v.rua AS vendedor_rua, v.numero AS vendedor_numero, v.cidade AS vendedor_cidade, v.estado AS vendedor_estado,
                       c.nome_comercial AS comprador_nome, c.usuario_id AS comprador_usuario_id, c.telefone1 AS comprador_telefone,
                       uc.nome AS comprador_nome_usuario, uv.nome AS vendedor_nome_usuario,
                       prop.data_entrega_estimada, prop.quantidade_proposta
                FROM entregas e
                INNER JOIN produtos p ON e.produto_id = p.id
                INNER JOIN vendedores v ON v.id = COALESCE(e.vendedor_id, p.vendedor_id)
                LEFT JOIN usuarios uv ON uv.id = v.usuario_id
                LEFT JOIN compradores c ON e.comprador_id = c.usuario_id
                LEFT JOIN usuarios uc ON uc.id = c.usuario_id
                LEFT JOIN propostas prop ON prop.ID = e.proposta_id
                WHERE e.id = :id AND e.transportador_id = :transportador_id LIMIT 1";
    $stmt = $db->prepare($sql);
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->bindParam(':transportador_id', $transportador_id, PDO::PARAM_INT);
    $stmt->execute();
    $entrega = $stmt->fetch(PDO::FETCH_ASSOC);
}

// Telefone em link: tel: para ligar e wa.me para o WhatsApp (DDI 55 quando falta)
function linksTelefone(?string $telefone): ?array {
    $digitos = preg_replace('/\D/', '', (string)$telefone);
    if (strlen($digitos) < 10) return null;
    $whats = (strlen($digitos) <= 11) ? '55' . $digitos : $digitos;
    return ['tel' => 'tel:+' . $whats, 'whats' => 'https://wa.me/' . $whats];
}
$rotulos_status = ['pendente' => 'Aguardando coleta', 'em_transporte' => 'Em transporte', 'entregue' => 'Entregue', 'cancelada' => 'Cancelada'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Detalhes da Entrega</title>
    <link rel="stylesheet" href="../css/transportador/navbar.css">
    <link rel="stylesheet" href="../css/transportador/dashboard.css">
    <link rel="stylesheet" href="../css/transportador/entrega_detalhes.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="shortcut icon" href="../../img/logo-nova-128.png" type="image/x-icon">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;600;700&family=Zalando+Sans+SemiExpanded:wght@600;700&display=swap" rel="stylesheet">
</head>
<body>
    <?php $active_nav = 'entregas'; require __DIR__ . '/includes/navbar.php'; ?>
    <?php echo flashMostrar(); ?>
    <main class="main-content">
        <?php if ($entrega): ?>
        <section class="entrega-detalhes">
            <div class="entrega-detalhes-wrap">
                <div class="entrega-detalhes-col">
                    <div class="entrega-info entrega-info-destacada">
                <div class="entrega-info-header">
                    <h2>Entrega #<?php echo $entrega['id']; ?></h2>
                        <span class="status <?php echo htmlspecialchars($entrega['status']); ?>"><?php echo htmlspecialchars($rotulos_status[$entrega['status']] ?? ucfirst($entrega['status'])); ?></span>
                    </div>
                <div class="entrega-info-grid">
                        <?php
                            // preparar variáveis reutilizáveis
                            $produto_link = '../visualizar_anuncio?anuncio_id=' . intval($entrega['produto_id']);
                            $origem_full = '';
                            if (!empty(trim($entrega['endereco_origem'] ?? ''))) {
                                $origem_full = $entrega['endereco_origem'];
                            } else {
                                $origem_full = (trim($entrega['vendedor_rua'] ?? '') !== '' ? ($entrega['vendedor_rua'] . ', ') : '')
                                    . ($entrega['vendedor_numero'] ?? '')
                                    . (isset($entrega['vendedor_cidade']) ? ' - ' . $entrega['vendedor_cidade'] : '')
                                    . (isset($entrega['vendedor_estado']) ? '/' . $entrega['vendedor_estado'] : '')
                                    . (!empty($entrega['vendedor_cep'] ?? '') ? ' - CEP: ' . $entrega['vendedor_cep'] : '');
                            }
                            $destino_full = $entrega['endereco_destino'] ?? '';
                            // Data combinada com o comprador (no pedido). Entregas antigas, sem o pedido ligado, ficam sem data.
                            $data_limite = $entrega['data_entrega_estimada'] ?? null;
                            $em_aberto = in_array($entrega['status'], ['pendente', 'em_transporte'], true);
                            // Telefones só enquanto a entrega está em aberto (LGPD: só o necessário)
                            $tel_comprador = $em_aberto ? linksTelefone($entrega['comprador_telefone'] ?? null) : null;
                            $tel_vendedor = $em_aberto ? linksTelefone($entrega['vendedor_telefone'] ?? null) : null;
                        ?>

                        <!-- Primeira linha: Comprador e Vendedor -->
                        <div class="entrega-info-item"><span class="label">Comprador:</span> <span>
                            <?php if (!empty($entrega['comprador_usuario_id'])): ?>
                                <a href="../verperfil?usuario_id=<?php echo intval($entrega['comprador_usuario_id']); ?>"><?php echo htmlspecialchars($entrega['comprador_nome'] ?? '—'); ?></a>
                            <?php else: echo htmlspecialchars($entrega['comprador_nome'] ?? '—'); endif; ?>
                        </span></div>
                        <div class="entrega-info-item"><span class="label">Vendedor:</span> <span>
                            <?php if (!empty($entrega['vendedor_usuario_id'])): ?>
                                <a href="../verperfil?usuario_id=<?php echo intval($entrega['vendedor_usuario_id']); ?>"><?php echo htmlspecialchars($entrega['vendedor_nome']); ?></a>
                            <?php else: echo htmlspecialchars($entrega['vendedor_nome']); endif; ?>
                        </span></div>

                        <!-- Segunda linha: Valor do frete e Data Limite -->
                        <div class="entrega-info-item"><span class="label">Valor do Frete:</span> <span>R$ <?php echo number_format($entrega['valor_frete'], 2, ',', '.'); ?></span></div>
                        <div class="entrega-info-item"><span class="label">Data Limite de Entrega:</span> <span><?php echo $data_limite ? date('d/m/Y', strtotime($data_limite)) : '—'; ?></span></div>

                        <!-- Terceira linha: Endereços -->
                        <div class="entrega-info-item full-row"><span class="label">Coleta:</span> <span><?php echo htmlspecialchars($origem_full ?: '—'); ?></span></div>
                        <div class="entrega-info-item full-row"><span class="label">Destino:</span> <span><?php echo htmlspecialchars($destino_full ?: '—'); ?></span></div>

                        <!-- Última linha: Produto clicável (ocupar largura) -->
                        <div class="entrega-info-item full-row"><span class="label">Produto:</span> <span><a href="<?php echo $produto_link; ?>"><?php echo htmlspecialchars($entrega['produto_nome']); ?></a><?php if (!empty($entrega['quantidade_proposta'])): ?> &bull; Quantidade: <?php echo (int)$entrega['quantidade_proposta']; ?><?php endif; ?></span></div>
                </div>
                    <?php
                        $origem = $origem_full;
                        $destino = $entrega['endereco_destino'] ?? '';
                        $google_maps_url = 'https://www.google.com/maps/dir/?api=1&origin=' . urlencode($origem) . '&destination=' . urlencode($destino) . '&travelmode=driving';
                    ?>
                    <?php foreach ([['Comprador', $entrega['comprador_nome'] ?: ($entrega['comprador_nome_usuario'] ?? ''), $tel_comprador], ['Vendedor', $entrega['vendedor_nome'] ?: ($entrega['vendedor_nome_usuario'] ?? ''), $tel_vendedor]] as [$papel, $nome_contato, $tel]): ?>
                        <?php if ($tel): ?>
                        <div class="contato-linha">
                            <span class="contato-nome"><?php echo $papel; ?>: <strong><?php echo htmlspecialchars($nome_contato); ?></strong></span>
                            <div class="contato-botoes">
                                <a href="<?php echo htmlspecialchars($tel['tel']); ?>" class="contato-btn ligar"><i class="fas fa-phone"></i> Ligar</a>
                                <a href="<?php echo htmlspecialchars($tel['whats']); ?>" class="contato-btn whats" target="_blank" rel="noopener"><i class="fab fa-whatsapp"></i> WhatsApp</a>
                            </div>
                        </div>
                        <?php endif; ?>
                    <?php endforeach; ?>

                    <div class="entrega-info-actions">
                        <?php if ($entrega['status'] === 'pendente'): ?>
                            <form method="POST" action="coletar_entrega" class="form-acao">
                                <input type="hidden" name="entrega_id" value="<?php echo (int)$entrega['id']; ?>">
                                <input type="hidden" name="voltar" value="detalhes">
                                <button type="submit" class="cta-button btn-coletar"><i class="fas fa-box"></i> Coletei a carga</button>
                            </form>
                        <?php elseif ($entrega['status'] === 'em_transporte'): ?>
                            <a href="concluir_entrega?id=<?php echo (int)$entrega['id']; ?>" class="cta-button btn-concluir"><i class="fas fa-check"></i> Concluir entrega</a>
                        <?php endif; ?>
                        <a href="<?php echo htmlspecialchars($google_maps_url); ?>" class="cta-button" target="_blank" rel="noopener"><i class="fas fa-route"></i> Ver rota</a>
                        <a href="entregas" class="cta-button btn-voltar"><i class="fas fa-arrow-left"></i> Voltar</a>
                    </div>
                    </div>
                </div>
            </div>
        </section>
        <?php else: ?>
        <section class="entrega-detalhes">
            <div class="entrega-info">
                <p>Entrega não encontrada ou você não tem permissão para visualizá-la.</p>
                <button type="button" class="btn-voltar" onclick="window.history.back()"><i class="fas fa-arrow-left"></i> Voltar</button>
            </div>
        </section>
        <?php endif; ?>
    </main>
</body>
</html>
