<?php
// src/functions/metricas_vendedor_functions.php
// Números do painel do vendedor ("Seu desempenho"). Tudo sai do que o site já
// guarda: propostas, avaliações, favoritos e anúncios. Visualizações dos anúncios
// não entram: o site não as registra.
//
// Venda = proposta com status 'aceita' (a mesma regra que baixa o estoque).
// Nas propostas, vendedor_id é o usuarios.id do vendedor; nos produtos, é o vendedores.id.

const METRICAS_DIAS = 30;

/**
 * @return array{periodo:array, anterior:array, taxa_fechamento:?int, concluidas:int,
 *               nota:?float, avaliacoes:int, favoritado:int, anuncios_ativos:int,
 *               total_vendas:int, total_faturamento:float, mais_procurados:array}
 */
function metricasVendedor(PDO $db, int $vendedorId, int $usuarioId): array
{
    $dias = METRICAS_DIAS;
    // Período atual (últimos 30 dias) e o anterior (30 dias antes), numa consulta só
    $sql = "SELECT
                SUM(data_inicio >= NOW() - INTERVAL $dias DAY) AS recebidas,
                SUM(data_inicio >= NOW() - INTERVAL " . (2 * $dias) . " DAY AND data_inicio < NOW() - INTERVAL $dias DAY) AS recebidas_ant,
                SUM(status = 'aceita' AND data_atualizacao >= NOW() - INTERVAL $dias DAY) AS vendas,
                SUM(status = 'aceita' AND data_atualizacao >= NOW() - INTERVAL " . (2 * $dias) . " DAY AND data_atualizacao < NOW() - INTERVAL $dias DAY) AS vendas_ant,
                COALESCE(SUM(CASE WHEN status = 'aceita' AND data_atualizacao >= NOW() - INTERVAL $dias DAY THEN valor_total END), 0) AS faturamento,
                COALESCE(SUM(CASE WHEN status = 'aceita' AND data_atualizacao >= NOW() - INTERVAL " . (2 * $dias) . " DAY AND data_atualizacao < NOW() - INTERVAL $dias DAY THEN valor_total END), 0) AS faturamento_ant,
                SUM(status = 'aceita') AS total_vendas,
                COALESCE(SUM(CASE WHEN status = 'aceita' THEN valor_total END), 0) AS total_faturamento,
                SUM(status IN ('aceita', 'recusada', 'cancelada')) AS concluidas
            FROM propostas
            WHERE vendedor_id = ?";
    $stmt = $db->prepare($sql);
    $stmt->execute([$usuarioId]);
    $p = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $stmt = $db->prepare("SELECT ROUND(AVG(nota), 1) AS media, COUNT(*) AS total FROM avaliacoes WHERE tipo = 'vendedor' AND vendedor_id = ?");
    $stmt->execute([$usuarioId]);
    $nota = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['media' => null, 'total' => 0];

    // Pessoas diferentes que favoritaram pelo menos um anúncio ativo do vendedor
    $stmt = $db->prepare("SELECT COUNT(DISTINCT f.usuario_id) FROM favoritos f JOIN produtos pr ON pr.id = f.produto_id
                          WHERE pr.vendedor_id = ? AND pr.status = 'ativo'");
    $stmt->execute([$vendedorId]);
    $favoritado = (int) $stmt->fetchColumn();

    $stmt = $db->prepare("SELECT COUNT(*) FROM produtos WHERE vendedor_id = ? AND status = 'ativo'");
    $stmt->execute([$vendedorId]);
    $ativos = (int) $stmt->fetchColumn();

    // Anúncios com mais propostas (todos os tempos)
    $stmt = $db->prepare("SELECT pr.id, pr.nome, COUNT(*) AS propostas, SUM(pp.status = 'aceita') AS vendas
                          FROM propostas pp JOIN produtos pr ON pr.id = pp.produto_id
                          WHERE pp.vendedor_id = ? AND pr.vendedor_id = ?
                          GROUP BY pr.id, pr.nome
                          ORDER BY propostas DESC, vendas DESC, pr.id DESC
                          LIMIT 3");
    $stmt->execute([$usuarioId, $vendedorId]);
    $maisProcurados = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $concluidas = (int) ($p['concluidas'] ?? 0);
    $totalVendas = (int) ($p['total_vendas'] ?? 0);
    return [
        'periodo' => ['recebidas' => (int) ($p['recebidas'] ?? 0), 'vendas' => (int) ($p['vendas'] ?? 0), 'faturamento' => (float) ($p['faturamento'] ?? 0)],
        'anterior' => ['recebidas' => (int) ($p['recebidas_ant'] ?? 0), 'vendas' => (int) ($p['vendas_ant'] ?? 0), 'faturamento' => (float) ($p['faturamento_ant'] ?? 0)],
        // Das propostas que já terminaram (fechadas, recusadas ou canceladas), quantas viraram venda
        'taxa_fechamento' => $concluidas > 0 ? (int) round(100 * $totalVendas / $concluidas) : null,
        'concluidas' => $concluidas,
        'nota' => $nota['media'] !== null ? (float) $nota['media'] : null,
        'avaliacoes' => (int) $nota['total'],
        'favoritado' => $favoritado,
        'anuncios_ativos' => $ativos,
        'total_vendas' => $totalVendas,
        'total_faturamento' => (float) ($p['total_faturamento'] ?? 0),
        'mais_procurados' => $maisProcurados,
    ];
}

/** "▲ 3 a mais que nos 30 dias anteriores" / "▼ ..." / "igual aos 30 dias anteriores" */
function metricasComparacao(float $atual, float $anterior, bool $dinheiro = false): string
{
    if ($atual == 0 && $anterior == 0) {
        return '';
    }
    $formatar = function (float $valor) use ($dinheiro): string {
        return $dinheiro ? 'R$ ' . number_format($valor, 2, ',', '.') : (string) (int) $valor;
    };
    $diferenca = $atual - $anterior;
    if ($diferenca == 0) {
        return '<span class="metrica-comparacao igual">igual aos ' . METRICAS_DIAS . ' dias anteriores</span>';
    }
    $sobe = $diferenca > 0;
    return '<span class="metrica-comparacao ' . ($sobe ? 'sobe' : 'desce') . '">'
         . '<i class="fas fa-arrow-' . ($sobe ? 'up' : 'down') . '" aria-hidden="true"></i> '
         . $formatar(abs($diferenca)) . ($sobe ? ' a mais' : ' a menos') . ' que nos ' . METRICAS_DIAS . ' dias anteriores</span>';
}
