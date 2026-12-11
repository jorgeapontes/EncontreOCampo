<?php
// src/transportador/atualizar_chats_ajax.php
require_once __DIR__ . '/../conexao.php';

// Verificar autenticação
if (!isset($_SESSION['usuario_id']) || !isset($_SESSION['usuario_tipo'])) {
    echo json_encode(['error' => 'Não autenticado']);
    exit();
}

$usuario_id = $_SESSION['usuario_id'];
$usuario_tipo = $_SESSION['usuario_tipo'];
session_write_close(); // libera o lock da sessão para não travar outras requisições do usuário
$aba = $_GET['aba'] ?? 'ativos';
$mostrar_arquivados = ($aba === 'arquivados');

$database = new Database();
$conn = $database->getConnection();

// TIMESTAMP da última verificação
$ultima_verificacao = $_GET['ultima_verificacao'] ?? 0;

$response = [
    'atualizado' => false,
    'novas_mensagens' => [],
    'contadores' => [],
    'timestamp' => time()
];

try {
    // VERIFICAR MENSAGENS NOVAS DESDE A ÚLTIMA VERIFICAÇÃO
    // Ajustar consulta baseada no tipo de usuário
    $sql_novas = "";
    $params = [];
    
    if ($usuario_tipo === 'transportador') {
        // Para transportador: verificar conversas onde ele é o transportador
        $sql_novas = "SELECT 
                        cm.conversa_id,
                        COUNT(cm.id) as total_novas,
                        MAX(cm.data_envio) as ultima_data
                      FROM chat_mensagens cm
                      INNER JOIN chat_conversas cc ON cm.conversa_id = cc.id
                      WHERE cc.transportador_id = :usuario_id
                      AND cm.remetente_id != :usuario_id
                      AND cm.lida = 0
                      AND cm.data_envio > FROM_UNIXTIME(:ultima_verificacao)
                      AND cc.transportador_excluiu = 0
                      GROUP BY cm.conversa_id";
    } else {
        // Para comprador/vendedor (código original)
        $sql_novas = "SELECT 
                        cm.conversa_id,
                        COUNT(cm.id) as total_novas,
                        MAX(cm.data_envio) as ultima_data
                      FROM chat_mensagens cm
                      INNER JOIN chat_conversas cc ON cm.conversa_id = cc.id
                      WHERE (cc.comprador_id = :usuario_id OR cc.vendedor_id = :usuario_id)
                      AND cm.remetente_id != :usuario_id
                      AND cm.lida = 0
                      AND cm.data_envio > FROM_UNIXTIME(:ultima_verificacao)
                      GROUP BY cm.conversa_id";
    }
    
    $stmt_novas = $conn->prepare($sql_novas);
    $stmt_novas->bindParam(':usuario_id', $usuario_id, PDO::PARAM_INT);
    $stmt_novas->bindParam(':ultima_verificacao', $ultima_verificacao, PDO::PARAM_INT);
    $stmt_novas->execute();
    
    $novas_mensagens = $stmt_novas->fetchAll(PDO::FETCH_ASSOC);
    
    if (count($novas_mensagens) > 0) {
        $response['atualizado'] = true;
        $response['novas_mensagens'] = $novas_mensagens;
    }
    
    // Nada mudou desde a última verificação: a página só usa contadores e totais quando
    // "atualizado" é true. Responde já e poupa as consultas de contagem (as mais pesadas).
    if (!$response['atualizado']) {
        header('Content-Type: application/json');
        echo json_encode($response);
        exit;
    }

    // CONTAR TOTAL DE MENSAGENS NÃO LIDAS
    if ($usuario_tipo === 'transportador') {
        $sql_total_nao_lidas = "SELECT 
                                cc.id as conversa_id,
                                COUNT(cm.id) as nao_lidas
                               FROM chat_conversas cc
                               LEFT JOIN chat_mensagens cm ON cc.id = cm.conversa_id 
                                  AND cm.remetente_id != :usuario_id 
                                  AND cm.lida = 0
                               WHERE cc.transportador_id = :usuario_id
                               AND cc.status = 'ativo'
                               AND cc.transportador_excluiu = 0";
        
        if ($mostrar_arquivados) {
            $sql_total_nao_lidas .= " AND cc.favorito_transportador = 1";
        } else {
            $sql_total_nao_lidas .= " AND cc.favorito_transportador = 0";
        }
    } else {
        $sql_total_nao_lidas = "SELECT 
                                cc.id as conversa_id,
                                COUNT(cm.id) as nao_lidas
                               FROM chat_conversas cc
                               LEFT JOIN chat_mensagens cm ON cc.id = cm.conversa_id 
                                  AND cm.remetente_id != :usuario_id 
                                  AND cm.lida = 0
                               WHERE (cc.comprador_id = :usuario_id OR cc.vendedor_id = :usuario_id)
                               AND cc.status = 'ativo'";
        
        if ($mostrar_arquivados) {
            if ($usuario_tipo === 'comprador') {
                $sql_total_nao_lidas .= " AND cc.favorito_comprador = 1";
            } else {
                $sql_total_nao_lidas .= " AND cc.favorito_vendedor = 1";
            }
        } else {
            if ($usuario_tipo === 'comprador') {
                $sql_total_nao_lidas .= " AND cc.favorito_comprador = 0";
            } else {
                $sql_total_nao_lidas .= " AND cc.favorito_vendedor = 0";
            }
        }
        
        // Filtrar excluídos
        if ($usuario_tipo === 'comprador') {
            $sql_total_nao_lidas .= " AND cc.comprador_excluiu = 0";
        } elseif ($usuario_tipo === 'vendedor') {
            $sql_total_nao_lidas .= " AND (cc.vendedor_excluiu = 0 OR cc.comprador_excluiu = 0)";
        }
    }
    
    $sql_total_nao_lidas .= " GROUP BY cc.id";
    
    $stmt_total = $conn->prepare($sql_total_nao_lidas);
    $stmt_total->bindParam(':usuario_id', $usuario_id, PDO::PARAM_INT);
    $stmt_total->execute();
    
    $contadores = $stmt_total->fetchAll(PDO::FETCH_ASSOC);
    $response['contadores'] = $contadores;
    
    // CONTAGEM TOTAL PARA STATS BAR
    $total_nao_lidas = 0;
    foreach ($contadores as $cont) {
        $total_nao_lidas += (int)$cont['nao_lidas'];
    }
    $response['total_nao_lidas'] = $total_nao_lidas;
    
    // ATUALIZAR ÚLTIMAS MENSAGENS
    if ($response['atualizado']) {
        if ($usuario_tipo === 'transportador') {
            $sql_ultimas_msg = "SELECT 
                                cc.id as conversa_id,
                                cc.ultima_mensagem,
                                cc.ultima_mensagem_data
                               FROM chat_conversas cc
                               WHERE cc.transportador_id = :usuario_id
                               AND cc.ultima_mensagem_data > FROM_UNIXTIME(:ultima_verificacao)
                               AND cc.transportador_excluiu = 0";
        } else {
            $sql_ultimas_msg = "SELECT 
                                cc.id as conversa_id,
                                cc.ultima_mensagem,
                                cc.ultima_mensagem_data
                               FROM chat_conversas cc
                               WHERE (cc.comprador_id = :usuario_id OR cc.vendedor_id = :usuario_id)
                               AND cc.ultima_mensagem_data > FROM_UNIXTIME(:ultima_verificacao)";
        }
        
        $stmt_ultimas = $conn->prepare($sql_ultimas_msg);
        $stmt_ultimas->bindParam(':usuario_id', $usuario_id, PDO::PARAM_INT);
        $stmt_ultimas->bindParam(':ultima_verificacao', $ultima_verificacao, PDO::PARAM_INT);
        $stmt_ultimas->execute();
        
        $response['ultimas_mensagens'] = $stmt_ultimas->fetchAll(PDO::FETCH_ASSOC);
    }
    
} catch (PDOException $e) {
    error_log('Atualização da lista de conversas: ' . $e->getMessage());
    $response['error'] = 'Erro ao buscar atualizações.'; // detalhe do banco só no log
}

header('Content-Type: application/json');
echo json_encode($response);
?>