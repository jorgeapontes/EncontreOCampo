-- Liga cada entrega ao pedido (propostas.ID) de onde ela veio.
-- Sem isso, com várias compras do mesmo comprador/produto, não dava para saber
-- qual pedido foi entregue nem a data limite certa.
ALTER TABLE `entregas`
  ADD COLUMN `proposta_id` int(11) DEFAULT NULL COMMENT 'Pedido (propostas.ID) desta entrega' AFTER `produto_id`,
  ADD KEY `idx_proposta` (`proposta_id`);
