<?php
// src/ver_comprovante.php
// Foto do comprovante e assinatura de quem recebeu uma entrega (dado pessoal, LGPD).
// Os arquivos ficam na pasta privada (PASTA_COMPROVANTES), fora do alcance do navegador.
// Podem ver: o admin, o transportador da entrega e o comprador que recebeu.
// O caminho do arquivo nunca vem da URL: é buscado no banco a partir do id da entrega.

require_once __DIR__ . '/conexao.php';

$tipo_usuario = $_SESSION['usuario_tipo'] ?? '';
$usuario_id = (int)($_SESSION['usuario_id'] ?? 0);
if (!$usuario_id) {
    http_response_code(403);
    exit('Acesso negado.');
}

$entrega_id = filter_input(INPUT_GET, 'entrega_id', FILTER_VALIDATE_INT);
$colunas = ['foto' => 'foto_comprovante', 'assinatura' => 'assinatura_comprovante'];
$tipo = $_GET['tipo'] ?? '';
if (!$entrega_id || !isset($colunas[$tipo])) {
    http_response_code(400);
    exit('Parâmetros inválidos.');
}

$db = (new Database())->getConnection();
$stmt = $db->prepare("SELECT e.foto_comprovante, e.assinatura_comprovante, e.comprador_id, t.usuario_id AS transportador_usuario_id
                      FROM entregas e LEFT JOIN transportadores t ON t.id = e.transportador_id
                      WHERE e.id = :id");
$stmt->execute([':id' => $entrega_id]);
$entrega = $stmt->fetch(PDO::FETCH_ASSOC);

$pode = $entrega && (
    $tipo_usuario === 'admin'
    || ($tipo_usuario === 'transportador' && (int)$entrega['transportador_usuario_id'] === $usuario_id)
    || ($tipo_usuario === 'comprador' && (int)$entrega['comprador_id'] === $usuario_id)
);
if (!$pode) {
    http_response_code($entrega ? 403 : 404);
    exit($entrega ? 'Acesso negado.' : 'Comprovante não encontrado.');
}

$caminho = comprovanteCaminhoFisico($entrega[$colunas[$tipo]] ?? '');
if (!$caminho) {
    http_response_code(404);
    exit('Comprovante não encontrado.');
}

// LGPD: o admin abrindo o comprovante fica na auditoria (a miniatura da lista não conta)
if ($tipo_usuario === 'admin' && empty($_GET['mini'])) {
    require_once __DIR__ . '/functions/auditoria_functions.php';
    registrarAuditoria('comprovante_visto', 'Viu ' . ($tipo === 'foto' ? 'a foto' : 'a assinatura') . " do comprovante da entrega #$entrega_id", 'entrega', $entrega_id);
}

// Tipo real pelo conteúdo (não pela extensão)
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime = finfo_file($finfo, $caminho);
finfo_close($finfo);
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    error_log("ver_comprovante: arquivo com tipo inesperado bloqueado: $caminho ($mime)");
    http_response_code(415);
    exit('Tipo de arquivo não suportado.');
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($caminho));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
while (ob_get_level() > 0) {
    ob_end_clean();
}
readfile($caminho);
exit();
