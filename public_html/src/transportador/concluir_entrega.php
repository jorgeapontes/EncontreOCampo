<?php
// src/transportador/concluir_entrega.php
require_once __DIR__ . '/../permissions.php';
require_once __DIR__ . '/../conexao.php';
require_once __DIR__ . '/../../includes/send_notification.php';
require_once __DIR__ . '/../funcoes_notificacoes.php';

if (!isset($_SESSION['usuario_tipo']) || $_SESSION['usuario_tipo'] !== 'transportador') {
    header("Location: ../login?erro=" . urlencode("Acesso restrito. Faça login como Transportador."));
    exit();
}

$usuario_id = $_SESSION['usuario_id'];
$entrega_id = intval($_GET['id'] ?? 0);

$database = new Database();
$db = $database->getConnection();

// Buscar id do transportador
$sql = "SELECT id FROM transportadores WHERE usuario_id = :usuario_id";
$stmt = $db->prepare($sql);
$stmt->bindParam(':usuario_id', $usuario_id, PDO::PARAM_INT);
$stmt->execute();
$transportador = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$transportador) {
    die('Transportador não encontrado.');
}
$transportador_id = $transportador['id'];

// Verificar se entrega pertence ao transportador
$sql = "SELECT * FROM entregas WHERE id = :id AND transportador_id = :transportador_id AND status IN ('pendente','em_transporte')";
$stmt = $db->prepare($sql);
$stmt->bindParam(':id', $entrega_id, PDO::PARAM_INT);
$stmt->bindParam(':transportador_id', $transportador_id, PDO::PARAM_INT);
$stmt->execute();
$entrega = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$entrega) {
    header("Location: entregas?erro=" . urlencode("Entrega não encontrada ou já concluída."));
    exit();
}

// Resumo para o transportador conferir qual entrega está concluindo
$stmt_resumo = $db->prepare("SELECT p.nome AS produto_nome, c.nome_comercial AS comprador_nome
                             FROM produtos p LEFT JOIN compradores c ON c.usuario_id = :comprador
                             WHERE p.id = :produto LIMIT 1");
$stmt_resumo->execute([':comprador' => $entrega['comprador_id'], ':produto' => $entrega['produto_id']]);
$resumo = $stmt_resumo->fetch(PDO::FETCH_ASSOC) ?: [];

$erro = '';
$sucesso = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $foto = $_FILES['foto_comprovante'] ?? null;
    $assinatura_base64 = $_POST['assinatura_data'] ?? '';
    $extensoes_permitidas = ['jpg', 'jpeg', 'png', 'webp'];
    $mimes_permitidos = ['image/jpeg', 'image/png', 'image/webp'];

    if (!$foto || $foto['error'] !== UPLOAD_ERR_OK) {
        $erro = "A foto do comprovante é obrigatória.";
    } elseif (empty($assinatura_base64)) {
        $erro = "A assinatura do recebedor é obrigatória.";
    } else {
        $ext = strtolower(pathinfo($foto['name'], PATHINFO_EXTENSION));

        if (!in_array($ext, $extensoes_permitidas, true)) {
            $erro = "Formato da foto inválido. Envie uma imagem JPG, PNG ou WEBP.";
        } else {
            $info_imagem = @getimagesize($foto['tmp_name']);
            $mime_foto = $info_imagem['mime'] ?? '';

            if ($info_imagem === false || !in_array($mime_foto, $mimes_permitidos, true)) {
                $erro = "O arquivo enviado não é uma imagem válida.";
            }
        }
    }

    if (empty($erro)) {
        $assinatura_b64 = preg_replace('#^data:image/png;base64,#', '', (string)$assinatura_base64);
        $data_assinatura = base64_decode(str_replace(' ', '+', $assinatura_b64), true);
        $info_assinatura = ($data_assinatura !== false && strlen($data_assinatura) <= 2 * 1024 * 1024)
            ? @getimagesizefromstring($data_assinatura) : false;
        if (!$info_assinatura || ($info_assinatura['mime'] ?? '') !== 'image/png') {
            $erro = "Não foi possível ler a assinatura. Peça para assinar de novo.";
        }
    }

    if (empty($erro)) {
        try {
            // Foto e assinatura de quem recebeu ficam na pasta privada (LGPD), com nome
            // aleatório; quem pode ver abre pelo src/ver_comprovante.php
            if (!is_dir(PASTA_COMPROVANTES)) {
                @mkdir(PASTA_COMPROVANTES, 0750, true);
                @file_put_contents(PASTA_COMPROVANTES . '/.htaccess', "Require all denied\n");
            }
            $sufixo = $entrega_id . '_' . bin2hex(random_bytes(12));
            $nome_assinatura = 'assinatura_' . $sufixo . '.png';
            $caminho_assinatura = PASTA_COMPROVANTES . '/' . $nome_assinatura;

            // Foto guardada já reduzida em WebP (functions/imagem_functions.php)
            $caminho_foto = salvarImagemOtimizada($foto['tmp_name'], PASTA_COMPROVANTES . '/entrega_' . $sufixo);
            if ($caminho_foto && file_put_contents($caminho_assinatura, $data_assinatura) !== false) {
                $nome_foto = basename($caminho_foto);

                // 3. Atualizar Banco de Dados
                $sql_update = "UPDATE entregas 
                               SET status = 'entregue', 
                                   status_detalhado = 'finalizada',
                                   foto_comprovante = :foto, 
                                   assinatura_comprovante = :assinatura,
                                   data_entrega = NOW()
                               WHERE id = :id AND transportador_id = :transportador_id
                                 AND status IN ('pendente','em_transporte')";

                $stmt_up = $db->prepare($sql_update);
                $stmt_up->execute([
                    ':foto' => $nome_foto,
                    ':assinatura' => $nome_assinatura,
                    ':id' => $entrega_id,
                    ':transportador_id' => $transportador_id
                ]);
                if ($stmt_up->rowCount() === 0) {
                    @unlink($caminho_foto);
                    @unlink($caminho_assinatura);
                    header("Location: historico?sucesso=" . urlencode("Esta entrega já estava concluída."));
                    exit();
                }

                // O pedido de origem fica como entregue (comprador e vendedor veem em "Compras"/"Vendas")
                if (!empty($entrega['proposta_id'])) {
                    $db->prepare("UPDATE propostas SET status_entrega = 'entregue' WHERE ID = :pid")
                       ->execute([':pid' => $entrega['proposta_id']]);
                }

                // NOTIFICAÇÃO: Buscar informações para notificar comprador e vendedor
                $sql_info = "SELECT 
                    e.*,
                    p.nome as produto_nome,
                    c.usuario_id as comprador_usuario_id,
                    uc.email as comprador_email,
                    uc.nome as comprador_nome,
                    v.usuario_id as vendedor_usuario_id,
                    uv.email as vendedor_email,
                    uv.nome as vendedor_nome,
                    t.nome_comercial as transportador_nome
                FROM entregas e
                INNER JOIN produtos p ON e.produto_id = p.id
                LEFT JOIN compradores c ON e.comprador_id = c.usuario_id
                LEFT JOIN usuarios uc ON c.usuario_id = uc.id
                INNER JOIN vendedores v ON v.id = p.vendedor_id
                INNER JOIN usuarios uv ON v.usuario_id = uv.id
                INNER JOIN transportadores t ON e.transportador_id = t.id
                WHERE e.id = :id";
                
                $stmt_info = $db->prepare($sql_info);
                $stmt_info->bindParam(':id', $entrega_id, PDO::PARAM_INT);
                $stmt_info->execute();
                $info_entrega = $stmt_info->fetch(PDO::FETCH_ASSOC);

                if ($info_entrega) {
                    // Notificar COMPRADOR
                    if (!empty($info_entrega['comprador_email'])) {
                        $assunto_comprador = "✅ Entrega Concluída - Pedido #" . $entrega_id;
                        $conteudo_comprador = "Sua entrega do produto '{$info_entrega['produto_nome']}' foi concluída pelo transportador {$info_entrega['transportador_nome']}. A entrega foi registrada em " . date('d/m/Y H:i') . " com assinatura digital e foto do comprovante.";
                        
                        enviarEmailNotificacao(
                            $info_entrega['comprador_email'],
                            $info_entrega['comprador_nome'],
                            $assunto_comprador,
                            $conteudo_comprador
                        );
                    }

                    // Criar notificação na plataforma e enviar email pedindo avaliação
                    if (!empty($info_entrega['comprador_usuario_id'])) {
                        $url_avaliacao = "avaliar.php?tipo=produto&produto_id=" . urlencode($info_entrega['produto_id']) . "&entrega_id=" . urlencode($entrega_id);
                        criarNotificacao($info_entrega['comprador_usuario_id'], "Avalie seu produto: {$info_entrega['produto_nome']}", 'info', $url_avaliacao);

                        $assunto_avaliacao = "Avalie seu produto - Encontre o Campo";
                        $conteudo_avaliacao = "Olá {$info_entrega['comprador_nome']},\n\nSua entrega do produto '{$info_entrega['produto_nome']}' foi concluída. Agradecemos se puder avaliar sua experiência. Acesse: " . (isset($_SERVER['HTTP_HOST']) ? 'http://' . $_SERVER['HTTP_HOST'] . '/' : '') . $url_avaliacao;

                        enviarEmailNotificacao(
                            $info_entrega['comprador_email'],
                            $info_entrega['comprador_nome'],
                            $assunto_avaliacao,
                            $conteudo_avaliacao
                        );
                    }

                    // Notificar VENDEDOR
                    if (!empty($info_entrega['vendedor_email'])) {
                        $assunto_vendedor = "📦 Entrega Finalizada - Pedido #" . $entrega_id;
                        $conteudo_vendedor = "A entrega do seu produto '{$info_entrega['produto_nome']}' foi concluída pelo transportador {$info_entrega['transportador_nome']}. Pagamento será processado conforme combinado.";
                        
                        enviarEmailNotificacao(
                            $info_entrega['vendedor_email'],
                            $info_entrega['vendedor_nome'],
                            $assunto_vendedor,
                            $conteudo_vendedor
                        );
                    }
                }

                header("Location: historico?sucesso=" . urlencode("Entrega concluída com sucesso!"));
                exit();
            } else {
                $erro = "Erro ao salvar a foto no servidor.";
            }
        } catch (Exception $e) {
            error_log("concluir_entrega (entrega $entrega_id): " . $e->getMessage());
            $erro = "Não foi possível concluir a entrega agora. Tente de novo.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Concluir Entrega - Encontre o Campo</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="../css/transportador/concluir_entrega.css">
</head>
<body>

    <div class="container">
        <h2><i class="fas fa-check-circle"></i> Finalizar Entrega</h2>

        <div class="resumo-entrega">
            <strong>Entrega #<?php echo (int)$entrega['id']; ?></strong> &bull; <?php echo htmlspecialchars($resumo['produto_nome'] ?? 'Produto'); ?><br>
            <?php if (!empty($resumo['comprador_nome'])): ?>Para: <?php echo htmlspecialchars($resumo['comprador_nome']); ?><br><?php endif; ?>
            <?php echo htmlspecialchars($entrega['endereco_destino'] ?? ''); ?><br>
            Frete: R$ <?php echo number_format((float)$entrega['valor_frete'], 2, ',', '.'); ?>
        </div>

        <?php if ($erro): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($erro); ?></div>
        <?php endif; ?>

        <form action="" method="POST" enctype="multipart/form-data" id="form-concluir">
            
            <div class="form-group">
                <label for="foto_comprovante">1. Foto do Comprovante (Obrigatório)</label>
                <input type="file" name="foto_comprovante" id="foto_comprovante" accept="image/*" capture="environment" required>
                <div id="preview-container">
                    <img id="preview-image" src="" alt="Preview">
                </div>
            </div>

            <div class="form-group">
                <label>2. Assinatura do Recebedor (Na tela)</label>
                <div class="signature-wrapper">
                    <canvas id="signature-pad"></canvas>
                </div>
                <div class="signature-actions">
                    <button type="button" class="btn-clear" id="clear-signature">Limpar Assinatura</button>
                </div>
                <input type="hidden" name="assinatura_data" id="assinatura_data">
            </div>

            <button type="submit" class="btn-submit">
                <i class="fas fa-truck-loading"></i> CONCLUIR ENTREGA
            </button>
            
            <p class="form-footer">
                <a href="entregas" class="link-cancelar">Cancelar</a>
            </p>
        </form>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/signature_pad@4.0.0/dist/signature_pad.umd.min.js"></script>

    <script>
        // 1. Configuração da Assinatura
        const canvas = document.getElementById('signature-pad');
        const signaturePad = new SignaturePad(canvas, {
            backgroundColor: 'rgb(255, 255, 255)'
        });

        // Ajustar o tamanho do canvas só quando a LARGURA muda (girar o celular).
        // No celular, rolar a página muda a altura da janela; antes isso apagava a assinatura.
        let larguraCanvas = 0;
        function resizeCanvas() {
            if (canvas.offsetWidth === larguraCanvas) return;
            larguraCanvas = canvas.offsetWidth;
            const tracos = signaturePad.toData();
            const ratio = Math.max(window.devicePixelRatio || 1, 1);
            canvas.width = canvas.offsetWidth * ratio;
            canvas.height = canvas.offsetHeight * ratio;
            canvas.getContext("2d").scale(ratio, ratio);
            signaturePad.clear();
            if (tracos.length) signaturePad.fromData(tracos);
        }
        window.addEventListener('resize', resizeCanvas);
        resizeCanvas();

        // Botão Limpar
        document.getElementById('clear-signature').addEventListener('click', () => {
            signaturePad.clear();
        });

        // 2. Preview da Foto
        document.getElementById('foto_comprovante').addEventListener('change', function(e) {
            const previewContainer = document.getElementById('preview-container');
            const previewImage = document.getElementById('preview-image');
            const file = e.target.files[0];

            if (file) {
                const reader = new FileReader();
                reader.onload = function(evt) {
                    previewImage.src = evt.target.result;
                    previewContainer.style.display = 'block';
                }
                reader.readAsDataURL(file);
            }
        });

        // 3. Validação antes de enviar
        document.getElementById('form-concluir').addEventListener('submit', function(e) {
            if (signaturePad.isEmpty()) {
                e.preventDefault();
                alert("Por favor, peça ao recebedor para assinar.");
                return;
            }

            // Exporta a assinatura do canvas para o campo oculto em Base64
            const data = signaturePad.toDataURL('image/png');
            document.getElementById('assinatura_data').value = data;

            const botao = this.querySelector('.btn-submit');
            botao.disabled = true;
            botao.innerHTML = '<i class="fas fa-spinner fa-spin"></i> ENVIANDO...';
        });
    </script>
</body>
</html>