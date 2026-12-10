<?php
// src/functions/log_erros_functions.php
// Guarda do log de erros do site (PASTA_PRIVADA/logs/erros_site.log), mostrado na
// aba Erros do monitoramento (master).
//
// - Cada entrada fica no log por LOG_ERROS_DIAS dias; depois a manutenção diária
//   (cron_limpar_banco) apaga.
// - Erros MUITO críticos (PHP Fatal/Parse error, exceção não tratada) não se perdem:
//   antes de sair do log eles vão para um arquivo permanente (erros_criticos.json),
//   agrupados por mensagem (primeira vez, última vez, quantas vezes) e sem o número
//   da conta do usuário. Só o master apaga de lá (botão "Resolvido" na aba Erros).
// - Se o log passar de LOG_ERROS_MAX_BYTES (um erro em loop), as entradas mais
//   antigas saem antes do prazo, com a mesma regra para os críticos.

const LOG_ERROS_DIAS      = 30;
const LOG_ERROS_MAX_BYTES = 5 * 1024 * 1024;
const LOG_ERROS_CRITICO   = '/PHP Fatal error|PHP Parse error|Uncaught/';
const LOG_ERROS_GRAVE     = '/PHP Fatal error|PHP Parse error|Uncaught|SQLSTATE/';

function logErrosArquivo(): string
{
    return PASTA_PRIVADA . '/logs/erros_site.log';
}

function logErrosArquivoCriticos(): string
{
    return PASTA_PRIVADA . '/logs/erros_criticos.json';
}

/**
 * Separa o texto do log em entradas: cada uma começa com "[10-Dec-2026 14:52:24 America/Sao_Paulo]"
 * e leva junto as linhas seguintes sem data (stack trace, linha "↳" de contexto).
 * Texto antes da primeira data (resto cortado) vira uma entrada sem data.
 * @return string[]
 */
function logErrosDividir(string $texto): array
{
    if (trim($texto) === '') {
        return [];
    }
    return preg_split('/\R(?=\[\d{2}-\w{3}-\d{4} )/', rtrim($texto, "\r\n"));
}

/** Momento da entrada (timestamp), ou null se ela não começa com data. */
function logErrosData(string $entrada): ?int
{
    if (!preg_match('/^\[(\d{2}-\w{3}-\d{4} \d{2}:\d{2}:\d{2})(?: ([^\]]+))?\]/', $entrada, $m)) {
        return null;
    }
    try {
        $fuso = new DateTimeZone($m[2] ?? date_default_timezone_get());
    } catch (Exception $e) {
        $fuso = new DateTimeZone(date_default_timezone_get());
    }
    $data = DateTime::createFromFormat('d-M-Y H:i:s', $m[1], $fuso);
    return $data ? $data->getTimestamp() : null;
}

function logErrosCritico(string $entrada): bool
{
    return (bool) preg_match(LOG_ERROS_CRITICO, $entrada);
}

/** Mesma mensagem = mesmo erro: primeira linha sem a data, para agrupar repetições. */
function logErrosAssinatura(string $entrada): string
{
    $primeira = strtok($entrada, "\r\n");
    $primeira = preg_replace('/^\[[^\]]+\]\s*/', '', (string) $primeira);
    return sha1(mb_substr($primeira, 0, 500));
}

/** @return array<string, array{primeira:int, ultima:int, vezes:int, texto:string}> */
function logErrosLerCriticos(): array
{
    $arquivo = logErrosArquivoCriticos();
    if (!is_file($arquivo)) {
        return [];
    }
    $dados = json_decode((string) file_get_contents($arquivo), true);
    return is_array($dados) ? $dados : [];
}

function logErrosSalvarCriticos(array $criticos): bool
{
    $arquivo = logErrosArquivoCriticos();
    $temporario = $arquivo . '.tmp';
    $json = json_encode($criticos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false || @file_put_contents($temporario, $json, LOCK_EX) === false) {
        return false;
    }
    return @rename($temporario, $arquivo);
}

/**
 * Junta as entradas críticas ao arquivo permanente. A última ocorrência fica como texto
 * (com o "↳" da página e do usuário). Devolve quantas entradas críticas foram guardadas.
 * @param string[] $entradas
 */
function logErrosArquivarCriticos(array $entradas): int
{
    $novos = array_filter($entradas, 'logErrosCritico');
    if (!$novos) {
        return 0;
    }
    $criticos = logErrosLerCriticos();
    foreach ($novos as $entrada) {
        // Guardado para sempre: sem o número da conta de quem estava logado (LGPD)
        $entrada = preg_replace('/usuário #\d+/u', 'usuário logado', $entrada);
        $chave = logErrosAssinatura($entrada);
        $quando = logErrosData($entrada) ?? time();
        if (isset($criticos[$chave])) {
            $criticos[$chave]['vezes']++;
            $criticos[$chave]['primeira'] = min($criticos[$chave]['primeira'], $quando);
            if ($quando >= $criticos[$chave]['ultima']) {
                $criticos[$chave]['ultima'] = $quando;
                $criticos[$chave]['texto'] = mb_substr($entrada, 0, 8000);
            }
        } else {
            $criticos[$chave] = ['primeira' => $quando, 'ultima' => $quando, 'vezes' => 1, 'texto' => mb_substr($entrada, 0, 8000)];
        }
    }
    if (!logErrosSalvarCriticos($criticos)) {
        throw new RuntimeException('não foi possível gravar ' . logErrosArquivoCriticos() . ' — nada foi apagado do log');
    }
    return count($novos);
}

/**
 * Tira do log as entradas com mais de LOG_ERROS_DIAS dias (e, se ainda passar do teto de
 * tamanho, as mais antigas), guardando antes as críticas. Usado pela manutenção diária.
 * @return array{removidas:int, criticas:int, tamanho:int}
 */
function logErrosLimpar(?int $agora = null): array
{
    $agora = $agora ?? time();
    $arquivo = logErrosArquivo();
    $resultado = ['removidas' => 0, 'criticas' => 0, 'tamanho' => is_file($arquivo) ? (int) filesize($arquivo) : 0];

    // Versão anterior da rotação antiga (antes desta limpeza existir): críticos guardados e arquivo apagado
    $anterior = PASTA_PRIVADA . '/logs/erros_site.anterior.log';
    if (is_file($anterior)) {
        $entradasAnteriores = logErrosDividir((string) file_get_contents($anterior));
        $resultado['criticas'] += logErrosArquivarCriticos($entradasAnteriores);
        $resultado['removidas'] += count($entradasAnteriores);
        @unlink($anterior);
    }

    if ($resultado['tamanho'] === 0) {
        return $resultado;
    }
    clearstatcache(true, $arquivo);
    $tamanhoLido = (int) filesize($arquivo);
    $entradas = logErrosDividir((string) file_get_contents($arquivo, false, null, 0, $tamanhoLido));

    // Entradas sem data no começo (resto de uma entrada cortada) seguem a vizinha anterior
    $limite = $agora - LOG_ERROS_DIAS * 86400;
    $manter = [];
    $sair = [];
    $ultimaData = 0;
    foreach ($entradas as $entrada) {
        $ultimaData = logErrosData($entrada) ?? $ultimaData;
        if ($ultimaData < $limite) {
            $sair[] = $entrada;
        } else {
            $manter[] = $entrada;
        }
    }
    // Teto de tamanho: as mais antigas saem até caber em metade do teto
    $tamanhoMantido = array_sum(array_map('strlen', $manter)) + count($manter);
    while ($manter && $tamanhoMantido > LOG_ERROS_MAX_BYTES / 2) {
        $entrada = array_shift($manter);
        $tamanhoMantido -= strlen($entrada) + 1;
        $sair[] = $entrada;
    }
    if (!$sair) {
        return $resultado;
    }

    $resultado['criticas'] += logErrosArquivarCriticos($sair); // lança exceção se não gravar: o log fica intacto
    $resultado['removidas'] += count($sair);

    // Regrava pelo temporário + rename. O que o site gravou enquanto isso vai junto no fim.
    $conteudo = $manter ? implode(PHP_EOL, $manter) . PHP_EOL : '';
    $temporario = $arquivo . '.tmp';
    clearstatcache(true, $arquivo);
    $novoTrecho = (string) file_get_contents($arquivo, false, null, $tamanhoLido);
    if (@file_put_contents($temporario, $conteudo . $novoTrecho, LOCK_EX) === false) {
        throw new RuntimeException("não foi possível gravar $temporario");
    }
    @chmod($temporario, fileperms($arquivo) & 0777);
    clearstatcache(true, $arquivo);
    $finalTrecho = (string) file_get_contents($arquivo, false, null, $tamanhoLido + strlen($novoTrecho));
    if ($finalTrecho !== '') {
        file_put_contents($temporario, $finalTrecho, FILE_APPEND | LOCK_EX);
    }
    if (!@rename($temporario, $arquivo)) {
        @unlink($temporario);
        throw new RuntimeException("não foi possível substituir $arquivo");
    }
    clearstatcache(true, $arquivo);
    $resultado['tamanho'] = (int) filesize($arquivo);
    return $resultado;
}
