<?php
// src/transportador/coletar_entrega.php
// "Coletei a carga": a entrega passa para "Em transporte" e o comprador é avisado
// (notificação no site e mensagem no chat do frete). Só por POST (CSRF do site todo).
require_once __DIR__ . '/../conexao.php';
require_once __DIR__ . '/../funcoes_notificacoes.php';

if (!isset($_SESSION['usuario_tipo']) || $_SESSION['usuario_tipo'] !== 'transportador') {
    header("Location: ../login?erro=" . urlencode("Acesso restrito. Faça login como Transportador."));
    exit();
}

$voltar = ($_POST['voltar'] ?? '') === 'detalhes' ? 'detalhes' : 'entregas';
$entrega_id = (int)($_POST['entrega_id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $entrega_id <= 0) {
    header('Location: entregas');
    exit();
}
$destino = $voltar === 'detalhes' ? "entrega_detalhes?id=$entrega_id" : 'entregas';

$usuario_id = (int)$_SESSION['usuario_id'];
$db = (new Database())->getConnection();

try {
    $db->beginTransaction();
    $stmt = $db->prepare("SELECT e.id, e.proposta_id, e.comprador_id, p.nome AS produto_nome
                          FROM entregas e
                          INNER JOIN transportadores t ON t.id = e.transportador_id
                          INNER JOIN produtos p ON p.id = e.produto_id
                          WHERE e.id = :id AND t.usuario_id = :uid AND e.status = 'pendente'
                          FOR UPDATE");
    $stmt->execute([':id' => $entrega_id, ':uid' => $usuario_id]);
    $entrega = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$entrega) {
        $db->rollBack();
        flash('erro', 'Esta entrega não está aguardando coleta.');
        header("Location: $destino");
        exit();
    }

    $db->prepare("UPDATE entregas SET status = 'em_transporte', status_detalhado = 'em_transporte',
                         data_inicio_transporte = NOW() WHERE id = :id")
       ->execute([':id' => $entrega_id]);

    if (!empty($entrega['proposta_id'])) {
        $db->prepare("UPDATE propostas SET status_entrega = 'transporte' WHERE ID = :pid")
           ->execute([':pid' => $entrega['proposta_id']]);

        // Aviso no chat do frete com o comprador
        $st_c = $db->prepare("SELECT id FROM chat_conversas WHERE proposta_id = :pid AND transportador_id = :uid LIMIT 1");
        $st_c->execute([':pid' => $entrega['proposta_id'], ':uid' => $usuario_id]);
        $conversa_id = $st_c->fetchColumn();
        if ($conversa_id) {
            $msg = '🚚 Carga coletada. A entrega está a caminho.';
            $db->prepare("INSERT INTO chat_mensagens (conversa_id, remetente_id, mensagem, tipo, dados_json)
                          VALUES (:cid, :rid, :msg, 'texto', '{\"sistema\":true}')")
               ->execute([':cid' => $conversa_id, ':rid' => $usuario_id, ':msg' => $msg]);
            $db->prepare("UPDATE chat_conversas SET ultima_mensagem = :msg, ultima_mensagem_data = NOW() WHERE id = :cid")
               ->execute([':msg' => $msg, ':cid' => $conversa_id]);
        }
    }
    $db->commit();
} catch (Exception $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log("coletar_entrega (entrega $entrega_id): " . $e->getMessage());
    flash('erro', 'Não foi possível registrar a coleta agora. Tente de novo.');
    header("Location: $destino");
    exit();
}

if (!empty($entrega['comprador_id'])) {
    criarNotificacao((int)$entrega['comprador_id'], "Sua compra de {$entrega['produto_nome']} foi coletada e está a caminho.", 'info', 'src/comprador/negociacoes');
}

flash('sucesso', 'Coleta registrada. O comprador foi avisado.');
header("Location: $destino");
exit();
