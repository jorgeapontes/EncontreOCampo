<?php
// src/scripts/mover_documentos_privados.php
// Move as fotos de rosto/documento de public_html/uploads/documentos (onde
// qualquer pessoa com o link conseguia abrir) para a pasta privada
// PASTA_DOCUMENTOS, fora do alcance do navegador. Rodar uma vez no deploy.
//
// O banco NÃO muda: usuarios.foto_* continua "uploads/documentos/<nome>" e o
// sistema acha o arquivo pelo nome (documentoCaminhoFisico, em privado.php).
//
// Uso (via SSH, a partir de public_html):
//   php src/scripts/mover_documentos_privados.php            -> só simula
//   php src/scripts/mover_documentos_privados.php --aplicar  -> move de verdade
// Pode rodar de novo sem problema: o que já foi movido é ignorado.

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Acesso negado. Este script só pode ser executado via linha de comando.');
}

require_once __DIR__ . '/../conexao.php';

$aplicar = in_array('--aplicar', $argv, true);
$origem = dirname(__DIR__, 2) . '/uploads/documentos';
$destino = PASTA_DOCUMENTOS;

if (!is_dir($origem)) {
    echo "Nada a mover: $origem não existe.\n";
    exit(0);
}

$arquivos = array_values(array_filter(
    glob($origem . '/*') ?: [],
    fn ($f) => is_file($f) && basename($f) !== '.htaccess'
));

echo ($aplicar ? 'Movendo' : 'Simulando (nada será alterado)') . ': ' . count($arquivos) . " arquivo(s)\n";
echo "  de:   $origem\n  para: $destino\n";

if ($aplicar && !is_dir($destino) && !mkdir($destino, 0750, true)) {
    echo "ERRO: não foi possível criar $destino\n";
    exit(1);
}

$movidos = 0;
$falhas = 0;
foreach ($arquivos as $arquivo) {
    $nome = basename($arquivo);
    $alvo = $destino . '/' . $nome;

    if (is_file($alvo)) {
        // Já existe no destino: só remove a cópia pública se for idêntica
        if (hash_file('sha256', $alvo) === hash_file('sha256', $arquivo)) {
            if ($aplicar) {
                @unlink($arquivo);
            }
            $movidos++;
        } else {
            echo "  ! $nome já existe no destino com conteúdo diferente — não mexi.\n";
            $falhas++;
        }
        continue;
    }

    if (!$aplicar) {
        $movidos++;
        continue;
    }
    // rename() entre pastas do mesmo disco é instantâneo; se não der, copia e confere
    if (@rename($arquivo, $alvo) || (copy($arquivo, $alvo) && hash_file('sha256', $alvo) === hash_file('sha256', $arquivo) && unlink($arquivo))) {
        @chmod($alvo, 0640);
        $movidos++;
    } else {
        echo "  ! Falha ao mover $nome\n";
        $falhas++;
    }
}

echo ($aplicar ? 'Movidos' : 'Seriam movidos') . ": $movidos | falhas: $falhas\n";

// Conferência: todo documento citado no banco tem que ser encontrado
$db = (new Database())->getConnection();
$faltando = 0;
$total = 0;
$stmt = $db->query("SELECT id, foto_rosto, foto_documento_frente, foto_documento_verso FROM usuarios");
while ($u = $stmt->fetch(PDO::FETCH_ASSOC)) {
    foreach (['foto_rosto', 'foto_documento_frente', 'foto_documento_verso'] as $coluna) {
        if (empty($u[$coluna])) {
            continue;
        }
        $total++;
        if (!documentoCaminhoFisico($u[$coluna])) {
            $faltando++;
            echo "  ? usuário {$u['id']} ($coluna): arquivo não encontrado em nenhuma pasta\n";
        }
    }
}
echo "Conferência: $total documento(s) no banco, " . ($total - $faltando) . " encontrado(s)" . ($faltando ? ", $faltando sem arquivo" : '') . ".\n";
if (!$aplicar) {
    echo "Para mover de verdade, rode novamente com --aplicar.\n";
}
exit($falhas > 0 ? 1 : 0);
