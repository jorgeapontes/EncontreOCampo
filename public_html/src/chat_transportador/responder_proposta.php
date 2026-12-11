<?php
require_once __DIR__ . '/../conexao.php';
require_once __DIR__ . '/../chat/chat_config.php';

header('Content-Type: application/json');

// Alterado: apenas comprador pode responder
if (!isset($_SESSION['usuario_id']) || $_SESSION['usuario_tipo'] !== 'comprador') {
    echo json_encode(['success' => false, 'erro' => 'Acesso restrito - Apenas compradores podem responder propostas']);
    exit();
}
chatExigirCsrf();

$json = file_get_contents('php://input');
$dados = json_decode($json, true);
if (!$dados || !isset($dados['acao']) || !isset($dados['id'])) {
    echo json_encode(['success' => false, 'erro' => 'Dados inválidos']);
    exit();
}

// Erro que pode ser mostrado ao usuário como está
class AvisoResposta extends Exception {}

$acao = $dados['acao'];
$pt_id = (int)$dados['id'];
$usuario_id = (int)$_SESSION['usuario_id'];

$database = new Database();
$conn = $database->getConnection();

try {
    $conn->beginTransaction();

    // Buscar proposta_transportador
    $sql = "SELECT pt.*, 
               p.ID as proposta_id, 
               p.produto_id as proposta_produto_id, 
               p.comprador_id as proposta_comprador_id, 
               p.vendedor_id as proposta_vendedor_id,
               p.status as pedido_status,
               p.preco_proposto as pedido_preco,
               p.quantidade_proposta as pedido_quantidade,
               p.transportador_id as pedido_transportador_id,
               p.frete_resolvido as pedido_frete_resolvido,
               DATE_ADD(DATE(pt.data_criacao), INTERVAL pt.prazo_entrega DAY) as data_entrega_prevista,
               t.id as transportador_id_sistema, 
               t.usuario_id as transportador_usuario_id
        FROM propostas_transportadores pt
        JOIN propostas p ON pt.proposta_id = p.ID
        LEFT JOIN transportadores t ON pt.transportador_id = t.id
        WHERE pt.id = :id LIMIT 1
        FOR UPDATE";
    $stmt = $conn->prepare($sql);
    $stmt->bindParam(':id', $pt_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new Exception('Proposta não encontrada');

    // Verificar se o comprador logado é o destinatário
    if ((int)$row['proposta_comprador_id'] !== $usuario_id) {
        throw new Exception('Apenas o comprador desta proposta pode respondê-la');
    }

    // VERIFICAÇÃO CRÍTICA: Verificar se a proposta já foi respondida
    if (!empty($row['status']) && $row['status'] !== 'pendente') {
        throw new AvisoResposta($row['status'] === 'cancelada'
            ? 'O transportador trocou esta proposta por uma nova. Veja a mais recente no chat.'
            : 'Esta proposta já foi ' . $row['status'] . '.');
    }

    if ($acao === 'aceitar') {
        // Um pedido só pode ter um transportador
        if (!empty($row['pedido_frete_resolvido']) || !empty($row['pedido_transportador_id'])) {
            throw new AvisoResposta('Você já escolheu um transportador para este pedido.');
        }
        if ($row['pedido_status'] !== 'aceita') {
            throw new AvisoResposta('Este pedido não está mais ativo.');
        }

        // Resolver id do transportador na tabela `transportadores` (prioritário) para checagens
        $transportador_sistema_id = null;
        if (!empty($row['transportador_id_sistema'])) {
            $transportador_sistema_id = (int)$row['transportador_id_sistema'];
        } elseif (!empty($row['transportador_id'])) {
            $st_lookup = $conn->prepare("SELECT id FROM transportadores WHERE usuario_id = :uid LIMIT 1");
            $st_lookup->bindParam(':uid', $row['transportador_id'], PDO::PARAM_INT);
            $st_lookup->execute();
            $lk = $st_lookup->fetch(PDO::FETCH_ASSOC);
            if ($lk) $transportador_sistema_id = (int)$lk['id'];
        }

        // IMPORTANTE: chat_conversas.transportador_id guarda o usuario_id do
        // transportador (não o id da tabela `transportadores`). São espaços de
        // ID diferentes — usar o errado faz a busca do chat não encontrar nada.
        // Prioridade: t.usuario_id (join válido) > pt.transportador_id (caso
        // legado em que essa coluna já armazena o usuario_id diretamente).
        $transportador_usuario_id_chat = !empty($row['transportador_usuario_id'])
            ? (int)$row['transportador_usuario_id']
            : (!empty($row['transportador_id']) ? (int)$row['transportador_id'] : null);

        // Atualizar status da proposta transportador
        $sql_up = "UPDATE propostas_transportadores SET status = 'aceita', data_resposta = NOW() WHERE id = :id";
        $stmt_up = $conn->prepare($sql_up);
        $stmt_up->bindParam(':id', $pt_id, PDO::PARAM_INT);
        $stmt_up->execute();

        // O pedido recebe o transportador e o frete aceitos (sai de "disponíveis")
        $valor_total = round((float)$row['pedido_preco'] * (int)$row['pedido_quantidade'] + (float)$row['valor_frete'], 2);
        $sql_pm = "UPDATE propostas
                   SET transportador_id = :tid, valor_frete = :frete, valor_total = :total,
                       data_entrega_estimada = :data_prevista, frete_resolvido = 1, status_entrega = 'aceita', data_atualizacao = NOW()
                   WHERE ID = :pid";
        $stmt_pm = $conn->prepare($sql_pm);
        $stmt_pm->bindValue(':tid', $transportador_sistema_id, $transportador_sistema_id === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt_pm->bindValue(':frete', $row['valor_frete']);
        $stmt_pm->bindValue(':total', $valor_total);
        $stmt_pm->bindValue(':data_prevista', $row['data_entrega_prevista']);
        $stmt_pm->bindValue(':pid', $row['proposta_id'], PDO::PARAM_INT);
        $stmt_pm->execute();

        // As outras propostas de frete ainda abertas para este pedido ficam recusadas,
        // e cada transportador recebe o aviso no próprio chat
        $st_outras = $conn->prepare("SELECT pt.id, t.usuario_id FROM propostas_transportadores pt
                                     LEFT JOIN transportadores t ON t.id = pt.transportador_id
                                     WHERE pt.proposta_id = :pid AND pt.id <> :id AND pt.status = 'pendente'");
        $st_outras->execute([':pid' => $row['proposta_id'], ':id' => $pt_id]);
        $outras = $st_outras->fetchAll(PDO::FETCH_ASSOC);
        if ($outras) {
            $conn->prepare("UPDATE propostas_transportadores SET status = 'recusada', data_resposta = NOW()
                            WHERE proposta_id = :pid AND id <> :id AND status = 'pendente'")
                 ->execute([':pid' => $row['proposta_id'], ':id' => $pt_id]);
            $avisados = [];
            foreach ($outras as $outra) {
                $uid_outro = (int)$outra['usuario_id'];
                if (!$uid_outro || $uid_outro === (int)$transportador_usuario_id_chat || isset($avisados[$uid_outro])) continue;
                $avisados[$uid_outro] = true;
                $st_c = $conn->prepare("SELECT id FROM chat_conversas WHERE proposta_id = :pid AND transportador_id = :tid LIMIT 1");
                $st_c->execute([':pid' => $row['proposta_id'], ':tid' => $uid_outro]);
                $conv_outra = $st_c->fetchColumn();
                if ($conv_outra) {
                    $conn->prepare("INSERT INTO chat_mensagens (conversa_id, remetente_id, mensagem, tipo, dados_json)
                                    VALUES (:cid, :rid, :msg, 'texto', '{\"sistema\":true}')")
                         ->execute([':cid' => $conv_outra, ':rid' => $usuario_id, ':msg' => 'O comprador escolheu outro transportador para este pedido.']);
                }
            }
        }

        // Preparar endereços vendedor/comprador
        $end_origem = '';
        $end_destino = '';
        $v = null;
        // vendedor
        if (!empty($row['proposta_vendedor_id'])) {
            // propostas.vendedor_id guarda o id do USUÁRIO do vendedor (não o id da tabela vendedores)
            $sql_v = "SELECT id, rua, numero, complemento, cidade, estado, cep, nome_comercial FROM vendedores WHERE usuario_id = :vid LIMIT 1";
            $st_v = $conn->prepare($sql_v);
            $st_v->bindParam(':vid', $row['proposta_vendedor_id'], PDO::PARAM_INT);
            $st_v->execute();
            $v = $st_v->fetch(PDO::FETCH_ASSOC);
            if ($v) {
                $end_origem = trim(($v['rua'] ?? '') . ', ' . ($v['numero'] ?? '') . ' - ' . ($v['cidade'] ?? '') . '/' . ($v['estado'] ?? '') . ' - CEP: ' . ($v['cep'] ?? ''));
            }
        }
        // comprador
        if (!empty($row['proposta_comprador_id'])) {
            $sql_c = "SELECT rua, numero, complemento, cidade, estado, cep FROM compradores WHERE usuario_id = :cid LIMIT 1";
            $st_c = $conn->prepare($sql_c);
            $st_c->bindParam(':cid', $row['proposta_comprador_id'], PDO::PARAM_INT);
            $st_c->execute();
            $c = $st_c->fetch(PDO::FETCH_ASSOC);
            if ($c) {
                $end_destino = trim(($c['rua'] ?? '') . ', ' . ($c['numero'] ?? '') . ' - ' . ($c['cidade'] ?? '') . '/' . ($c['estado'] ?? '') . ' - CEP: ' . ($c['cep'] ?? ''));
            }
        }

        // vendedor_id em entregas é o id da tabela vendedores
        $vendedor_para_entrega = !empty($v['id']) ? (int)$v['id'] : null;

        // Criar entrega
        $sql_ent = "INSERT INTO entregas (produto_id, proposta_id, transportador_id, endereco_origem, endereco_destino, status, data_solicitacao, valor_frete, vendedor_id, comprador_id, data_aceitacao, observacoes, status_detalhado) VALUES (:produto_id, :proposta_id, :transportador_id, :end_origem, :end_destino, 'pendente', NOW(), :valor_frete, :vendedor_id, :comprador_id, NOW(), :observacoes, 'aguardando_entrega')";
        $st_ent = $conn->prepare($sql_ent);
        $st_ent->bindParam(':produto_id', $row['proposta_produto_id'], PDO::PARAM_INT);
        $st_ent->bindValue(':proposta_id', (int)$row['proposta_id'], PDO::PARAM_INT);
        // Usar o id da tabela transportadores para a entrega
        if ($transportador_sistema_id !== null) {
            $st_ent->bindValue(':transportador_id', $transportador_sistema_id, PDO::PARAM_INT);
        } else {
            // fallback
            $st_ent->bindValue(':transportador_id', $row['transportador_id'] ?? null, PDO::PARAM_INT);
        }
        $st_ent->bindParam(':end_origem', $end_origem);
        $st_ent->bindParam(':end_destino', $end_destino);
        $st_ent->bindParam(':valor_frete', $row['valor_frete']);
        if ($vendedor_para_entrega !== null) {
            $st_ent->bindValue(':vendedor_id', $vendedor_para_entrega, PDO::PARAM_INT);
        } else {
            $st_ent->bindValue(':vendedor_id', null, PDO::PARAM_NULL);
        }
        $st_ent->bindParam(':comprador_id', $row['proposta_comprador_id'], PDO::PARAM_INT);
        $st_ent->bindParam(':observacoes', $row['observacoes']);
        $st_ent->execute();

        // Inserir mensagem no chat notificando aceitação - MENSAGEM ALTERADA
        // IMPORTANTE: buscar a conversa pela proposta_id (identidade correta),
        // não apenas por produto+comprador+transportador — pois pode haver
        // mais de uma proposta (ex: 81 e 82) para o mesmo produto/comprador/
        // transportador, cada uma com seu próprio chat.
        $convRow = null;
        $sql_conv_prop = "SELECT id FROM chat_conversas WHERE proposta_id = :proposta_id AND transportador_id = :tid LIMIT 1";
        $st_conv_prop = $conn->prepare($sql_conv_prop);
        $st_conv_prop->bindParam(':proposta_id', $row['proposta_id'], PDO::PARAM_INT);
        $st_conv_prop->bindParam(':tid', $transportador_usuario_id_chat, PDO::PARAM_INT);
        $st_conv_prop->execute();
        $convRow = $st_conv_prop->fetch(PDO::FETCH_ASSOC);

        if (!$convRow && $transportador_usuario_id_chat !== null) {
            // Fallback legado (conversas antigas sem proposta_id preenchido)
            $sql_conv = "SELECT id FROM chat_conversas WHERE produto_id = :produto_id AND comprador_id = :comprador_id AND transportador_id = :tid AND proposta_id IS NULL LIMIT 1";
            $st_conv = $conn->prepare($sql_conv);
            $st_conv->bindParam(':produto_id', $row['proposta_produto_id'], PDO::PARAM_INT);
            $st_conv->bindParam(':comprador_id', $row['proposta_comprador_id'], PDO::PARAM_INT);
            $st_conv->bindParam(':tid', $transportador_usuario_id_chat, PDO::PARAM_INT);
            $st_conv->execute();
            $convRow = $st_conv->fetch(PDO::FETCH_ASSOC);
        }
        if (!$convRow) {
            // Último fallback (apenas se nada acima encontrou nada)
            $sql_conv2 = "SELECT id FROM chat_conversas WHERE produto_id = :produto_id AND comprador_id = :comprador_id AND transportador_id IS NOT NULL AND proposta_id IS NULL LIMIT 1";
            $st_conv2 = $conn->prepare($sql_conv2);
            $st_conv2->bindParam(':produto_id', $row['proposta_produto_id'], PDO::PARAM_INT);
            $st_conv2->bindParam(':comprador_id', $row['proposta_comprador_id'], PDO::PARAM_INT);
            $st_conv2->execute();
            $convRow = $st_conv2->fetch(PDO::FETCH_ASSOC);
        }
        if (!$convRow) {
            error_log("responder_proposta.php: conversa não encontrada para proposta_id={$row['proposta_id']}, transportador_usuario_id_chat=" . var_export($transportador_usuario_id_chat, true) . ", produto_id={$row['proposta_produto_id']}, comprador_id={$row['proposta_comprador_id']}");
        }
        if ($convRow) {
            $conversa_id = (int)$convRow['id'];
            // MENSAGEM ALTERADA: Agora indica que foi aceita pelo comprador
            $msg = "✅ Proposta aceita pelo comprador. O transportador será notificado para proceder com a coleta e entrega.";
            $sql_msg = "INSERT INTO chat_mensagens (conversa_id, remetente_id, mensagem, tipo) VALUES (:conversa_id, :remetente_id, :mensagem, 'aceite')";
            $st_msg = $conn->prepare($sql_msg);
            $st_msg->bindParam(':conversa_id', $conversa_id, PDO::PARAM_INT);
            $st_msg->bindParam(':remetente_id', $usuario_id, PDO::PARAM_INT);
            $st_msg->bindParam(':mensagem', $msg);
            $st_msg->execute();
        }

        $conn->commit();
        echo json_encode(['success' => true]);
        exit();

    } elseif ($acao === 'recusar') {
        // Verificar se já foi respondida
        if (!empty($row['status']) && $row['status'] !== 'pendente') {
            throw new AvisoResposta('Esta proposta já foi ' . $row['status'] . '.');
        }
        
        $sql_up = "UPDATE propostas_transportadores SET status = 'recusada', data_resposta = NOW() WHERE id = :id";
        $stmt_up = $conn->prepare($sql_up);
        $stmt_up->bindParam(':id', $pt_id, PDO::PARAM_INT);
        $stmt_up->execute();
        
        // Buscar conversa pela proposta_id (identidade correta - evita
        // enviar a mensagem no chat de outra proposta do mesmo produto/
        // comprador/transportador).
        // IMPORTANTE: chat_conversas.transportador_id guarda o usuario_id
        // do transportador, não o id da tabela `transportadores`.
        $transportador_usuario_id_chat = !empty($row['transportador_usuario_id'])
            ? (int)$row['transportador_usuario_id']
            : (!empty($row['transportador_id']) ? (int)$row['transportador_id'] : null);

        $sql_conv = "SELECT id FROM chat_conversas WHERE proposta_id = :proposta_id AND transportador_id = :tid LIMIT 1";
        $st_conv = $conn->prepare($sql_conv);
        $st_conv->bindParam(':proposta_id', $row['proposta_id'], PDO::PARAM_INT);
        $st_conv->bindParam(':tid', $transportador_usuario_id_chat, PDO::PARAM_INT);
        $st_conv->execute();
        $convRow = $st_conv->fetch(PDO::FETCH_ASSOC);

        if (!$convRow) {
            // Fallback legado (conversas antigas sem proposta_id preenchido)
            $sql_conv_leg = "SELECT id FROM chat_conversas WHERE produto_id = :produto_id AND comprador_id = :comprador_id AND transportador_id = :tid AND proposta_id IS NULL LIMIT 1";
            $st_conv_leg = $conn->prepare($sql_conv_leg);
            $st_conv_leg->bindParam(':produto_id', $row['proposta_produto_id'], PDO::PARAM_INT);
            $st_conv_leg->bindParam(':comprador_id', $row['proposta_comprador_id'], PDO::PARAM_INT);
            $st_conv_leg->bindParam(':tid', $transportador_usuario_id_chat, PDO::PARAM_INT);
            $st_conv_leg->execute();
            $convRow = $st_conv_leg->fetch(PDO::FETCH_ASSOC);
        }
        if (!$convRow) {
            error_log("responder_proposta.php (recusar): conversa não encontrada para proposta_id={$row['proposta_id']}, transportador_usuario_id_chat=" . var_export($transportador_usuario_id_chat, true));
        }
        
        if ($convRow) {
            $conversa_id = (int)$convRow['id'];
            // MENSAGEM ALTERADA: Agora indica que foi recusada pelo comprador
            $msg = "❌ Proposta recusada pelo comprador.";
            // dados_json marca como aviso do sistema (exibido centralizado no chat)
            $sql_msg = "INSERT INTO chat_mensagens (conversa_id, remetente_id, mensagem, tipo, dados_json) VALUES (:conversa_id, :remetente_id, :mensagem, 'texto', '{\"sistema\":true}')";
            $st_msg = $conn->prepare($sql_msg);
            $st_msg->bindParam(':conversa_id', $conversa_id, PDO::PARAM_INT);
            $st_msg->bindParam(':remetente_id', $usuario_id, PDO::PARAM_INT);
            $st_msg->bindParam(':mensagem', $msg);
            $st_msg->execute();
        }
        
        $conn->commit();
        echo json_encode(['success' => true]);
        exit();
    }

    throw new Exception('Ação inválida');

} catch (AvisoResposta $e) {
    if ($conn && $conn->inTransaction()) $conn->rollBack();
    echo json_encode(['success' => false, 'erro' => $e->getMessage()]);
    exit();
} catch (Exception $e) {
    if ($conn && $conn->inTransaction()) $conn->rollBack();
    error_log("Erro em responder_proposta.php (chat_transportador, pt_id={$pt_id}): " . $e->getMessage());
    echo json_encode(['success' => false, 'erro' => 'Não foi possível processar sua resposta. Tente novamente.']);
    exit();
}

?>