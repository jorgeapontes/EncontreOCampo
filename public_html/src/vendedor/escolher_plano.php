<?php
// O auth.php já inicia a sessão e carrega a variável $vendedor
require_once 'auth.php'; 
require_once dirname(__DIR__) . '/conexao.php'; 

$database = new Database();
$db = $database->getConnection();

// Agora usamos a variável $vendedor que o seu auth.php já criou!
$plano_atual_id = (int)($vendedor['plano_id'] ?? 1);

// Adicionamos 'descricao_recursos' na busca
$query = "SELECT id, nome, preco_mensal, descricao_recursos FROM planos ORDER BY preco_mensal ASC";
$result = $db->query($query); 
?>

<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Planos - Encontre O Campo</title>
    <link rel="shortcut icon" href="../../img/logo-nova-128.png" type="image/x-icon">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:ital,wght@0,100..900;1,100..900&family=Zalando+Sans+SemiExpanded:ital,wght@0,200..900;1,200..900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../css/vendedor/navbar.css">
    <link rel="stylesheet" href="../css/footer.css">
    <link rel="stylesheet" href="../css/vendedor/escolher_plano.css?v=20261211">
</head>
<body>
    <?php $active_nav = 'perfil'; require __DIR__ . '/includes/navbar.php'; ?>

    <main class="main-content">
    <div class="page-header">
        <h1>Escolha seu Plano</h1>
        <p>Encontre o plano perfeito para suas necessidades e comece a aproveitar!</p>
    </div>

    <div class="planos-container">
        <?php 
        $contador = 0;
        while($plano = $result->fetch(PDO::FETCH_ASSOC)): 
            $contador++;
            $classe_destaque = ($contador == 2) ? 'destaque' : '';
            $eh_plano_atual = ((int)$plano['id'] === $plano_atual_id);
        ?>
            <div class="card-plano <?php echo $classe_destaque; ?>">
                <?php if ($eh_plano_atual): ?>
                    <span class="selo-atual"><i class="fas fa-check"></i> SEU PLANO ATUAL</span>
                <?php endif; ?>

                <h2><?php echo htmlspecialchars($plano['nome']); ?></h2>
                
                <div class="preco-wrapper">
                    <div class="preco">
                        <span class="cifrao">R$</span>
                        <?php echo number_format($plano['preco_mensal'], 2, ',', '.'); ?>
                    </div>
                    <p class="periodicidade">por mês</p>
                </div>
                
                <ul class="recursos">
    <?php 
    // Se a coluna estiver vazia, mostramos um padrão, caso contrário, explodimos a string por vírgula
    $recursos_texto = $plano['descricao_recursos'] ?? 'Acesso completo, Suporte padrão';
    $lista_recursos = explode(',', $recursos_texto);
    
    foreach ($lista_recursos as $item): 
    ?>
        <li> <?php echo htmlspecialchars(trim($item)); ?></li>
    <?php endforeach; ?>
</ul>
                
                <?php if ($eh_plano_atual): ?>
                    <a href="javascript:void(0);" class="btn-assinar plano-atual">
                        Plano Ativado
                    </a>
                <?php else: ?>
                    <?php if ($plano_atual_id > 1): ?>
                        <a href="javascript:void(0);" onclick="abrirModal()" class="btn-assinar">
                            Mudar de Plano
                        </a>
                    <?php else: ?>
                        <a href="processar_assinatura?id=<?php echo $plano['id']; ?>" class="btn-assinar">
                            Assinar Agora
                        </a>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endwhile; ?>
    </div>

    <div id="modalMudarPlano" class="modal">
        <div class="modal-content">
            <h3>Mudar de Plano?</h3>
            <p>Você já possui uma assinatura ativa. Para fazer um upgrade, downgrade ou cancelar, utilize nossa central de gestão.</p>
            <a href="gerenciar_assinatura" class="btn-gerenciar">Ir para Gerenciar Assinatura</a>
            <a href="javascript:void(0);" onclick="fecharModal()" class="btn-fechar">Voltar</a>
        </div>
    </div>

    <div class="voltar">
        <a href="perfil" class="btn-voltar">Voltar</a>
    </div>
    </main>

    <footer class="site-footer">
        <div class="footer-container">
            <div class="footer-content">
                <div class="footer-section">
                    <h4>Encontre o Campo</h4>
                    <ul>
                        <li><a href="../../index">Página Inicial</a></li>
                        <li><a href="../anuncios">Ver Anúncios</a></li>
                        <li><a href="../comprador/favoritos">Meus Favoritos</a></li>
                    </ul>
                </div>
                <div class="footer-section">
                    <h4>Suporte</h4>
                    <ul>
                        <li><a href="../ajuda">Central de Ajuda</a></li>
                        <li><a href="../contato">Fale Conosco</a></li>
                        <li><a href="../sobre">Sobre Nós</a></li>
                    </ul>
                </div>
                <div class="footer-section">
                    <h4>Legal</h4>
                    <ul>
                        <li><a href="../faq">FAQ</a></li>
                        <li><a href="../termos">Termos de Uso</a></li>
                        <li><a href="../privacidade">Política de Privacidade</a></li>
                    </ul>
                </div>
                <div class="footer-section">
                    <h4>Contato</h4>
                    <div class="contact-info">
                        <p><i class="fas fa-envelope"></i> contato@encontreocampo.com.br</p>
                    </div>
                </div>
            </div>
            <div class="footer-bottom">
                <p>&copy; Encontre o Campo. Todos os direitos reservados.</p>
            </div>
        </div>
    </footer>

    <script>
        function abrirModal() {
            document.getElementById('modalMudarPlano').style.display = 'flex';
        }

        function fecharModal() {
            document.getElementById('modalMudarPlano').style.display = 'none';
        }

        // Fecha o modal se o usuário clicar fora da caixa branca
        window.onclick = function(event) {
            var modal = document.getElementById('modalMudarPlano');
            if (event.target == modal) {
                fecharModal();
            }
        }
    </script>

</body>
</html>