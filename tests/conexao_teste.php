<?php
// tests/conexao_teste.php
// Vira o src/conexao.php da cópia do site montada pelo tests/run.php.
// Mesmas funções do conexao.php de produção (não versionado), mas apontando
// para o banco de testes. Os dados de acesso chegam por variável de ambiente.

date_default_timezone_set('America/Sao_Paulo');

require_once __DIR__ . '/functions/privado.php';

class Database {
    private $conn;

    public function getConnection() {
        if ($this->conn) {
            return $this->conn;
        }
        $dsn = 'mysql:host=' . getenv('EOC_TESTE_DB_HOST') . ';port=' . (getenv('EOC_TESTE_DB_PORT') ?: '3306')
             . ';dbname=' . getenv('EOC_TESTE_DB_NOME') . ';charset=utf8mb4';
        $this->conn = new PDO($dsn, getenv('EOC_TESTE_DB_USUARIO'), (string) getenv('EOC_TESTE_DB_SENHA'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->conn->exec("SET time_zone = '-03:00'");
        return $this->conn;
    }
}

function sanitizeInput($data) {
    return htmlspecialchars(trim((string) $data), ENT_QUOTES, 'UTF-8');
}

function escapeHtml($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function getClientIp() {
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

function obfuscateIp($ip) {
    return preg_replace('/\.\d+$/', '.xxx', (string) $ip);
}

if (php_sapi_name() !== 'cli' && session_status() === PHP_SESSION_NONE) {
    session_name('EOC_SESSID');
    session_start();
}

// Igual ao conexao.php de produção: derruba sessão encerrada pelo master e liga a
// ponte das mensagens de redirecionamento (flash_functions.php)
if (function_exists('verificarSessaoEncerrada')) {
    verificarSessaoEncerrada();
}
