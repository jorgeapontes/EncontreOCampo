<?php
require_once __DIR__ . '/../conexao.php';
require_once __DIR__ . '/../chat/chat_config.php';

header('Content-Type: application/json');

// Permitir envio de proposta apenas quando o usuário for transportador
if (!isset($_SESSION['usuario_id']) || $_SESSION['usuario_tipo'] !== 'transportador') {
    echo json_encode(['success' => false, 'error' => 'Acesso restrito - Apenas transportadores podem enviar propostas']);
    exit();
}
chatExigirCsrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Método inválido']);
    exit();
}

// Erro que pode ser mostrado ao usuário como está
class AvisoProposta extends Exception {}

$conversa_id = isset($_POST['conversa_id']) ? (int)$_POST['conversa_id'] : 0;
$valor = isset($_POST['valor']) ? round((float)str_replace(',', '.', (string)$_POST['valor']), 2) : 0.0;
$data_entrega = isset($_POST['data_entrega']) ? trim((string)$_POST['data_entrega']) : ''; // YYYY-MM-DD

$data_ok = DateTime::createFromFormat('!Y-m-d', $data_entrega);
if ($conversa_id <= 0 || $valor <= 0 || $valor > 1000000 || !$data_ok || $data_ok->format('Y-m-d') !== $data_entrega) {
    echo json_encode(['success' => false, 'error' => 'Preencha o valor do frete e a data de entrega.']);
    exit();
}
if ($data_entrega < date('Y-m-d')) {
    echo json_encode(['success' => false, 'error' => 'A data de entrega não pode ser no passado.']);
    exit();
}
if ($data_entrega > date('Y-m-d', strtotime('+1 year'))) {
    echo json_encode(['success' => false, 'error' => 'A data de entrega está longe demais.']);
    exit();
}

$database = new Database();
$conn = $database->getConnection();

try {
    $conn->beginTransaction();

    // Buscar dados da conversa
    $sql = "SELECT produto_id, proposta_id, comprador_id, vendedor_id, transportador_id FROM chat_conversas WHERE id = :cid LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bindParam(':cid', $conversa_id, PDO::PARAM_INT);
    $stmt->execute();
    $conv = $stmt->fetch(PDO::FETCH_ASSOC);

    // Verificar se o usuário logado é o transportador da conversa
    if (!$conv || (int)$conv['transportador_id'] !== (int)$_SESSION['usuario_id']) {
        throw new Exception('Apenas o transportador desta conversa pode enviar propostas');
    }

    $produto_id = (int)$conv['produto_id'];
    $comprador_id = (int)$conv['comprador_id'];
    $vendedor_id = (int)$conv['vendedor_id'];
    $transportador_usuario_id = (int)$conv['transportador_id'];

    // Buscar id do transportador na tabela transportadores
    $sql_t = "SELECT id FROM transportadores WHERE usuario_id = :uid LIMIT 1";
    $stmt_t = $conn->prepare($sql_t);
    $stmt_t->bindParam(':uid', $transportador_usuario_id, PDO::PARAM_INT);
    $stmt_t->execute();
    $trow = $stmt_t->fetch(PDO::FETCH_ASSOC);
    if (!$trow) throw new Exception('Transportador não encontrado');
    $transportador_id = (int)$trow['id'];

    // O pedido é o da própria conversa (chat_conversas.proposta_id). O mesmo comprador pode
    // ter vários pedidos do mesmo produto e vendedor: buscar "o mais recente" pegava o pedido errado.
    if (!empty($conv['proposta_id'])) {
        $sql_find = "SELECT ID, status, opcao_frete, transportador_id, frete_resolvido
                     FROM propostas
                     WHERE ID = :proposta_id AND comprador_id = :comprador_id AND produto_id = :produto_id
                     FOR UPDATE";
        $stmt_find = $conn->prepare($sql_find);
        $stmt_find->bindValue(':proposta_id', (int)$conv['proposta_id'], PDO::PARAM_INT);
    } else {
        // Conversas antigas, sem o pedido gravado
        $sql_find = "SELECT ID, status, opcao_frete, transportador_id, frete_resolvido
                     FROM propostas
                     WHERE comprador_id = :comprador_id AND vendedor_id = :vendedor_id AND produto_id = :produto_id
                     ORDER BY data_inicio DESC
                     LIMIT 1
                     FOR UPDATE";
        $stmt_find = $conn->prepare($sql_find);
        $stmt_find->bindParam(':vendedor_id', $vendedor_id, PDO::PARAM_INT);
    }
    $stmt_find->bindParam(':comprador_id', $comprador_id, PDO::PARAM_INT);
    $stmt_find->bindParam(':produto_id', $produto_id, PDO::PARAM_INT);
    $stmt_find->execute();
    $pedido = $stmt_find->fetch(PDO::FETCH_ASSOC);

    if (!$pedido) {
        throw new Exception('Nenhuma proposta de venda encontrada para esta conversa');
    }
    if ($pedido['status'] !== 'aceita' || $pedido['opcao_frete'] !== 'entregador') {
        throw new AvisoProposta('Este pedido não está mais esperando transportador.');
    }
    if (!empty($pedido['frete_resolvido']) || !empty($pedido['transportador_id'])) {
        throw new AvisoProposta('O comprador já escolheu um transportador para este pedido.');
    }

    $proposta_id = (int)$pedido['ID'];

    // O pedido só recebe transportador e frete quando o comprador ACEITA (responder_proposta.php).
    // Antes, gravar aqui tirava o pedido da lista dos outros transportadores e ficava preso
    // mesmo se o comprador recusasse.

    // Uma nova proposta deste transportador substitui a anterior ainda sem resposta
    $sql_cancela = "UPDATE propostas_transportadores SET status = 'cancelada', data_resposta = NOW()
                    WHERE proposta_id = :proposta_id AND transportador_id = :transportador_id AND status = 'pendente'";
    $stmt_cancela = $conn->prepare($sql_cancela);
    $stmt_cancela->execute([':proposta_id' => $proposta_id, ':transportador_id' => $transportador_id]);

    // calcular prazo (dias) a partir de data_entrega
    $prazo = 0;
    $ts = strtotime($data_entrega);
    if ($ts !== false) {
        $diff = $ts - time();
        $prazo = max(0, (int)ceil($diff / 86400));
    }

    $sql_pt = "INSERT INTO propostas_transportadores (proposta_id, transportador_id, valor_frete, prazo_entrega, observacoes, status, data_criacao) VALUES (:proposta_id, :transportador_id, :valor_frete, :prazo_entrega, '', 'pendente', NOW())";
    $stmt_pt = $conn->prepare($sql_pt);
    $stmt_pt->bindParam(':proposta_id', $proposta_id, PDO::PARAM_INT);
    $stmt_pt->bindParam(':transportador_id', $transportador_id, PDO::PARAM_INT);
    $stmt_pt->bindParam(':valor_frete', $valor);
    $stmt_pt->bindParam(':prazo_entrega', $prazo, PDO::PARAM_INT);
    if (!$stmt_pt->execute()) throw new Exception('Erro ao criar proposta para transportador');

    $propostas_transportador_id = (int)$conn->lastInsertId();

    // Inserir mensagem no chat informando a proposta (tipo 'proposta')
    $mensagem_texto = "*PROPOSTA DE ENTREGA*\nValor: R$ " . number_format($valor, 2, ',', '.') . "\nPrazo: " . date('d/m/Y', strtotime($data_entrega)) . "\nID: " . $propostas_transportador_id;
    $dados_json = json_encode(['proposta_id' => $proposta_id, 'propostas_transportador_id' => $propostas_transportador_id, 'valor' => $valor, 'prazo' => date('d/m/Y', strtotime($data_entrega))]);

    $sql_msg = "INSERT INTO chat_mensagens (conversa_id, remetente_id, mensagem, tipo, dados_json) VALUES (:conversa_id, :remetente_id, :mensagem, 'proposta', :dados_json)";
    $stmt_msg = $conn->prepare($sql_msg);
    $stmt_msg->bindParam(':conversa_id', $conversa_id, PDO::PARAM_INT);
    $stmt_msg->bindParam(':remetente_id', $_SESSION['usuario_id'], PDO::PARAM_INT);
    $stmt_msg->bindParam(':mensagem', $mensagem_texto);
    $stmt_msg->bindParam(':dados_json', $dados_json);
    if (!$stmt_msg->execute()) throw new Exception('Erro ao enviar mensagem de proposta');

    // Atualizar ultima mensagem na conversa
    $sql_up = "UPDATE chat_conversas SET ultima_mensagem = :mensagem, ultima_mensagem_data = NOW() WHERE id = :cid";
    $stmt_up = $conn->prepare($sql_up);
    $stmt_up->bindParam(':mensagem', $mensagem_texto);
    $stmt_up->bindParam(':cid', $conversa_id, PDO::PARAM_INT);
    $stmt_up->execute();

    $conn->commit();

    echo json_encode(['success' => true, 'proposta_id' => $proposta_id, 'propostas_transportador_id' => $propostas_transportador_id]);
    exit();

} catch (AvisoProposta $e) {
    if ($conn && $conn->inTransaction()) $conn->rollBack();
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    exit();
} catch (Exception $e) {
    if ($conn && $conn->inTransaction()) $conn->rollBack();
    error_log("Erro em send_proposal.php (conversa_id={$conversa_id}): " . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Não foi possível enviar a proposta de frete. Tente novamente.']);
    exit();
}

?>