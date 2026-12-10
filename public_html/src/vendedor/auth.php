<?php
// src/vendedor/auth.php

require_once __DIR__ . '/../conexao.php'; // inicia a sessão certa (EOC_SESSID)

// Verifica se o usuário está logado E se o tipo é 'vendedor'
if (!isset($_SESSION['usuario_tipo']) || $_SESSION['usuario_tipo'] !== 'vendedor') {

    // Mensagem de erro para a index.php — precisa ser gravada ANTES de destruir a sessão,
    // senão ela nunca chega até o redirecionamento
    session_unset();
    $_SESSION['erro_login'] = "Acesso negado. Faça login como Vendedor.";

    // Destrói a sessão e redireciona para a página inicial
    session_destroy();

    // Redireciona para a raiz
    header("Location: ../../index");
    exit();
}

$database = new Database();
$db = $database->getConnection();

// ID do usuário logado
$usuario_id = $_SESSION['usuario_id'];

// Carregar dados específicos do VENDEDOR (usando JOIN com a tabela vendedores)
$query = "SELECT u.nome, u.email, v.* FROM usuarios u
          INNER JOIN vendedores v ON u.id = v.usuario_id
          WHERE u.id = :usuario_id";
$stmt = $db->prepare($query);
$stmt->bindParam(':usuario_id', $usuario_id);
$stmt->execute();
$dados_vendedor = $stmt->fetch(PDO::FETCH_ASSOC);

// Conta do tipo vendedor sem perfil na tabela vendedores (ex.: solicitação recusada
// depois de a conta existir). Sem o perfil nenhuma página do vendedor funciona
// (anúncios, chats, plano...): mostra o motivo em vez de páginas quebradas.
if (!$dados_vendedor) {
    error_log('Conta de vendedor sem perfil de vendedor (tabela vendedores): usuário #' . (int) $usuario_id);
    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    ?><!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Perfil de vendedor indisponível - Encontre o Campo</title>
    <style>
        body { font-family: Arial, sans-serif; background: #f5f5f5; color: #212121; margin: 0; display: flex; min-height: 100vh; align-items: center; justify-content: center; padding: 20px; box-sizing: border-box; }
        .caixa { background: #fff; max-width: 520px; padding: 32px; border-radius: 12px; box-shadow: 0 2px 12px rgba(0,0,0,.08); text-align: center; }
        h1 { color: #2E7D32; font-size: 1.4rem; margin-top: 0; }
        p { line-height: 1.6; }
        a.botao { display: inline-block; margin: 8px 6px 0; padding: 10px 22px; border-radius: 6px; text-decoration: none; background: #4CAF50; color: #fff; }
        a.secundario { background: #eee; color: #333; }
    </style>
</head>
<body>
    <div class="caixa">
        <h1>Seu perfil de vendedor não está disponível</h1>
        <p>Sua conta existe, mas não encontramos os dados de vendedor ligados a ela. Isso acontece, por exemplo, quando a solicitação de cadastro como vendedor não foi aprovada.</p>
        <p>Se acha que é um engano, fale com a gente em <a href="mailto:suporte@encontreocampo.com.br">suporte@encontreocampo.com.br</a>.</p>
        <a class="botao" href="mailto:suporte@encontreocampo.com.br">Falar com o suporte</a>
        <a class="botao secundario" href="../logout">Sair</a>
    </div>
</body>
</html>
<?php
    exit();
}

// Define o nome de exibição na sessão
$_SESSION['vendedor_nome'] = $dados_vendedor['nome_comercial'] ?: $dados_vendedor['nome'];

// Variável global para usar no dashboard
$vendedor = $dados_vendedor;
?>