<?php
// Incluir a conexão
require_once __DIR__ . '/../conexao.php'; 
csrfExigirNoLink(); // ação por link: só com o ?csrf= da sessão (csrf_functions.php)
require_once __DIR__ . '/includes/toast.php';
require_once __DIR__ . '/../functions/auditoria_functions.php';
// Redireciona se não for um admin logado

if (!isset($_SESSION['usuario_tipo']) || $_SESSION['usuario_tipo'] !== 'admin') {
    if (isset($_SESSION['usuario_id'])) { // logado com outro perfil: fica na auditoria
        require_once __DIR__ . '/../functions/auditoria_functions.php';
        auditoriaAcessoNegado('admin');
    }
    header("Location: ../index");
    exit;
}



// Iniciar conexão com o Banco de Dados
$database = new Database();
$conn = $database->getConnection();

// Verificar se a conexão falhou
if (!$conn) {
    adminToast('erro', 'Falha na conexão', 'Não foi possível conectar ao banco de dados. Tente novamente.');
    header('Location: dashboard');
    exit;
}

// 1. COLETAR E VALIDAR DADOS
$solicitacao_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$acao = filter_input(INPUT_GET, 'acao');
$admin_id = $_SESSION['usuario_id'] ?? 1; 

if ($solicitacao_id === null || $solicitacao_id === false || !in_array($acao, ['aprovar', 'rejeitar'])) {
    adminToast('erro', 'Solicitação inválida', 'Os dados da solicitação não foram reconhecidos.');
    header('Location: dashboard');
    exit;
}

$novo_status = ($acao === 'aprovar') ? 'aprovado' : 'rejeitado';

/**
 * Único e-mail automático sobre o cadastro: avisa a pessoa que a solicitação foi
 * aprovada ou recusada. Sai depois de a página do admin ser liberada (o SMTP pode
 * demorar alguns segundos) e uma falha no envio só vai para o log.
 */
function avisarResultadoCadastroPorEmail(string $email, string $nome, string $tipo, bool $aprovado): void
{
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return;
    }
    session_write_close(); // o aviso (toast) do admin já fica gravado
    if (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } elseif (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    try {
        require_once __DIR__ . '/../../includes/send_notification.php';
        $papel = ['comprador' => 'comprador', 'vendedor' => 'vendedor', 'transportador' => 'transportador'][$tipo] ?? 'usuário';
        if ($aprovado) {
            $assunto = 'Seu cadastro foi aprovado';
            $texto = 'Boa notícia: seu cadastro como <strong>' . $papel . '</strong> no Encontre o Campo foi aprovado. '
                . 'Você já pode entrar com o e-mail e a senha que cadastrou.<br><br>'
                . '<a href="https://encontreocampo.com.br/login" style="display:inline-block;padding:12px 30px;background:#4CAF50;color:#fff;text-decoration:none;border-radius:5px">Entrar no Encontre o Campo</a>';
        } else {
            $assunto = 'Seu cadastro não foi aprovado';
            $texto = 'Analisamos sua solicitação de cadastro como <strong>' . $papel . '</strong> no Encontre o Campo e, desta vez, ela não foi aprovada. '
                . 'Os documentos enviados serão apagados dos nossos registros em até 30 dias.<br><br>'
                . 'Se acha que houve algum engano, fale com a gente em '
                . '<a href="mailto:suporte@encontreocampo.com.br">suporte@encontreocampo.com.br</a>.';
        }
        if (!enviarEmailNotificacao($email, $nome, $assunto, $texto)) {
            error_log("Cadastro {$tipo}: e-mail de " . ($aprovado ? 'aprovação' : 'recusa') . ' não foi enviado');
        }
    } catch (Throwable $e) {
        error_log('Cadastro: falha ao enviar o e-mail de resultado: ' . $e->getMessage());
    }
}

// 2. FUNÇÃO DE LIMPEZA E MAPEAMENTO (Corrigida)
function map_data_to_columns($data, $tipo_usuario) {
    $map = [];
    
    // Lista de campos que NÃO devem ser mapeados para as tabelas específicas
    $exclude_keys = [
        'senha_hash', 'message', 'nome', 'email', 'tipo_solicitacao',
        'name', 'subject', 'tipo_pessoa_comprador'
    ]; 
    
    // Adiciona campos específicos por tipo que devem ser excluídos
    $exclude_by_type = [
        'comprador' => ['estadoVendedor', 'nomeComercialVendedor', 'cpfCnpjVendedor', 
                       'cipVendedor', 'telefone1Vendedor', 'telefone2Vendedor',
                       'planoVendedor', 'cepVendedor', 'ruaVendedor', 'numeroVendedor',
                       'complementoVendedor', 'estadoVendedor', 'cidadeVendedor',
                       'telefoneTransportador', 'numeroANTT', 'placaVeiculo',
                       'modeloVeiculo', 'descricaoVeiculo', 'estadoTransportador', 'cidadeTransportador'],
        'vendedor' => ['tipoPessoaComprador', 'cpfCnpjComprador', 'nomeComercialComprador',
                      'cipComprador', 'telefone1Comprador', 'telefone2Comprador',
                      'planoComprador', 'cepComprador', 'ruaComprador', 'numeroComprador',
                      'complementoComprador', 'estadoComprador', 'cidadeComprador',
                      'telefoneTransportador', 'numeroANTT', 'placaVeiculo',
                      'modeloVeiculo', 'descricaoVeiculo', 'estadoTransportador', 'cidadeTransportador'],
        'transportador' => ['tipoPessoaComprador', 'cpfCnpjComprador', 'nomeComercialComprador',
                           'cipComprador', 'telefone1Comprador', 'telefone2Comprador',
                           'planoComprador', 'cepComprador', 'ruaComprador', 'numeroComprador',
                           'complementoComprador', 'estadoComprador', 'cidadeComprador',
                           'nomeComercialVendedor', 'cpfCnpjVendedor', 'cipVendedor',
                           'telefone1Vendedor', 'telefone2Vendedor', 'planoVendedor',
                           'cepVendedor', 'ruaVendedor', 'numeroVendedor', 'complementoVendedor',
                           'estadoVendedor', 'cidadeVendedor']
    ];
    
    // Adiciona campos específicos do tipo à lista de exclusão
    if (isset($exclude_by_type[$tipo_usuario])) {
        $exclude_keys = array_merge($exclude_keys, $exclude_by_type[$tipo_usuario]);
    }
    
    // Mapeamento específico de campos baseado no tipo de usuário
    $prefix_map = [
        'comprador' => 'Comprador',
        'vendedor' => 'Vendedor',
        'transportador' => 'Transportador'
    ];
    
    $prefix = $prefix_map[$tipo_usuario] ?? '';
    
    foreach ($data as $key => $value) {
        // Verifica se o campo deve ser excluído
        if (in_array($key, $exclude_keys) || empty($value)) {
            continue;
        }

        // Remove apenas o prefixo específico do tipo de usuário
        $cleaned_key = $key;
        if (!empty($prefix) && strpos($cleaned_key, $prefix) !== false) {
            $cleaned_key = str_replace($prefix, '', $cleaned_key);
        }
        
        // Remove outros prefixos conhecidos
        $prefixes_to_remove = ['Comprador', 'Vendedor', 'Transportador'];
        foreach ($prefixes_to_remove as $p) {
            if (strpos($cleaned_key, $p) !== false) {
                $cleaned_key = str_replace($p, '', $cleaned_key);
            }
        }
        
        // Converte de camelCase para snake_case
        $cleaned_key = preg_replace('/(?<!^)([A-Z])/', '_$1', $cleaned_key);
        $cleaned_key = strtolower($cleaned_key);
        
        // Tratamento especial para campos conhecidos
        if ($cleaned_key === 'a_n_t_t' || $cleaned_key === 'antt') {
            $cleaned_key = 'numero_antt';
        }
        
        // Garante que cpfCnpj seja mapeado para cpf_cnpj
        if ($cleaned_key === 'cpf_cnpj') {
            $cleaned_key = 'cpf_cnpj';
        }
        
        // Trata tipo_pessoa para comprador
        if ($tipo_usuario === 'comprador' && $cleaned_key === 'tipo_pessoa') {
            $cleaned_key = 'tipo_pessoa';
        }
        
        $map[$cleaned_key] = $value;
    }
    
    return $map;
}

// 3. INÍCIO DA TRANSAÇÃO
try {
    $conn->beginTransaction();

    // Código para REJEITAR
    if ($acao === 'rejeitar') {
        $stmt_nome = $conn->prepare("SELECT nome, email, tipo_solicitacao FROM solicitacoes_cadastro WHERE id = :id");
        $stmt_nome->bindParam(':id', $solicitacao_id, PDO::PARAM_INT);
        $stmt_nome->execute();
        $rejeitada = $stmt_nome->fetch(PDO::FETCH_ASSOC) ?: ['nome' => 'O usuário', 'email' => '', 'tipo_solicitacao' => ''];

        $sql_update = "UPDATE solicitacoes_cadastro SET status = :status, data_analise = NOW() WHERE id = :id AND status = 'pendente'";
        $stmt_update = $conn->prepare($sql_update);
        $stmt_update->bindParam(':status', $novo_status);
        $stmt_update->bindParam(':id', $solicitacao_id, PDO::PARAM_INT);
        $stmt_update->execute();

        if ($stmt_update->rowCount() === 0) {
            throw new Exception("Esta solicitação já tinha sido analisada.");
        }

        $conn->commit();
        registrarAuditoria('cadastro_rejeitado', "Rejeitou o cadastro de {$rejeitada['nome']}"
            . ($rejeitada['tipo_solicitacao'] ? " ({$rejeitada['tipo_solicitacao']})" : ''), 'solicitacao', $solicitacao_id);
        adminToast(
            'rejeitado',
            'Cadastro rejeitado',
            "O cadastro de {$rejeitada['nome']}" . ($rejeitada['tipo_solicitacao'] ? " ({$rejeitada['tipo_solicitacao']})" : '')
                . ' foi rejeitado. Os documentos serão apagados em 30 dias. A pessoa recebe um e-mail avisando.'
        );
        header('Location: dashboard');
        avisarResultadoCadastroPorEmail((string) $rejeitada['email'], (string) $rejeitada['nome'], (string) $rejeitada['tipo_solicitacao'], false);
        exit;
    }

    // 3.2. Se for APROVAR:

    // 3.2.1. Busca os dados da solicitação
    $sql_fetch = "SELECT id, nome, email, tipo_solicitacao, dados_json FROM solicitacoes_cadastro WHERE id = :id AND status = 'pendente'";
    $stmt_fetch = $conn->prepare($sql_fetch);
    $stmt_fetch->bindParam(':id', $solicitacao_id, PDO::PARAM_INT);
    $stmt_fetch->execute();
    $solicitacao = $stmt_fetch->fetch(PDO::FETCH_ASSOC);

    if (!$solicitacao) {
        throw new Exception("Solicitação de ID $solicitacao_id não encontrada ou já processada.");
    }
    
    $dados_json = json_decode($solicitacao['dados_json'], true);
    $tipo_usuario = $solicitacao['tipo_solicitacao'];
    $email = $solicitacao['email'];
    $senha_hash = $dados_json['senha_hash'] ?? null;

    if (!$senha_hash) {
        throw new Exception("Erro: Senha criptografada não encontrada no JSON da solicitação.");
    }

    // VERIFICAR SE O EMAIL JÁ EXISTE NA TABELA USUARIOS
    $sql_check_email = "SELECT id, tipo FROM usuarios WHERE email = :email";
    $stmt_check = $conn->prepare($sql_check_email);
    $stmt_check->bindParam(':email', $email);
    $stmt_check->execute();

    if ($stmt_check->rowCount() > 0) {
        // Email já existe, vamos apenas atualizar a solicitação
        $usuario_existente = $stmt_check->fetch(PDO::FETCH_ASSOC);
        // Nunca transformar a conta master (dono do sistema) em outro tipo
        if ($usuario_existente['tipo'] === 'master') {
            throw new Exception("Este e-mail pertence a uma conta que não pode ser alterada. Rejeite a solicitação.");
        }
        $novo_usuario_id = $usuario_existente['id'];
        
        // Atualizar o usuário existente
        $sql_update_user = "UPDATE usuarios SET tipo = :tipo, status = 'ativo', nome = :nome WHERE id = :id";
        $stmt_update_user = $conn->prepare($sql_update_user);
        $stmt_update_user->bindParam(':tipo', $tipo_usuario);
        $stmt_update_user->bindParam(':nome', $solicitacao['nome']);
        $stmt_update_user->bindParam(':id', $novo_usuario_id, PDO::PARAM_INT);
        
        if (!$stmt_update_user->execute()) {
            throw new Exception("Erro ao atualizar usuário existente: " . implode(", ", $stmt_update_user->errorInfo()));
        }
        
        // Verificar se já existe registro na tabela específica
        $plural_mapping = [
            'comprador' => 'compradores',
            'vendedor' => 'vendedores',
            'transportador' => 'transportadores'
        ];
        
        $tabela_especifica = $plural_mapping[$tipo_usuario];
        $sql_check_especifico = "SELECT id FROM {$tabela_especifica} WHERE usuario_id = :usuario_id";
        $stmt_check_especifico = $conn->prepare($sql_check_especifico);
        $stmt_check_especifico->bindParam(':usuario_id', $novo_usuario_id, PDO::PARAM_INT);
        $stmt_check_especifico->execute();
        
        if ($stmt_check_especifico->rowCount() > 0) {
            // Já existe registro na tabela específica, fazer UPDATE
            $dados_para_inserir = map_data_to_columns($dados_json, $tipo_usuario);
            
            // DEBUG: Log dos dados mapeados
            error_log("Dados mapeados para UPDATE $tipo_usuario: " . print_r($dados_para_inserir, true));
            
            // Remove campos que não existem na tabela
            $colunas_validas = [
                'comprador' => ['tipo_pessoa', 'nome_comercial', 'cpf_cnpj', 'cip', 'cep', 'rua', 
                               'numero', 'complemento', 'estado', 'cidade', 'telefone1', 'telefone2', 'plano'],
                'vendedor' => ['tipo_pessoa', 'nome_comercial', 'cpf_cnpj', 'razao_social', 'cip', 'cep', 'rua',
                              'numero', 'complemento', 'estado', 'cidade', 'telefone1', 'telefone2', 'plano'],
                'transportador' => ['nome_comercial', 'telefone', 'antt', 'numero_antt', 'placa_veiculo',
                                   'modelo_veiculo', 'descricao_veiculo', 'estado', 'cidade', 'plano']
            ];
            
            $colunas_permitidas = $colunas_validas[$tipo_usuario] ?? [];
            $dados_filtrados = [];
            
            foreach ($dados_para_inserir as $key => $value) {
                if (in_array($key, $colunas_permitidas)) {
                    $dados_filtrados[$key] = $value;
                }
            }
            
            // Se não houver dados válidos após filtragem
            if (empty($dados_filtrados)) {
                throw new Exception("Nenhum dado válido para atualizar na tabela $tabela_especifica.");
            }
            
            // Constrói a query UPDATE
            $update_fields = [];
            foreach ($dados_filtrados as $key => $value) {
                $update_fields[] = "$key = :$key";
            }
            
            $sql_update_especifico = "UPDATE {$tabela_especifica} SET " . implode(', ', $update_fields) . " WHERE usuario_id = :usuario_id";
            $stmt_update_especifico = $conn->prepare($sql_update_especifico);
            
            // Bind dos parâmetros
            foreach ($dados_filtrados as $key => $value) {
                $stmt_update_especifico->bindValue(':' . $key, $value);
            }
            $stmt_update_especifico->bindParam(':usuario_id', $novo_usuario_id, PDO::PARAM_INT);
            
            if (!$stmt_update_especifico->execute()) {
                $errorInfo = $stmt_update_especifico->errorInfo();
                throw new Exception("Erro ao atualizar na tabela $tabela_especifica: " . $errorInfo[2]);
            }
        } else {
            // Não existe registro na tabela específica, fazer INSERT
            $dados_para_inserir = map_data_to_columns($dados_json, $tipo_usuario);
            $dados_para_inserir['usuario_id'] = $novo_usuario_id;
            
            // Validação de campos obrigatórios
            if ($tipo_usuario === 'vendedor') {
                if (!isset($dados_para_inserir['cpf_cnpj']) || empty($dados_para_inserir['cpf_cnpj'])) {
                    // Tenta encontrar o campo com nomes alternativos
                    $cpf_cnpj_keys = ['cpfCnpjVendedor', 'cpfCnpj', 'cpf_cnpj'];
                    foreach ($cpf_cnpj_keys as $key) {
                        if (isset($dados_json[$key]) && !empty($dados_json[$key])) {
                            $dados_para_inserir['cpf_cnpj'] = $dados_json[$key];
                            break;
                        }
                    }
                    
                    if (!isset($dados_para_inserir['cpf_cnpj']) || empty($dados_para_inserir['cpf_cnpj'])) {
                        throw new Exception("Campo obrigatório 'cpf_cnpj' não encontrado para vendedor.");
                    }
                }
            }
            
            // Filtra apenas colunas válidas para a tabela
            $colunas_validas = [
                'comprador' => ['usuario_id', 'tipo_pessoa', 'nome_comercial', 'cpf_cnpj', 'cip', 'cep', 'rua', 
                               'numero', 'complemento', 'estado', 'cidade', 'telefone1', 'telefone2', 'plano'],
                'vendedor' => ['usuario_id', 'tipo_pessoa', 'nome_comercial', 'cpf_cnpj', 'razao_social', 'cip', 'cep', 'rua',
                              'numero', 'complemento', 'estado', 'cidade', 'telefone1', 'telefone2', 'plano'],
                'transportador' => ['usuario_id', 'nome_comercial', 'telefone', 'antt', 'numero_antt', 'placa_veiculo',
                                   'modelo_veiculo', 'descricao_veiculo', 'estado', 'cidade', 'plano']
            ];
            
            $colunas_permitidas = $colunas_validas[$tipo_usuario] ?? [];
            $dados_filtrados = [];
            
            foreach ($dados_para_inserir as $key => $value) {
                if (in_array($key, $colunas_permitidas)) {
                    $dados_filtrados[$key] = $value;
                }
            }
            
            if (empty($dados_filtrados)) {
                throw new Exception("Nenhum dado válido para inserir na tabela $tabela_especifica.");
            }
            
            // Constrói a query de forma dinâmica
            $colunas = implode(', ', array_keys($dados_filtrados));
            $placeholders = ':' . implode(', :', array_keys($dados_filtrados));
            
            $sql_especifico = "INSERT INTO {$tabela_especifica} ({$colunas}) VALUES ({$placeholders})";
            $stmt_especifico = $conn->prepare($sql_especifico);
            
            // Bind dos parâmetros
            foreach ($dados_filtrados as $key => $value) {
                $stmt_especifico->bindValue(':' . $key, $value);
            }
            
            if (!$stmt_especifico->execute()) {
                $errorInfo = $stmt_especifico->errorInfo();
                throw new Exception("Erro ao inserir na tabela $tabela_especifica: " . $errorInfo[2]);
            }
        }
        
    } else {
        // Email não existe, criar novo usuário
        // 3.2.2. INSERIR NA TABELA 'USUARIOS'
        $sql_user = "INSERT INTO usuarios (nome, email, senha, tipo, status) 
                     VALUES (:nome, :email, :senha, :tipo, 'ativo')";
        $stmt_user = $conn->prepare($sql_user);
        $stmt_user->bindParam(':nome', $solicitacao['nome']);
        $stmt_user->bindParam(':email', $solicitacao['email']);
        $stmt_user->bindParam(':senha', $senha_hash);
        $stmt_user->bindParam(':tipo', $tipo_usuario);
        
        if (!$stmt_user->execute()) {
            throw new Exception("Erro ao criar usuário: " . implode(", ", $stmt_user->errorInfo()));
        }
        
        $novo_usuario_id = $conn->lastInsertId();

        // 3.2.3. INSERIR NAS TABELAS ESPECÍFICAS
        $plural_mapping = [
            'comprador' => 'compradores',
            'vendedor' => 'vendedores',
            'transportador' => 'transportadores'
        ];
        
        if (!isset($plural_mapping[$tipo_usuario])) {
            throw new Exception("Tipo de usuário inválido para aprovação: " . $tipo_usuario);
        }
        
        $tabela_especifica = $plural_mapping[$tipo_usuario];
        $dados_para_inserir = map_data_to_columns($dados_json, $tipo_usuario);
        $dados_para_inserir['usuario_id'] = $novo_usuario_id;
        
        // DEBUG: Log dos dados mapeados
        error_log("Dados mapeados para INSERT $tipo_usuario: " . print_r($dados_para_inserir, true));
        
        // Validação de campos obrigatórios
        if ($tipo_usuario === 'vendedor') {
            if (!isset($dados_para_inserir['cpf_cnpj']) || empty($dados_para_inserir['cpf_cnpj'])) {
                // Tenta encontrar o campo com nomes alternativos
                $cpf_cnpj_keys = ['cpfCnpjVendedor', 'cpfCnpj', 'cpf_cnpj'];
                foreach ($cpf_cnpj_keys as $key) {
                    if (isset($dados_json[$key]) && !empty($dados_json[$key])) {
                        $dados_para_inserir['cpf_cnpj'] = $dados_json[$key];
                        break;
                    }
                }
                
                if (!isset($dados_para_inserir['cpf_cnpj']) || empty($dados_para_inserir['cpf_cnpj'])) {
                    throw new Exception("Campo obrigatório 'cpf_cnpj' não encontrado para vendedor.");
                }
            }
        }
        
        // Filtra apenas colunas válidas para a tabela
        $colunas_validas = [
            'comprador' => ['usuario_id', 'tipo_pessoa', 'nome_comercial', 'cpf_cnpj', 'cip', 'cep', 'rua', 
                           'numero', 'complemento', 'estado', 'cidade', 'telefone1', 'telefone2', 'plano'],
            'vendedor' => ['usuario_id', 'tipo_pessoa', 'nome_comercial', 'cpf_cnpj', 'razao_social', 'cip', 'cep', 'rua',
                          'numero', 'complemento', 'estado', 'cidade', 'telefone1', 'telefone2', 'plano'],
            'transportador' => ['usuario_id', 'nome_comercial', 'telefone', 'antt', 'numero_antt', 'placa_veiculo',
                               'modelo_veiculo', 'descricao_veiculo', 'estado', 'cidade', 'plano']
        ];
        
        $colunas_permitidas = $colunas_validas[$tipo_usuario] ?? [];
        $dados_filtrados = [];
        
        foreach ($dados_para_inserir as $key => $value) {
            if (in_array($key, $colunas_permitidas)) {
                $dados_filtrados[$key] = $value;
            }
        }
        
        if (empty($dados_filtrados)) {
            throw new Exception("Nenhum dado válido para inserir na tabela $tabela_especifica.");
        }
        
        // Constrói a query de forma dinâmica
        $colunas = implode(', ', array_keys($dados_filtrados));
        $placeholders = ':' . implode(', :', array_keys($dados_filtrados));
        
        $sql_especifico = "INSERT INTO {$tabela_especifica} ({$colunas}) VALUES ({$placeholders})";
        $stmt_especifico = $conn->prepare($sql_especifico);
        
        // Bind dos parâmetros
        foreach ($dados_filtrados as $key => $value) {
            $stmt_especifico->bindValue(':' . $key, $value);
        }
        
        if (!$stmt_especifico->execute()) {
            $errorInfo = $stmt_especifico->errorInfo();
            throw new Exception("Erro ao inserir na tabela $tabela_especifica: " . $errorInfo[2]);
        }
    }

    // 3.2.4. ATUALIZAR STATUS DA SOLICITAÇÃO
    $sql_update_sol = "UPDATE solicitacoes_cadastro SET status = :status, data_analise = NOW(), usuario_id = :usuario_id 
                       WHERE id = :id";
    $stmt_update_sol = $conn->prepare($sql_update_sol);
    $stmt_update_sol->bindParam(':status', $novo_status);
    $stmt_update_sol->bindParam(':usuario_id', $novo_usuario_id, PDO::PARAM_INT);
    $stmt_update_sol->bindParam(':id', $solicitacao_id, PDO::PARAM_INT);
    
    if (!$stmt_update_sol->execute()) {
        throw new Exception("Erro ao atualizar status da solicitação.");
    }
    
    // 3.2.5. REGISTRAR AÇÃO DO ADMIN 
    $acao_desc = "Aprovou cadastro de $tipo_usuario (ID: $novo_usuario_id)";
    $sql_acao = "INSERT INTO admin_acoes (admin_id, acao, tabela_afetada, registro_id) 
                 VALUES (:admin_id, :acao, 'usuarios', :registro_id)";
    $stmt_acao = $conn->prepare($sql_acao);
    $stmt_acao->bindParam(':admin_id', $admin_id, PDO::PARAM_INT);
    $stmt_acao->bindParam(':acao', $acao_desc);
    $stmt_acao->bindParam(':registro_id', $novo_usuario_id, PDO::PARAM_INT);
    
    if (!$stmt_acao->execute()) {
        throw new Exception("Erro ao registrar ação do admin.");
    }

    // 3.2.6. FINALIZAR TRANSAÇÃO
    $conn->commit();
    registrarAuditoria('cadastro_aprovado', "Aprovou o cadastro de {$solicitacao['nome']} ({$tipo_usuario})", 'usuario', $novo_usuario_id);
    adminToast(
        'aprovado',
        'Cadastro aprovado',
        "{$solicitacao['nome']} já pode acessar a plataforma como {$tipo_usuario}. Um e-mail avisando foi enviado."
    );
    header('Location: dashboard');
    avisarResultadoCadastroPorEmail((string) $solicitacao['email'], (string) $solicitacao['nome'], (string) $tipo_usuario, true);

} catch (Exception $e) {
    // 4. EM CASO DE ERRO, REVERTER TUDO
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    error_log("Erro em processar_admin_acao: " . $e->getMessage());
    error_log('admin/processar_admin_acao: ' . $e->getMessage());
    adminToast('erro', 'Não foi possível concluir', 'Tente novamente. Se continuar, avise o suporte técnico.');
    header('Location: dashboard');
}

exit;
?>