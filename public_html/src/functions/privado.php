<?php
// src/functions/privado.php
// Pasta privada, FORA do public_html (o navegador não alcança): backups do banco
// e log de erros do PHP. Incluído pelo conexao.php, então vale para o site todo
// e para os crons.
//   Produção: /home/u569225384/domains/encontreocampo.com.br/privado
//   XAMPP:    C:/xampp/htdocs/EncontreOCampo/privado (fora do git)

if (!defined('PASTA_PRIVADA')) {
    define('PASTA_PRIVADA', dirname(__DIR__, 3) . '/privado');

    if (!is_dir(PASTA_PRIVADA . '/logs') && @mkdir(PASTA_PRIVADA . '/logs', 0750, true)) {
        // Segunda proteção, caso a pasta um dia fique dentro do alcance do servidor web
        @file_put_contents(PASTA_PRIVADA . '/.htaccess', "Require all denied\n");
    }

    // Erros do PHP vão para um arquivo só (antes o PHP espalhava arquivos error_log
    // pelas pastas do site). A aba Erros do monitoramento mostra este arquivo e o
    // cron_limpar_banco faz a rotação.
    if (is_dir(PASTA_PRIVADA . '/logs')) {
        ini_set('log_errors', '1');
        ini_set('error_log', PASTA_PRIVADA . '/logs/erros_site.log');
        // Contexto (página e usuário) nos erros e coletor de erros de JavaScript
        require_once __DIR__ . '/monitor_erros.php';
    }

    // Fotos de rosto e documento (dado biométrico, LGPD art. 11) ficam aqui, fora
    // do alcance do navegador; o admin vê pelo src/admin/ver_documento.php.
    define('PASTA_DOCUMENTOS', PASTA_PRIVADA . '/documentos');

    // Bloqueio de IP e sessões encerradas pelo master (aba Segurança)
    require_once __DIR__ . '/seguranca_functions.php';

    // salvarImagemOtimizada(): todo upload de imagem é guardado já reduzido
    require_once __DIR__ . '/imagem_functions.php';

    // flash(): avisos de uma vez só, guardados na sessão (em vez de ?erro= na URL)
    require_once __DIR__ . '/flash_functions.php';

    // App instalável (manifest + service worker) em toda página HTML
    require_once __DIR__ . '/pwa_functions.php';

    // Proteção CSRF do site todo (token por sessão, checado em todo POST)
    require_once __DIR__ . '/csrf_functions.php';

    // Páginas que passam de 1 s ficam registradas (aba Lentidão do monitoramento)
    require_once __DIR__ . '/lentidao_functions.php';
}

if (!function_exists('documentoCaminhoFisico')) {
    /**
     * Arquivo no disco de uma foto de rosto/documento, a partir do valor gravado
     * em usuarios.foto_* (ex.: "uploads/documentos/abc.jpg"). Esse valor continua
     * no formato antigo de propósito — não precisa migrar o banco —, mas o arquivo
     * fica em PASTA_DOCUMENTOS. Só o nome do arquivo é usado, então nenhum valor
     * do banco consegue apontar para fora da pasta.
     *
     * Durante a transição também procura na pasta pública antiga (uploads/documentos).
     * Retorna null se o arquivo não existir.
     */
    function documentoCaminhoFisico(?string $caminhoBanco): ?string {
        $nome = basename(str_replace('\\', '/', (string) $caminhoBanco));
        if ($nome === '' || $nome === '.' || $nome === '..' || !preg_match('/^[A-Za-z0-9_.-]+$/', $nome)) {
            return null;
        }
        foreach ([PASTA_DOCUMENTOS, dirname(__DIR__, 2) . '/uploads/documentos'] as $pasta) {
            if (is_file($pasta . '/' . $nome)) {
                return $pasta . '/' . $nome;
            }
        }
        return null;
    }
}
