<?php
// src/functions/busca_functions.php
// Filtros da busca de anúncios (src/anuncios.php) e alertas de busca salvos.
//
// Filtros (parâmetros GET da página de anúncios):
//   pesquisa, categoria, ordenacao  — como antes
//   estado, cidade, raio            — onde o vendedor está: a cidade e, com raio
//                                     (25/50/100/200 km), as cidades em volta
//   preco_min, preco_max            — preço por unidade de venda (com desconto, se houver)
//   entrega=1                       — em vez de "onde o vendedor está", mostra quem
//                                     ENTREGA no estado/cidade escolhido (configuração
//                                     de logística do vendedor). Sem estado escolhido,
//                                     usa o endereço do comprador logado.
//
// Alertas (tabela alertas_busca, migration 012): o comprador salva a busca atual;
// quando um anúncio novo combina com ela, recebe uma notificação no site.

const BUSCA_CATEGORIAS = [
    'Frutas Cítricas', 'Frutas Tropicais', 'Frutas de Caroço',
    'Frutas Vermelhas', 'Frutas Secas', 'Frutas Exóticas',
];
const BUSCA_ESTADOS = [
    'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA',
    'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN',
    'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO',
];
const BUSCA_RAIOS = [25, 50, 100, 200];
const BUSCA_PRECO_EFETIVO = 'COALESCE(NULLIF(p.preco_desconto, 0), p.preco)';
const ALERTAS_MAXIMO_POR_USUARIO = 10;

/** "São José dos Campos" -> "sao jose dos campos" (mesma regra do db/gerar_municipios_coordenadas.php) */
function buscaNormalizarCidade(string $nome): string
{
    $nome = mb_strtolower(trim($nome), 'UTF-8');
    $nome = strtr($nome, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n']);
    $nome = str_replace(["'", '’', '-'], ['', '', ' '], $nome);
    return (string) preg_replace('/\s+/', ' ', $nome);
}

/** Valor em reais digitado ("12,50", "1.200,00", "12.5") -> float, ou null. */
function buscaLerPreco($valor): ?float
{
    $valor = trim((string) $valor);
    if ($valor === '') {
        return null;
    }
    if (strpos($valor, ',') !== false) {
        $valor = str_replace(['.', ','], ['', '.'], $valor);
    }
    return is_numeric($valor) && (float) $valor >= 0 ? round((float) $valor, 2) : null;
}

/**
 * Filtros válidos a partir do GET (ou do JSON de um alerta salvo). Valores inválidos são descartados.
 * $enderecoComprador: ['estado' => 'SP', 'cidade' => 'Campinas'] do comprador logado, usado pelo
 * filtro de entrega quando nenhum estado foi escolhido.
 */
function buscaFiltros(array $entrada, ?array $enderecoComprador = null): array
{
    $texto = fn ($chave, $limite) => mb_substr(trim((string) (is_scalar($entrada[$chave] ?? null) ? $entrada[$chave] : '')), 0, $limite);
    $filtros = [
        'pesquisa'  => $texto('pesquisa', 100),
        'categoria' => in_array($entrada['categoria'] ?? '', BUSCA_CATEGORIAS, true) ? $entrada['categoria'] : '',
        'estado'    => in_array(strtoupper((string) ($entrada['estado'] ?? '')), BUSCA_ESTADOS, true) ? strtoupper($entrada['estado']) : '',
        'cidade'    => $texto('cidade', 100),
        'raio'      => in_array((int) ($entrada['raio'] ?? 0), BUSCA_RAIOS, true) ? (int) $entrada['raio'] : 0,
        'preco_min' => buscaLerPreco($entrada['preco_min'] ?? ''),
        'preco_max' => buscaLerPreco($entrada['preco_max'] ?? ''),
        'entrega'   => !empty($entrada['entrega']),
    ];
    if ($filtros['estado'] === '') {
        $filtros['cidade'] = ''; // cidade sem estado é ambígua
        $filtros['raio'] = 0;
    }
    if ($filtros['preco_min'] !== null && $filtros['preco_max'] !== null && $filtros['preco_min'] > $filtros['preco_max']) {
        [$filtros['preco_min'], $filtros['preco_max']] = [$filtros['preco_max'], $filtros['preco_min']];
    }
    // Região de entrega: a escolhida no filtro ou, sem ela, o endereço do comprador
    $filtros['entrega_estado'] = '';
    $filtros['entrega_cidade'] = '';
    if ($filtros['entrega']) {
        if ($filtros['estado'] !== '') {
            $filtros['entrega_estado'] = $filtros['estado'];
            $filtros['entrega_cidade'] = $filtros['cidade'];
        } elseif ($enderecoComprador && in_array(strtoupper((string) ($enderecoComprador['estado'] ?? '')), BUSCA_ESTADOS, true)) {
            $filtros['entrega_estado'] = strtoupper($enderecoComprador['estado']);
            $filtros['entrega_cidade'] = mb_substr(trim((string) ($enderecoComprador['cidade'] ?? '')), 0, 100);
        }
    }
    return $filtros;
}

/** Algum filtro além da ordenação? (para mostrar "Limpar tudo" e permitir salvar alerta) */
function buscaTemFiltro(array $f): bool
{
    return $f['pesquisa'] !== '' || $f['categoria'] !== '' || $f['estado'] !== '' || $f['preco_min'] !== null
        || $f['preco_max'] !== null || $f['entrega_estado'] !== '';
}

/** Distância em km entre dois pontos [lat, lng]. */
function buscaDistanciaKm(array $a, array $b): float
{
    $rad = M_PI / 180;
    $dLat = ($b[0] - $a[0]) * $rad;
    $dLng = ($b[1] - $a[1]) * $rad;
    $h = sin($dLat / 2) ** 2 + cos($a[0] * $rad) * cos($b[0] * $rad) * sin($dLng / 2) ** 2;
    return 6371 * 2 * asin(min(1, sqrt($h)));
}

function buscaCoordenadas(): array
{
    static $coordenadas = null;
    return $coordenadas ??= (require __DIR__ . '/../data/municipios_coordenadas.php');
}

/**
 * Pares [estado, cidade] (como gravados em vendedores) das cidades de vendedores que ficam
 * na cidade escolhida ou a até $raio km dela. Compara pelo nome normalizado, então
 * "Embu-Guaçu" e "embu guacu" são a mesma cidade.
 */
function buscaCidadesDeVendedores(PDO $db, string $estado, string $cidade, int $raio): array
{
    $alvo = buscaNormalizarCidade($cidade);
    $coordenadas = buscaCoordenadas();
    $centro = $coordenadas[$estado][$alvo] ?? null;

    $sql = "SELECT DISTINCT estado, cidade FROM vendedores WHERE cidade IS NOT NULL AND cidade <> ''";
    $params = [];
    if (!$raio || !$centro) {
        $sql .= ' AND estado = ?'; // sem raio (ou cidade desconhecida): só o próprio estado
        $params[] = $estado;
    }
    $consulta = $db->prepare($sql);
    $consulta->execute($params);

    $pares = [];
    foreach ($consulta->fetchAll(PDO::FETCH_NUM) as [$uf, $nome]) {
        $uf = strtoupper((string) $uf);
        $normalizado = buscaNormalizarCidade((string) $nome);
        if ($uf === $estado && $normalizado === $alvo) {
            $pares[] = [$uf, $nome];
        } elseif ($raio && $centro && isset($coordenadas[$uf][$normalizado])
                  && buscaDistanciaKm($centro, $coordenadas[$uf][$normalizado]) <= $raio) {
            $pares[] = [$uf, $nome];
        }
    }
    return $pares;
}

/**
 * Condições SQL (sobre p = produto, v = vendedor, u = usuário do vendedor) e parâmetros
 * para os filtros. @return array{0: string[], 1: array}
 */
function buscaCondicoes(PDO $db, array $f): array
{
    $condicoes = [];
    $params = [];

    if ($f['pesquisa'] !== '') {
        $condicoes[] = '(p.nome LIKE :pesquisa1 OR p.descricao LIKE :pesquisa2 OR u.nome LIKE :pesquisa3)';
        $termo = '%' . addcslashes($f['pesquisa'], '%_\\') . '%';
        $params += [':pesquisa1' => $termo, ':pesquisa2' => $termo, ':pesquisa3' => $termo];
    }
    if ($f['categoria'] !== '') {
        $condicoes[] = 'p.categoria = :categoria';
        $params[':categoria'] = $f['categoria'];
    }
    if ($f['preco_min'] !== null) {
        $condicoes[] = BUSCA_PRECO_EFETIVO . ' >= :preco_min';
        $params[':preco_min'] = $f['preco_min'];
    }
    if ($f['preco_max'] !== null) {
        $condicoes[] = BUSCA_PRECO_EFETIVO . ' <= :preco_max';
        $params[':preco_max'] = $f['preco_max'];
    }

    if ($f['entrega_estado'] !== '') {
        // Quem entrega lá: o estado está na lista do vendedor e, se ele escolheu cidades
        // nesse estado, a cidade está entre elas (lista vazia = o estado inteiro).
        // O estado já foi validado contra BUSCA_ESTADOS, então entra direto no caminho JSON.
        $uf = $f['entrega_estado'];
        $condicoes[] = "JSON_CONTAINS(COALESCE(v.estados_atendidos, '[]'), JSON_QUOTE(:entrega_estado))";
        $params[':entrega_estado'] = $uf;
        if ($f['entrega_cidade'] !== '') {
            $cidadesUf = "JSON_EXTRACT(COALESCE(v.cidades_atendidas, '{}'), '$.\"$uf\"')";
            $condicoes[] = "($cidadesUf IS NULL OR JSON_LENGTH($cidadesUf) = 0 OR JSON_CONTAINS($cidadesUf, JSON_QUOTE(:entrega_cidade)))";
            $params[':entrega_cidade'] = $f['entrega_cidade'];
        }
    } elseif ($f['estado'] !== '') {
        // Onde o vendedor está
        if ($f['cidade'] !== '') {
            $pares = buscaCidadesDeVendedores($db, $f['estado'], $f['cidade'], $f['raio']);
            if (!$pares) {
                $condicoes[] = '1 = 0'; // nenhum vendedor nessa região
            } else {
                $partes = [];
                foreach ($pares as $i => [$uf, $cidade]) {
                    $partes[] = "(v.estado = :loc_uf$i AND v.cidade = :loc_cidade$i)";
                    $params[":loc_uf$i"] = $uf;
                    $params[":loc_cidade$i"] = $cidade;
                }
                $condicoes[] = '(' . implode(' OR ', $partes) . ')';
            }
        } else {
            $condicoes[] = 'v.estado = :estado';
            $params[':estado'] = $f['estado'];
        }
    }
    return [$condicoes, $params];
}

/**
 * SELECT base dos anúncios visíveis: produto ativo e dentro do limite do plano do vendedor
 * (os mais novos acima do limite ficam ocultos). Termina em WHERE, pronto para AND.
 */
function buscaSqlBase(string $colunas): string
{
    // A numeração por vendedor (limite do plano) usa só id e vendedor_id: copiar a linha
    // inteira (com a descrição) para a tabela temporária deixava a lista de anúncios
    // ~100x mais lenta com 20 mil anúncios (tests/carga.php). O resto do anúncio vem do
    // JOIN com produtos, só para as linhas que passam.
    return "SELECT $colunas
            FROM (
                SELECT id, vendedor_id, ROW_NUMBER() OVER (PARTITION BY vendedor_id ORDER BY id ASC) AS rn
                FROM produtos
                WHERE status = 'ativo'
            ) lim
            JOIN produtos p ON p.id = lim.id
            JOIN vendedores v ON lim.vendedor_id = v.id
            JOIN planos pl ON v.plano_id = pl.id
            JOIN usuarios u ON v.usuario_id = u.id
            WHERE lim.rn <= pl.limite_total_anuncios";
}

/** Texto curto do que a busca filtra: "Laranja · Frutas Cítricas · até 50 km de Campinas/SP" */
function buscaDescricao(array $f): string
{
    $partes = [];
    if ($f['pesquisa'] !== '') {
        $partes[] = '"' . $f['pesquisa'] . '"';
    }
    if ($f['categoria'] !== '') {
        $partes[] = $f['categoria'];
    }
    if ($f['entrega_estado'] !== '') {
        $partes[] = 'entrega em ' . ($f['entrega_cidade'] !== '' ? $f['entrega_cidade'] . '/' : '') . $f['entrega_estado'];
    } elseif ($f['cidade'] !== '') {
        $partes[] = ($f['raio'] ? "até {$f['raio']} km de " : '') . $f['cidade'] . '/' . $f['estado'];
    } elseif ($f['estado'] !== '') {
        $partes[] = $f['estado'];
    }
    $real = fn ($v) => 'R$ ' . number_format($v, 2, ',', '.');
    if ($f['preco_min'] !== null && $f['preco_max'] !== null) {
        $partes[] = $real($f['preco_min']) . ' a ' . $real($f['preco_max']);
    } elseif ($f['preco_min'] !== null) {
        $partes[] = 'a partir de ' . $real($f['preco_min']);
    } elseif ($f['preco_max'] !== null) {
        $partes[] = 'até ' . $real($f['preco_max']);
    }
    return $partes ? implode(' · ', $partes) : 'Todos os anúncios';
}

/** Só os filtros que entram no alerta (sem a região de entrega já resolvida). */
function buscaFiltrosParaSalvar(array $f): array
{
    return array_filter([
        'pesquisa' => $f['pesquisa'], 'categoria' => $f['categoria'], 'estado' => $f['estado'],
        'cidade' => $f['cidade'], 'raio' => $f['raio'] ?: null, 'preco_min' => $f['preco_min'],
        'preco_max' => $f['preco_max'], 'entrega' => $f['entrega'] ? 1 : null,
    ], fn ($v) => $v !== null && $v !== '' && $v !== 0);
}

// ---------------------------------------------------------------------------
// Alertas de busca
// ---------------------------------------------------------------------------

/** Endereço do comprador (para o filtro de entrega). */
function buscaEnderecoUsuario(PDO $db, int $usuarioId): ?array
{
    $consulta = $db->prepare('SELECT estado, cidade FROM compradores WHERE usuario_id = ?');
    $consulta->execute([$usuarioId]);
    return $consulta->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** @return array{0: bool, 1: string} [salvou, mensagem] */
function alertaSalvar(PDO $db, int $usuarioId, array $filtros): array
{
    if (!buscaTemFiltro($filtros)) {
        return [false, 'Escolha pelo menos um filtro (produto, categoria, local ou preço) para criar o alerta.'];
    }
    $paraSalvar = buscaFiltrosParaSalvar($filtros);
    ksort($paraSalvar);
    $json = json_encode($paraSalvar, JSON_UNESCAPED_UNICODE);

    $existentes = $db->prepare('SELECT filtros FROM alertas_busca WHERE usuario_id = ?');
    $existentes->execute([$usuarioId]);
    $lista = $existentes->fetchAll(PDO::FETCH_COLUMN);
    if (in_array($json, $lista, true)) {
        return [false, 'Você já tem um alerta para esta busca.'];
    }
    if (count($lista) >= ALERTAS_MAXIMO_POR_USUARIO) {
        return [false, 'Você chegou ao limite de ' . ALERTAS_MAXIMO_POR_USUARIO . ' alertas. Apague um para criar outro.'];
    }
    $db->prepare('INSERT INTO alertas_busca (usuario_id, filtros, descricao) VALUES (?, ?, ?)')
       ->execute([$usuarioId, $json, mb_substr(buscaDescricao($filtros), 0, 255)]);
    return [true, 'Alerta criado! Avisaremos aqui no site quando sair um anúncio novo com esses filtros.'];
}

function alertasDoUsuario(PDO $db, int $usuarioId): array
{
    $consulta = $db->prepare('SELECT id, filtros, descricao, criado_em, ultimo_aviso FROM alertas_busca WHERE usuario_id = ? ORDER BY id DESC');
    $consulta->execute([$usuarioId]);
    return $consulta->fetchAll(PDO::FETCH_ASSOC);
}

function alertaApagar(PDO $db, int $usuarioId, int $alertaId): bool
{
    $consulta = $db->prepare('DELETE FROM alertas_busca WHERE id = ? AND usuario_id = ?');
    $consulta->execute([$alertaId, $usuarioId]);
    return $consulta->rowCount() > 0;
}

/**
 * Anúncio novo publicado: avisa (notificação no site) quem tem alerta que combina com ele.
 * Nunca derruba quem chamou: qualquer erro (ex.: tabela ainda não criada) vai só para o log.
 * Retorna quantos avisos foram criados.
 */
function alertasAvisarNovoAnuncio(PDO $db, int $produtoId): int
{
    try {
        $produto = $db->prepare('SELECT p.nome, v.usuario_id FROM produtos p JOIN vendedores v ON v.id = p.vendedor_id WHERE p.id = ?');
        $produto->execute([$produtoId]);
        $dados = $produto->fetch(PDO::FETCH_ASSOC);
        if (!$dados) {
            return 0;
        }
        $alertas = $db->prepare('SELECT a.id, a.usuario_id, a.filtros, a.descricao FROM alertas_busca a
                                 JOIN usuarios us ON us.id = a.usuario_id AND us.status = \'ativo\'
                                 WHERE a.usuario_id <> ?');
        $alertas->execute([$dados['usuario_id']]); // o próprio vendedor não recebe aviso do anúncio dele
        $avisos = 0;
        foreach ($alertas->fetchAll(PDO::FETCH_ASSOC) as $alerta) {
            $filtros = buscaFiltros(json_decode((string) $alerta['filtros'], true) ?: [], buscaEnderecoUsuario($db, (int) $alerta['usuario_id']));
            [$condicoes, $params] = buscaCondicoes($db, $filtros);
            $condicoes[] = 'p.id = :produto_id';
            $params[':produto_id'] = $produtoId;
            $consulta = $db->prepare(buscaSqlBase('p.id') . ' AND ' . implode(' AND ', $condicoes));
            $consulta->execute($params);
            if (!$consulta->fetchColumn()) {
                continue;
            }
            $db->prepare("INSERT INTO notificacoes (usuario_id, mensagem, tipo, url) VALUES (?, ?, 'info', ?)")
               ->execute([(int) $alerta['usuario_id'],
                          mb_substr('Novo anúncio para o seu alerta "' . $alerta['descricao'] . '": ' . $dados['nome'], 0, 250),
                          'visualizar_anuncio?anuncio_id=' . $produtoId]);
            $db->prepare('UPDATE alertas_busca SET ultimo_aviso = NOW() WHERE id = ?')->execute([(int) $alerta['id']]);
            $avisos++;
        }
        return $avisos;
    } catch (Throwable $e) {
        error_log('Alertas de busca (anúncio ' . $produtoId . '): ' . $e->getMessage());
        return 0;
    }
}

// ---------------------------------------------------------------------------
// Nota do vendedor nos cartões de anúncio
// ---------------------------------------------------------------------------

/**
 * Colunas "nota_vendedor" (média, 1 casa) e "avaliacoes_vendedor" (quantidade) para
 * um SELECT; $usuarioVendedor é a coluna com o usuarios.id do vendedor (as avaliações
 * de vendedor guardam o usuario_id em avaliacoes.vendedor_id).
 */
function buscaColunasNotaVendedor(string $usuarioVendedor): string
{
    return "(SELECT ROUND(AVG(av.nota), 1) FROM avaliacoes av WHERE av.tipo = 'vendedor' AND av.vendedor_id = $usuarioVendedor) AS nota_vendedor,
            (SELECT COUNT(*) FROM avaliacoes av WHERE av.tipo = 'vendedor' AND av.vendedor_id = $usuarioVendedor) AS avaliacoes_vendedor";
}

/**
 * Nota dos vendedores de uma lista, numa consulta só: [usuario_id => ['media' => 4.7, 'total' => 12]].
 * Para listas paginadas (só os vendedores da página), em vez de buscaColunasNotaVendedor().
 */
function buscaNotasVendedores(PDO $db, array $usuarioIds): array
{
    $usuarioIds = array_values(array_unique(array_map('intval', $usuarioIds)));
    if (!$usuarioIds) {
        return [];
    }
    $marcas = implode(',', array_fill(0, count($usuarioIds), '?'));
    $consulta = $db->prepare("SELECT vendedor_id, ROUND(AVG(nota), 1) AS media, COUNT(*) AS total
                              FROM avaliacoes WHERE tipo = 'vendedor' AND vendedor_id IN ($marcas)
                              GROUP BY vendedor_id");
    $consulta->execute($usuarioIds);
    $notas = [];
    foreach ($consulta->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $notas[(int) $linha['vendedor_id']] = ['media' => $linha['media'], 'total' => (int) $linha['total']];
    }
    return $notas;
}

/** "★ 4,7 (12)" para o cartão; vazio se o vendedor ainda não tem avaliação. */
function notaVendedorHtml($media, $total): string
{
    $total = (int) $total;
    if ($total < 1 || $media === null) {
        return '';
    }
    $nota = number_format((float) $media, 1, ',', '');
    $rotulo = "Nota do vendedor: $nota de 5 ($total " . ($total === 1 ? 'avaliação' : 'avaliações') . ')';
    return '<span class="nota-vendedor" title="' . $rotulo . '" aria-label="' . $rotulo . '">'
         . '<i class="fas fa-star" aria-hidden="true"></i> ' . $nota . ' <small>(' . $total . ')</small></span>';
}
