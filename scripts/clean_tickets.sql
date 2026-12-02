-- Limpeza de todos os tickets e dados relacionados, e de todos os usuarios
-- exceto o principal 'glpi'. Preserva perfis, SLA/OLA (configuracao),
-- calendarios, notificacoes, SMTP/IMAP e demais configuracoes do GLPI.
-- ATENCAO: irreversivel. Faca mysqldump antes de rodar em producao.
START TRANSACTION;

-- 1) Tabelas de relacionamento direto (coluna tickets_id)
DELETE FROM glpi_changes_tickets;
DELETE FROM glpi_groups_tickets;
DELETE FROM glpi_items_tickets;
DELETE FROM glpi_olalevels_tickets;
DELETE FROM glpi_problems_tickets;
DELETE FROM glpi_projecttasks_tickets;
DELETE FROM glpi_slalevels_tickets;
DELETE FROM glpi_suppliers_tickets;
DELETE FROM glpi_ticketcosts;
DELETE FROM glpi_tickets_contracts;
DELETE FROM glpi_tickets_users;
DELETE FROM glpi_ticketsatisfactions;
DELETE FROM glpi_tickettasks;
DELETE FROM glpi_ticketvalidations;
DELETE FROM glpi_tickets_tickets;

-- 2) Tabelas polimorficas (itemtype='Ticket')
DELETE FROM glpi_documents_items WHERE itemtype = 'Ticket';
DELETE FROM glpi_itilfollowups WHERE itemtype = 'Ticket';
DELETE FROM glpi_logs WHERE itemtype = 'Ticket';
DELETE FROM glpi_itilsolutions WHERE itemtype = 'Ticket';
DELETE FROM glpi_queuednotifications WHERE itemtype = 'Ticket';
DELETE FROM glpi_plugin_fields_ticketinformaesadicionaisdechamados WHERE itemtype = 'Ticket';
DELETE FROM glpi_pendingreasons_items WHERE itemtype = 'Ticket';

-- 3) Desvincula (nao apaga) documentos que tinham link legado direto a um ticket
UPDATE glpi_documents SET tickets_id = 0 WHERE tickets_id > 0;

-- 4) Por fim, os tickets propriamente ditos
DELETE FROM glpi_tickets;

-- 5) Remove todos os usuarios, exceto o principal 'glpi'.
--    O GLPI nao usa FKs: e preciso limpar/desvincular cada tabela que aponta para users.
--    Se o usuario 'glpi' nao existir, @keep fica NULL e nenhum DELETE/UPDATE "<> @keep" afeta linhas.
SET @keep = (SELECT id FROM glpi_users WHERE name = 'glpi' LIMIT 1);

-- 5.1) Vinculos que so fazem sentido com o usuario (apaga)
DELETE FROM glpi_profiles_users WHERE users_id <> @keep;
DELETE FROM glpi_groups_users WHERE users_id <> @keep;
DELETE FROM glpi_useremails WHERE users_id <> @keep;
-- users_id = 0 em displaypreferences sao as preferencias globais: preservar
DELETE FROM glpi_displaypreferences WHERE users_id NOT IN (0, @keep);
DELETE FROM glpi_savedsearches_users WHERE users_id <> @keep;
DELETE FROM glpi_savedsearches WHERE users_id <> @keep;
DELETE FROM glpi_reminders_users WHERE users_id <> @keep;
DELETE FROM glpi_remindertranslations WHERE users_id <> @keep;
DELETE FROM glpi_reminders WHERE users_id <> @keep;
DELETE FROM glpi_rssfeeds_users WHERE users_id <> @keep;
DELETE FROM glpi_rssfeeds WHERE users_id <> @keep;
DELETE FROM glpi_dashboards_filters WHERE users_id <> @keep;
DELETE FROM glpi_dashboards_dashboards WHERE users_id NOT IN (0, @keep);
DELETE FROM glpi_knowbaseitems_users WHERE users_id <> @keep;
DELETE FROM glpi_items_kanbans WHERE users_id <> @keep;
DELETE FROM glpi_objectlocks WHERE users_id <> @keep;
DELETE FROM glpi_planningrecalls WHERE users_id <> @keep;
DELETE FROM glpi_planningexternalevents WHERE users_id <> @keep;
DELETE FROM glpi_reservations WHERE users_id <> @keep;
DELETE FROM glpi_notimportedemails WHERE users_id <> @keep;
DELETE FROM glpi_changes_users WHERE users_id <> @keep;
DELETE FROM glpi_problems_users WHERE users_id <> @keep;
DELETE FROM glpi_logs WHERE itemtype = 'User' AND items_id <> @keep;

-- 5.2) Itens que continuam existindo: apenas desvincula o dono/tecnico (users_id = 0)
UPDATE glpi_computers SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_monitors SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_networkequipments SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_peripherals SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_phones SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_printers SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_softwares SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_softwarelicenses SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_certificates SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_appliances SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_unmanageds SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_lines SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_items_devicesimcards SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_computers SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_monitors SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_networkequipments SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_peripherals SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_phones SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_printers SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_softwares SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_softwarelicenses SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_certificates SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_appliances SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_unmanageds SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_cartridgeitems SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_consumableitems SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_domains SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_domainrecords SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_databaseinstances SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_racks SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_enclosures SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_pdus SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_passivedcequipments SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_clusters SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_cables SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_tasktemplates SET users_id_tech = 0 WHERE users_id_tech <> @keep;

-- 5.3) Autoria em ITIL (changes/problems), projetos, KB, documentos, categorias, notas
UPDATE glpi_changes SET users_id_recipient = 0 WHERE users_id_recipient <> @keep;
UPDATE glpi_changes SET users_id_lastupdater = 0 WHERE users_id_lastupdater <> @keep;
UPDATE glpi_problems SET users_id_recipient = 0 WHERE users_id_recipient <> @keep;
UPDATE glpi_problems SET users_id_lastupdater = 0 WHERE users_id_lastupdater <> @keep;
UPDATE glpi_changetasks SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_changetasks SET users_id_editor = 0 WHERE users_id_editor <> @keep;
UPDATE glpi_changetasks SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_problemtasks SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_problemtasks SET users_id_editor = 0 WHERE users_id_editor <> @keep;
UPDATE glpi_problemtasks SET users_id_tech = 0 WHERE users_id_tech <> @keep;
UPDATE glpi_changevalidations SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_changevalidations SET users_id_validate = 0 WHERE users_id_validate <> @keep;
UPDATE glpi_projects SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_projecttasks SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_projecttasktemplates SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_knowbaseitems SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_knowbaseitems_comments SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_knowbaseitems_revisions SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_knowbaseitemtranslations SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_documents SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_itilcategories SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_notepads SET users_id = 0 WHERE users_id <> @keep;
UPDATE glpi_notepads SET users_id_lastupdater = 0 WHERE users_id_lastupdater <> @keep;
UPDATE glpi_users SET users_id_supervisor = 0 WHERE id = @keep;

-- 5.4) Por fim, os usuarios
DELETE FROM glpi_users WHERE id <> @keep;

COMMIT;

-- 6) Reinicia o auto_increment para IDs limpos em producao
--    (fora da transacao: ALTER TABLE faz commit implicito no MySQL)
ALTER TABLE glpi_tickets AUTO_INCREMENT = 1;
