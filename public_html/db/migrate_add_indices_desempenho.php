<?php
// Só via linha de comando: este diretório fica dentro do public_html.
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Acesso negado.');
}
// Script de migração 011: índices compostos de desempenho.
// Uso: php db/migrate_add_indices_desempenho.php
// Pode ser executado mais de uma vez: índices que já existem são ignorados.

require_once __DIR__ . '/../src/conexao.php';

$database = new Database();
$db = $database->getConnection();

if (!$db) {
    echo "Erro: não foi possível conectar ao banco. Verifique as credenciais em src/conexao.php\n";
    exit(1);
}

// Mantenha esta lista igual à de migrations/011_add_indices_desempenho.sql
$indices = [
    ['produtos',     'idx_produtos_status_vendedor_id',  '(status, vendedor_id, id)'],
    ['produtos',     'idx_produtos_status_data_criacao', '(status, data_criacao)'],
    ['notificacoes', 'idx_notificacoes_usuario_lida',    '(usuario_id, lida)'],
];

$existe = $db->prepare(
    "SELECT COUNT(*) FROM information_schema.statistics
     WHERE table_schema = DATABASE() AND table_name = :tabela AND index_name = :indice"
);

$falhas = 0;
foreach ($indices as [$tabela, $indice, $colunas]) {
    $existe->execute([':tabela' => $tabela, ':indice' => $indice]);
    if ((int)$existe->fetchColumn() > 0) {
        echo "- $indice já existe, nada a fazer.\n";
        continue;
    }
    try {
        $db->exec("CREATE INDEX `$indice` ON `$tabela` $colunas");
        echo "+ $indice criado em $tabela $colunas.\n";
    } catch (PDOException $e) {
        echo "! Erro ao criar $indice: " . $e->getMessage() . "\n";
        $falhas++;
    }
}

if ($falhas > 0) {
    echo "Migração 011 terminou com $falhas erro(s).\n";
    exit(1);
}
echo "Migração 011 concluída.\n";
