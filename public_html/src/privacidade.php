<?php
// src/privacidade.php
require_once 'conexao.php';

// Variáveis de sessão
$is_logged_in = isset($_SESSION['usuario_id']);
$usuario_tipo = $_SESSION['usuario_tipo'] ?? null;

// Lógica para o botão de acesso/perfil na navbar
if ($is_logged_in) {
    $button_text = 'Olá, ' . htmlspecialchars($_SESSION['usuario_nome'] ?? 'Usuário');
    if ($usuario_tipo == 'admin') {
        $button_action = 'admin/dashboard';
    } elseif ($usuario_tipo == 'comprador') {
        $button_action = 'comprador/dashboard';
    } elseif ($usuario_tipo == 'vendedor') {
        $button_action = 'vendedor/dashboard';
    } else {
        $button_action = '#'; // Fallback
    }
} else {
    $button_text = 'Login';
    $button_action = '#'; // Abrirá o modal de login
}
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php
    require_once __DIR__ . '/includes/seo.php';
    seoHead([
        'title'       => 'Política de Privacidade - Encontre o Campo',
        'description' => 'Como o Encontre o Campo coleta, usa e protege seus dados pessoais, em conformidade com a LGPD.',
        'path'        => '/privacidade',
    ]);
    ?>
    <link rel="stylesheet" href="../index.css">
    <link rel="stylesheet" href="css/termos.css">
    <link rel="shortcut icon" href="../img/logo-nova-128.png" type="image/x-icon">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:ital,wght@0,100..900;1,100..900&family=Zalando+Sans+SemiExpanded:ital,wght@0,200..900;1,200..900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/navbar.css">
</head>
<body>
    <?php
    $active_nav = '';
    $mostrar_sino = false;
    $nav_items = [
        ['key' => 'anuncios', 'label' => 'Comprar', 'href' => 'anuncios'],
        ['key' => 'sobre',    'label' => 'Sobre',   'href' => 'sobre'],
        ['key' => 'faq',      'label' => 'FAQ',     'href' => 'faq'],
    ];
    require __DIR__ . '/includes/navbar.php';
    ?>

    <main class="container">
        <div class="page-header">
            <h2>Política de Privacidade</h2>
            <p>Última atualização: 28/10/2026</p>
        </div>

        <div class="legal-content">
            <div class="legal-section">
                <h3><i class="fas fa-shield-alt"></i> 1. Introdução e Controlador dos Dados</h3>
                <p>A Encontre o Campo valoriza sua privacidade e está comprometida em proteger seus dados pessoais. Esta política explica como coletamos, usamos e protegemos suas informações, em conformidade com a Lei Geral de Proteção de Dados (LGPD - Lei nº 13.709/2018).</p>
                <p>O controlador responsável pelo tratamento dos seus dados pessoais é:</p>
                <ul>
                    <li><strong>Razão Social:</strong> [PREENCHER RAZÃO SOCIAL] — CNPJ: [PREENCHER CNPJ QUANDO DISPONÍVEL]</li>
                    <li><strong>Endereço:</strong> Jundiaí, São Paulo, Brasil</li>
                </ul>
                <p><em>Nota interna: atualizar razão social e CNPJ assim que a empresa estiver formalmente constituída, antes de abrir a plataforma ao público.</em></p>
            </div>

            <div class="legal-section">
                <h3><i class="fas fa-database"></i> 2. Dados que Coletamos</h3>
                <p><strong>2.1 Informações de Cadastro:</strong></p>
                <ul>
                    <li>Nome completo e email</li>
                    <li>CPF/CNPJ</li>
                    <li>Endereço e telefone</li>
                    <li>Fotos de documento de identidade (frente e verso) e foto do rosto, de compradores, vendedores e transportadores, usadas exclusivamente para a análise e aprovação do cadastro</li>
                    <li>Informações comerciais (para vendedores)</li>
                    <li>Dados do veículo (para transportadores)</li>
                </ul>
                <p>A foto do rosto é um <strong>dado pessoal sensível</strong> (dado biométrico, art. 5º, II, da LGPD). Ela é comparada pela nossa equipe com a foto do documento apenas para confirmar que o cadastro foi feito pelo próprio titular, não é exibida a outros usuários e não é usada para nenhuma outra finalidade.</p>

                <p><strong>2.2 Dados de Uso:</strong></p>
                <ul>
                    <li>Histórico de transações</li>
                    <li>Propostas e negociações</li>
                    <li>Mensagens trocadas no chat da plataforma, incluindo imagens enviadas</li>
                    <li>Preferências e favoritos</li>
                    <li>Logs de acesso (endereço IP, data/hora e navegador utilizado)</li>
                    <li>Registros técnicos de erro (página em que o erro ocorreu, navegador e, se você estiver conectado, o número da sua conta), usados apenas para corrigir falhas da plataforma</li>
                </ul>
                <p>As fotos enviadas à plataforma (anúncios, chat, avaliações, comprovantes de entrega e foto de perfil) são reduzidas e têm os metadados removidos ao serem salvas, inclusive a localização (GPS) e o modelo do aparelho que muitas câmeras gravam dentro da imagem.</p>
            </div>

            <div class="legal-section">
                <h3><i class="fas fa-cog"></i> 3. Como Usamos Seus Dados e Base Legal</h3>
                <p>Utilizamos suas informações para:</p>
                <ul>
                    <li>Fornecer e melhorar nossos serviços <em>(execução de contrato)</em></li>
                    <li>Facilitar transações entre usuários <em>(execução de contrato)</em></li>
                    <li>Verificar a identidade de compradores, vendedores e transportadores com fotos de documento <em>(execução de contrato e prevenção a fraudes)</em></li>
                    <li>Confirmar, com a foto do rosto, que o cadastro foi feito pelo próprio titular <em>(dado sensível: garantia da prevenção à fraude e à segurança do titular em processos de identificação e autenticação de cadastro, art. 11, II, "g")</em></li>
                    <li>Mediar conflitos entre usuários e apurar denúncias de fraude ou abuso, inclusive com acesso às conversas do chat <em>(legítimo interesse e exercício regular de direitos)</em></li>
                    <li>Enviar notificações importantes <em>(execução de contrato)</em></li>
                    <li>Personalizar sua experiência <em>(legítimo interesse)</em></li>
                    <li>Cumprir obrigações legais e fiscais <em>(cumprimento de obrigação legal)</em></li>
                    <li>Prevenir fraudes e abusos <em>(legítimo interesse)</em></li>
                </ul>
                <p>Cada finalidade acima está associada a uma base legal prevista no Art. 7º da LGPD (ou no Art. 11, no caso do dado sensível), conforme indicado entre parênteses.</p>

                <p><strong>3.1 Acesso às conversas do chat:</strong> as conversas não são lidas de forma rotineira. Os administradores da plataforma podem acessá-las somente quando houver denúncia, disputa entre as partes de uma negociação, suspeita de fraude ou exigência legal ou judicial. Todo acesso fica restrito à equipe autorizada.</p>
            </div>

            <div class="legal-section">
                <h3><i class="fas fa-share-alt"></i> 4. Compartilhamento de Dados</h3>
                <p><strong>4.1 Compartilhamento Necessário:</strong> Seus dados são compartilhados apenas quando necessário para:</p>
                <ul>
                    <li>Concretizar transações (comprador ↔ vendedor ↔ transportador)</li>
                    <li>Cumprir ordens judiciais</li>
                    <li>Proteger nossos direitos legais</li>
                </ul>

                <p><strong>4.2 Parceiros de Serviço:</strong> Trabalhamos com os seguintes parceiros para operar a plataforma:</p>
                <ul>
                    <li><strong>Stripe:</strong> processamento de pagamentos de assinatura de vendedores. A plataforma não armazena dados de cartão de crédito — esses dados são processados diretamente pelo Stripe.</li>
                    <li><strong>Hostinger:</strong> hospedagem da plataforma e armazenamento do banco de dados.</li>
                </ul>
                <p>Todos os parceiros de serviço são contratualmente obrigados a proteger seus dados de acordo com padrões de segurança adequados.</p>
            </div>

            <div class="legal-section">
                <h3><i class="fas fa-lock"></i> 5. Segurança dos Dados</h3>
                <p>Implementamos medidas de segurança técnicas e organizacionais para proteger seus dados:</p>
                <ul>
                    <li>Senhas armazenadas com hash criptográfico (nunca em texto simples)</li>
                    <li>Conexão HTTPS obrigatória em toda a plataforma</li>
                    <li>Controle de acesso restrito a documentos de identidade, disponível somente para administradores autenticados</li>
                    <li>Registro de tentativas de acesso e bloqueio automático em caso de tentativas suspeitas de login</li>
                    <li>Registro das ações dos administradores (por exemplo, quem visualizou um documento de identidade ou abriu uma conversa, e quando), para que todo acesso a dados pessoais possa ser verificado</li>
                    <li>Backups semanais do banco de dados, guardados fora da área pública do servidor</li>
                </ul>
            </div>

            <div class="legal-section">
                <h3><i class="fas fa-calendar"></i> 6. Retenção de Dados</h3>
                <p>Mantemos seus dados pessoais apenas pelo tempo necessário para:</p>
                <ul>
                    <li>Cumprir finalidades descritas nesta política</li>
                    <li>Atender obrigações legais</li>
                    <li>Resolver disputas</li>
                    <li>Executar acordos</li>
                </ul>
                <p>Guardamos cada tipo de dado pelos prazos abaixo:</p>

                <p><strong>Fotos de documento e do rosto:</strong></p>
                <ul>
                    <li>Cadastro aprovado: mantidas enquanto a conta estiver ativa, para eventual nova verificação em caso de suspeita de fraude, e apagadas quando a conta é excluída.</li>
                    <li>Cadastro rejeitado: apagadas automaticamente, junto com os demais dados do cadastro, 30 dias após a rejeição. Esse prazo permite que você conteste a decisão.</li>
                    <li>Fotos que ficarem sem cadastro vinculado (por exemplo, quando o envio do cadastro é interrompido no meio) são separadas automaticamente e apagadas em até 30 dias.</li>
                </ul>

                <p><strong>Conversas do chat:</strong></p>
                <ul>
                    <li>Conversas abertas e nunca usadas: apagadas após 30 dias.</li>
                    <li>Conversas que todos os participantes excluíram e que não resultaram em acordo de compra: apagadas 90 dias após a última mensagem.</li>
                    <li>Imagens enviadas no chat: apagadas quando a conversa fica 12 meses sem novas mensagens. O texto da conversa é mantido, com a indicação de que a imagem foi removida.</li>
                    <li>Texto das conversas: mantido por até 5 anos após a última mensagem, porque registra os termos combinados entre as partes e pode ser necessário para resolver disputas, inclusive no prazo do Código de Defesa do Consumidor (art. 27). Depois disso, a conversa é apagada.</li>
                </ul>

                <p><strong>Outros dados:</strong></p>
                <ul>
                    <li>Propostas, acordos de compra e registros de pagamento de assinaturas: 5 anos, para fins fiscais e legais.</li>
                    <li>Logs de acesso (IP, data/hora e navegador de cada login): 6 meses, conforme o Marco Civil da Internet (Lei nº 12.965/2014, art. 15).</li>
                    <li>Registro das ações dos administradores: 1 ano, com o endereço IP parcialmente ocultado. O registro de que um pedido seu sobre dados pessoais foi atendido é mantido como comprovação desse atendimento.</li>
                    <li>Notificações do painel já lidas: 6 meses.</li>
                    <li>Registros técnicos de erro: apagados automaticamente após 30 dias. Falhas graves do sistema podem ser guardadas até a correção, sem o número da conta do usuário.</li>
                    <li>Backups do banco de dados: substituídos periodicamente; o mais antigo tem até 6 meses.</li>
                </ul>
                <p><strong>Exclusão da conta:</strong> ao excluir sua conta, seu nome, e-mail, CPF/CNPJ, endereço, telefones, dados do veículo, foto de perfil e fotos de documento são apagados ou anonimizados imediatamente. As conversas e propostas das quais você participou continuam disponíveis para a outra parte da negociação, que também tem direito a esse histórico, mas sem os seus dados de identificação.</p>
            </div>

            <div class="legal-section">
                <h3><i class="fas fa-user-cog"></i> 7. Seus Direitos</h3>
                <p>De acordo com a LGPD, você tem direito a:</p>
                <ul>
                    <li><strong>Acesso:</strong> Saber que dados temos sobre você</li>
                    <li><strong>Correção:</strong> Retificar dados incompletos ou desatualizados</li>
                    <li><strong>Exclusão:</strong> Solicitar a eliminação de seus dados</li>
                    <li><strong>Portabilidade:</strong> Receber seus dados em formato estruturado</li>
                    <li><strong>Revogação:</strong> Retirar consentimento a qualquer momento</li>
                    <li><strong>Informação sobre compartilhamento:</strong> Saber com quem seus dados são compartilhados</li>
                </ul>
                <p>Você mesmo pode corrigir seus dados e excluir sua conta a qualquer momento, pela opção <strong>"Apagar minha conta"</strong> na página de perfil do seu painel. Para os demais direitos, entre em contato pelo e-mail informado na seção 13.</p>
            </div>

            <div class="legal-section">
                <h3><i class="fas fa-cookie"></i> 8. Cookies e Tecnologias Similares</h3>
                <p>Utilizamos apenas o mínimo necessário para a plataforma funcionar:</p>
                <ul>
                    <li><strong>Cookie de sessão (essencial):</strong> mantém você conectado enquanto navega. Não guarda dados pessoais, apenas um identificador aleatório de sessão, e é apagado quando você fecha o navegador. Base legal: execução do contrato e legítimo interesse (art. 7º, V e IX, da LGPD).</li>
                    <li><strong>Armazenamento local do navegador (funcional):</strong> registra apenas se um aviso informativo já foi exibido, para que ele não apareça novamente. Não contém dados pessoais e não é enviado aos nossos servidores.</li>
                </ul>
                <p><strong>Não utilizamos</strong> cookies de publicidade, de rastreamento ou de análise de comportamento (como Google Analytics ou pixels de redes sociais), nem compartilhamos dados de navegação com anunciantes.</p>
                <p>Para funcionar, a plataforma carrega arquivos ou consulta serviços de terceiros: Google Fonts (fontes), Cloudflare cdnjs e jsDelivr (ícones e bibliotecas, como a de assinatura na confirmação de entrega), Unsplash (imagens da página inicial), ViaCEP (preenchimento do endereço a partir do CEP digitado) e IBGE (lista de cidades). Os links "ver no mapa" abrem o Google Maps somente quando você clica neles. Como em qualquer acesso a um site, esses serviços recebem dados técnicos da conexão, como endereço IP e tipo de navegador, mas não gravam cookies pela nossa plataforma. O pagamento de assinaturas é feito na página do Stripe, que segue sua própria política de cookies.</p>
                <p>Você pode bloquear ou apagar cookies nas configurações do seu navegador. Note que bloquear o cookie de sessão impede que você permaneça conectado à plataforma.</p>
                <p>Caso passemos a utilizar cookies não essenciais no futuro, esta política será atualizada e solicitaremos o seu consentimento antes de ativá-los.</p>
            </div>

            <div class="legal-section">
                <h3><i class="fas fa-exchange-alt"></i> 9. Transferência Internacional</h3>
                <p>Seus dados são processados e armazenados primariamente no Brasil. No entanto, o processamento de pagamentos de assinatura é feito pelo Stripe, empresa com infraestrutura nos Estados Unidos, o que configura transferência internacional de dados (nome, e-mail e metadados da transação — nunca dados de cartão, que vão direto pro Stripe sem passar pelo nosso servidor).</p>
                <p>Essa transferência é feita com base em cláusulas contratuais e mecanismos de proteção do próprio Stripe, empresa certificada e em conformidade com padrões internacionais de proteção de dados (incluindo GDPR europeu, com exigências equivalentes ou superiores às da LGPD).</p>
            </div>

            <div class="legal-section">
                <h3><i class="fas fa-child"></i> 10. Proteção de Menores</h3>
                <p>Nossos serviços são destinados exclusivamente a maiores de 18 anos. O cadastro na plataforma não está disponível para menores de idade, mesmo com autorização de responsável legal. Não coletamos intencionalmente dados de menores de 18 anos. Se tomarmos conhecimento de cadastro feito por um menor, a conta será suspensa e os dados excluídos.</p>
            </div>

            <div class="legal-section">
                <h3><i class="fas fa-triangle-exclamation"></i> 11. Notificação de Incidentes de Segurança</h3>
                <p>Em caso de incidente de segurança que possa acarretar risco ou dano relevante aos titulares dos dados, comunicaremos o fato à Autoridade Nacional de Proteção de Dados (ANPD) e aos titulares afetados, conforme exigido pelo Art. 48 da LGPD, informando a natureza dos dados afetados, as medidas técnicas adotadas e as recomendações ao titular.</p>
            </div>

            <div class="legal-section">
                <h3><i class="fas fa-pencil-alt"></i> 12. Alterações nesta Política</h3>
                <p>Podemos atualizar esta política periodicamente. Notificaremos sobre mudanças significativas através de email ou aviso na plataforma. O uso continuado após alterações constitui aceitação da nova versão.</p>
            </div>

            <div class="legal-section">
                <h3><i class="fas fa-envelope"></i> 13. Contato do Encarregado</h3>
                <p>Para exercer seus direitos ou dúvidas sobre privacidade, entre em contato com nosso Encarregado de Dados:</p>
                <ul>
                    <li><strong>Email:</strong> privacidade@encontreocampo.com.br</li>
                    <li><strong>Endereço:</strong> Jundiaí, São Paulo, Brasil</li>
                    <li><strong>Prazo de Resposta:</strong> até 15 dias corridos a partir do pedido (art. 19, II, da LGPD)</li>
                </ul>
            </div>

            <div class="acceptance-section">
                <div class="acceptance-box">
                    <i class="fas fa-user-shield"></i>
                    <h4>Transparência e Confiança</h4>
                    <p>Estamos comprometidos em proteger sua privacidade e ser transparentes sobre como usamos seus dados.</p>
                </div>
            </div>
        </div>
    </main>

    <!-- Modal de Login -->
    <div id="loginModal" class="modal">
        <div class="modal-content">
            <span class="modal-close">&times;</span>
            <h3>Acesso à Plataforma</h3>
            <p>Faça login para acessar todas as funcionalidades</p>

            <form action="login" method="POST">
                <div class="form-group">
                    <label for="modal-email">Email</label>
                    <input type="email" id="modal-email" name="email" required>
                </div>
                <div class="form-group">
                    <label for="modal-password">Senha</label>
                    <input type="password" id="modal-password" name="password" required>
                </div>
                <button type="submit" class="btn btn-primary">Entrar</button>
                <div class="registro-link">
                    Não tem conta? <a href="../index#contato" target="_blank">Registre-se</a>
                </div>
            </form>
        </div>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        // Modal functionality
        const modal = document.getElementById('loginModal');
        const closeButton = document.querySelector('.modal-close');

        function openModal(e) {
            e.preventDefault();
            modal.style.display = 'block';
        }

        document.querySelectorAll('.open-login-modal').forEach(element => {
            element.addEventListener('click', openModal);
        });

        if (closeButton) {
            closeButton.onclick = function() {
                modal.style.display = 'none';
            }
        }

        window.onclick = function(event) {
            if (event.target === modal) {
                modal.style.display = 'none';
            }
        }

        // Navbar scroll behavior
        window.addEventListener('scroll', function() {
            const navbar = document.querySelector('.navbar');
            if (navbar && window.scrollY > 50) {
                navbar.style.backgroundColor = 'rgba(255, 255, 255, 0.95)';
                navbar.style.backdropFilter = 'blur(10px)';
                navbar.style.boxShadow = '0 2px 10px rgba(0,0,0,0.05)';
            } else if (navbar) {
                navbar.style.backgroundColor = 'var(--white)';
                navbar.style.backdropFilter = 'none';
                navbar.style.boxShadow = 'none';
            }
        });
    });
    </script>
</body>
</html>