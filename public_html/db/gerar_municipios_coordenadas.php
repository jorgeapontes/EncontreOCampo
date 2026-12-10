<?php
// db/gerar_municipios_coordenadas.php — gera src/data/municipios_coordenadas.php
// (coordenadas para o filtro de raio da busca de anúncios). Só via linha de comando.
// Baixe antes municipios.csv e estados.csv de github.com/kelvins/municipios-brasileiros (pasta csv/)
// e rode: php db/gerar_municipios_coordenadas.php <pasta dos csv> src/data/municipios_coordenadas.php src/vendedor/cidades_data.json
if (php_sapi_name() !== 'cli' || $argc < 4) {
    http_response_code(403);
    exit("Uso: php db/gerar_municipios_coordenadas.php <pasta dos csv> <arquivo de saída> <cidades_data.json>\n");
}
// Mesma normalização de buscaNormalizarCidade() (src/functions/busca_functions.php)
function norm(string $s): string {
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = strtr($s, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n']);
    $s = str_replace(["'", '’', '-'], ['', '', ' '], $s);
    return preg_replace('/\s+/', ' ', $s);
}
$dir = $argv[1]; $saida = $argv[2]; $cidadesJson = $argv[3];
$ufs = [];
foreach (array_slice(file("$dir/estados.csv"), 1) as $l) { $c = str_getcsv(preg_replace('/^\xEF\xBB\xBF/', '', $l), ',', '"', ''); $ufs[$c[0]] = $c[1]; }
$dados = [];
foreach (array_slice(file("$dir/municipios.csv"), 1) as $l) {
    $c = str_getcsv(trim($l), ',', '"', '');
    $ponto = [round((float) $c[2], 4), round((float) $c[3], 4)];
    $dados[$ufs[$c[5]]][norm($c[1])] = $ponto;
    // "Augusto Severo (Campo Grande)": vale pelos dois nomes
    if (preg_match('/^(.+?)\s*\((.+)\)$/u', $c[1], $m)) {
        $dados[$ufs[$c[5]]][norm($m[1])] = $ponto;
        $dados[$ufs[$c[5]]][norm($m[2])] = $ponto;
    }
}
foreach ([['RN', 'campo grande', 'augusto severo'], ['RN', 'januario cicco', 'boa saude'], ['TO', 'tabocao', 'fortaleza do tabocao'], ['RN', 'campo grande', 'augusto severo (campo grande)']] as [$uf, $novo, $antigo]) {
    if (isset($dados[$uf][$antigo])) $dados[$uf][$novo] = $dados[$uf][$antigo];
}
// Nomes da lista do site (cidades_data.json) escritos de outro jeito no IBGE atual: mesmo ponto
$lista = json_decode(file_get_contents($cidadesJson), true);
foreach ($lista as $uf => $cidades) foreach ($cidades as $cid) {
    $n = norm($cid);
    if (isset($dados[$uf][$n])) continue;
    $melhor = null; $dist = PHP_INT_MAX;
    foreach ($dados[$uf] as $nome => $_) { $d = levenshtein($n, $nome); if ($d < $dist) { $dist = $d; $melhor = $nome; } }
    echo "$uf: '$cid' -> '$melhor' (distância $dist)\n";
    if ($dist <= 4) $dados[$uf][$n] = $dados[$uf][$melhor];
}
ksort($dados);
$linhas = [];
foreach ($dados as $uf => $cidades) {
    ksort($cidades);
    $itens = [];
    foreach ($cidades as $nome => [$lat, $lng]) $itens[] = var_export($nome, true) . "=>[$lat,$lng]";
    $linhas[] = "    '$uf' => [" . implode(',', $itens) . '],';
}
$php = "<?php\n// Coordenadas (latitude, longitude) dos municípios brasileiros, por UF e nome\n// normalizado (minúsculas, sem acento: buscaNormalizarCidade). Usado no filtro de\n// raio da busca de anúncios. Fonte: github.com/kelvins/municipios-brasileiros\n// (dados do IBGE, licença MIT). Gerado em " . date('d/m/Y') . "; não editar à mão.\nreturn [\n" . implode("\n", $linhas) . "\n];\n";
file_put_contents($saida, $php);
echo count($dados), " UFs, ", array_sum(array_map('count', $dados)), " nomes\n";
