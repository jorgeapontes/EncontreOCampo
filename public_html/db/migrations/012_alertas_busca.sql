-- Migration: 012_alertas_busca.sql
-- Alertas de busca: o comprador salva uma busca da página de anúncios (filtros em
-- JSON) e recebe uma notificação no site quando sai um anúncio novo que combina
-- com ela (src/functions/busca_functions.php). Apagados junto com o usuário.
--
-- Só cria tabela nova: não mexe em nenhuma existente. Pode rodar com o site no ar.

CREATE TABLE IF NOT EXISTS `alertas_busca` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `usuario_id` int(11) NOT NULL,
  `filtros` text NOT NULL COMMENT 'JSON com os filtros da busca (pesquisa, categoria, estado, cidade, raio, preco_min, preco_max, entrega)',
  `descricao` varchar(255) NOT NULL COMMENT 'Resumo legível dos filtros, mostrado ao usuário',
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `ultimo_aviso` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_alertas_usuario` (`usuario_id`),
  CONSTRAINT `alertas_busca_ibfk_1` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
