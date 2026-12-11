<?php
// src/funcoes_notificacoes.php

// Importar função de envio de email
require_once __DIR__ . '/../includes/send_notification.php';

function criarNotificacao($usuario_id, $mensagem, $tipo = 'info', $url = null) {
    require_once 'conexao.php';
    
    $database = new Database();
    $conn = $database->getConnection();
    
    try {
        $sql = "INSERT INTO notificacoes (usuario_id, mensagem, tipo, url) 
                VALUES (:usuario_id, :mensagem, :tipo, :url)";
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(':usuario_id', $usuario_id);
        $stmt->bindParam(':mensagem', $mensagem);
        $stmt->bindParam(':tipo', $tipo);
        $stmt->bindParam(':url', $url);
        
        return $stmt->execute();
    } catch (PDOException $e) {
        error_log("Erro ao criar notificação: " . $e->getMessage());
        return false;
    }
}

// Função para buscar email do usuário
function buscarEmailUsuario($usuario_id) {
    require_once 'conexao.php';
    
    $database = new Database();
    $conn = $database->getConnection();
    
    try {
        $sql = "SELECT email, nome FROM usuarios WHERE id = :usuario_id";
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(':usuario_id', $usuario_id);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Erro ao buscar email do usuário: " . $e->getMessage());
        return false;
    }
}



// Função para notificar sobre aprovação de cadastro
function notificarAprovacaoCadastro($usuario_id, $tipo_usuario) {
    $mensagem = "Seu cadastro como {$tipo_usuario} foi aprovado!";
    $url = "src/{$tipo_usuario}/dashboard.php";
    
    // Buscar dados do usuário para enviar email
    $usuario = buscarEmailUsuario($usuario_id);
    
    if ($usuario && $usuario['email']) {
        // Enviar email de notificação
        $assunto = "Cadastro Aprovado - Encontre o Campo";
        $conteudo = "Seu cadastro como {$tipo_usuario} na plataforma Encontre o Campo foi aprovado. Você já pode acessar todas as funcionalidades!";
        
        enviarEmailNotificacao(
            $usuario['email'], // Email correto do destinatário
            $usuario['nome'],
            $assunto,
            $conteudo
        );
    }
    
    return criarNotificacao($usuario_id, $mensagem, 'sucesso', $url);
}


// Função para notificar transportador sobre resposta de proposta de frete
function notificarRespostaPropostaFrete($transportador_usuario_id, $produto_nome, $status, $novo_valor = null) {
    $status_text = match($status) {
        'aceitar' => 'aceita',
        'recusar' => 'recusada', 
        'contraproposta' => 'recebeu uma contraproposta',
        default => 'atualizada'
    };
    
    $mensagem = "Sua proposta de frete para '{$produto_nome}' foi {$status_text}";
    $url = "src/transportador/entregas.php";
    
    // Buscar dados do transportador para enviar email
    $transportador = buscarEmailUsuario($transportador_usuario_id);
    
    if ($transportador && $transportador['email']) {
        // Enviar email de notificação
        $assunto = "Proposta de Frete {$status_text} - {$produto_nome}";
        
        $conteudo = match($status) {
            'aceitar' => "Sua proposta de frete para o produto '{$produto_nome}' foi aceita pelo comprador. Entre em contato com o vendedor para combinar a coleta!",
            'recusar' => "Sua proposta de frete para o produto '{$produto_nome}' foi recusada pelo comprador.",
            'contraproposta' => "Você recebeu uma contraproposta de R$ " . number_format($novo_valor, 2, ',', '.') . " para o frete do produto '{$produto_nome}'. Acesse a plataforma para responder.",
            default => "Sua proposta de frete para '{$produto_nome}' foi {$status_text}."
        };
        
        enviarEmailNotificacao(
            $transportador['email'], // Email correto do destinatário
            $transportador['nome'],
            $assunto,
            $conteudo
        );
    }
    
    return criarNotificacao($transportador_usuario_id, $mensagem, 'info', $url);
}
?>