-- Migration: 011_add_indices_desempenho.sql
-- Índices compostos para as consultas mais frequentes do site.
--
-- Prefira rodar pelo script PHP, que verifica antes se cada índice já existe
-- (funciona em MySQL e MariaDB):
--     php db/migrate_add_indices_desempenho.php
--
-- Se for rodar este .sql manualmente e algum índice já existir, o comando
-- correspondente falha com "Duplicate key name" — basta pular essa linha.
--
-- Criar índice é seguro com o site no ar (InnoDB cria sem bloquear leituras),
-- mas em tabelas grandes pode levar alguns segundos.

-- Listagem de anúncios (src/anuncios.php), perfil do vendedor e sitemap:
-- filtram status = 'ativo' e numeram os anúncios de cada vendedor por id.
CREATE INDEX idx_produtos_status_vendedor_id ON produtos (status, vendedor_id, id);

-- Anúncios em destaque da página inicial: status = 'ativo' ORDER BY data_criacao DESC LIMIT 12.
CREATE INDEX idx_produtos_status_data_criacao ON produtos (status, data_criacao);

-- Contador de notificações não lidas, consultado a cada 30 s em cada aba aberta.
CREATE INDEX idx_notificacoes_usuario_lida ON notificacoes (usuario_id, lida);
