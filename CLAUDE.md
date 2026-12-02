# CLAUDE.md

Este arquivo orienta o Claude Code (claude.ai/code) ao trabalhar com o código deste repositório.

## Visão Geral do Projeto

Esta é uma implantação customizada do **GLPI v10.0.18** (gerenciamento de serviços de TI open-source) para a organização Listados. O código-fonte do GLPI fica em `glpi/` e é servido diretamente via volume Docker, então edições em `glpi/` entram em vigor sem reconstruir a imagem.

## Executando o Projeto

```bash
cp .env.example .env   # apenas na primeira vez — preencha as credenciais do banco e o virtual host
docker compose up -d --build
```

A aplicação fica disponível em `http://localhost:8080`. Na primeira inicialização do container, o `init.sh` copia o código da imagem para o volume montado e cria os subdiretórios necessários em `glpi/files/`.

## Arquitetura

| Caminho | Finalidade |
|---|---|
| `glpi/` | Código-fonte completo do GLPI (PHP). Montado como volume no container em `/var/www/html`. |
| `glpi/src/` | Classes PSR-4 do GLPI (namespace `Glpi\*`). Lógica de negócio principal. |
| `glpi/front/` | Páginas PHP de entrada da UI (um arquivo por página). |
| `glpi/ajax/` | Scripts de endpoints AJAX. |
| `glpi/css_compiled/` | CSS minificado pré-compilado para todos os temas do GLPI (um arquivo por paleta). |
| `glpi/templates/` | Templates Twig. |
| `glpi/config/` | Configuração de runtime (`config_db.php`, `glpicrypt.key`). Ignorado pelo git; gerado pelo instalador. |
| `glpi/files/` | Dados de runtime (`_sessions`, `_cache`, `_log`, etc.). Ignorado pelo git. |
| `logos/` | Logos customizados da Listados. Copiados para `glpi/pics/logos/` durante o build da imagem Docker. |
| `config/000-default.conf` | Vhost do Apache — DocumentRoot em `glpi/public/`, todas as requisições redirecionadas para `index.php`. |
| `init.sh` | Entrypoint do container: cópia dos arquivos na primeira execução + criação de diretórios, depois `apache2-foreground`. |

## Customizações Aplicadas ao GLPI

Estas são as alterações intencionais feitas sobre o código upstream do GLPI:

### 1. Cores dos Status ITIL (`glpi/css_compiled/css_palettes_*.min.css`)

Todos os arquivos de paleta foram editados para sobrescrever as classes CSS `.itilstatus` e `.validationstatus`:

| Status | Cor |
|---|---|
| `new` | Amarelo `#FFFF00` |
| `assigned` | Vermelho `#FF0000` |
| `solved` | Verde `#008000` |
| `closed` | Cinza `#808080` |

Ao atualizar as cores dos status, **todos os arquivos de paleta** (`css_palettes_flood.min.css`, `css_palettes_auror.min.css`, etc.) devem ser atualizados de forma consistente.

### 2. Supressão de Notificações (`glpi/src/NotificationTargetCommonITILObject.php`)

O case de notificação `FOLLOWUP_AUTHOR` (~linha 965) está comentado para impedir que o autor do followup receba sua própria notificação.

## Seeder de Tickets (somente DEV)

O GLPI não tem mecanismo nativo de seed. O script `glpi/seeders/seed_tickets.php` cria tickets fictícios usando as classes do próprio GLPI (`Ticket::add`, `ITILFollowup`, `ITILSolution`), então atores, logs e regras de negócio ficam consistentes. Fica dentro de `glpi/` porque só esse diretório é montado no container.

```bash
docker exec -u www-data glpi-web php /var/www/html/seeders/seed_tickets.php [quantidade] [--force]
```

- Quantidade padrão: **170**. Sem `--force`, aborta se já existirem tickets `[SEED]`.
- Todos os tickets recebem o prefixo `[SEED]` no nome (útil para limpeza seletiva; `scripts/clean_tickets.sql` apaga **todos** os tickets e usuários exceto `glpi`).
- Roda como usuário `glpi` (id 2) e **desativa as notificações** durante a execução, então nada entra em `glpi_queuednotifications`.
- Distribui status em ~25% novo, ~35% atribuído, ~20% solucionado, ~20% fechado, com datas retroativas (últimos 90 dias). Requerentes, técnicos, entidades e categorias são lidos do banco.
- Nunca rodar contra produção. Não usar dados reais do dump (`scripts/dump-glpi-*.sql` tem e-mails de clientes).

### Seeder de Usuários (somente DEV)

`glpi/seeders/seed_users.php` segue o mesmo padrão (usa `User::add`, roda como `glpi`, notificações desativadas, aborta se já houver usuários `seed.*` sem `--force`):

```bash
docker exec -u www-data glpi-web php /var/www/html/seeders/seed_users.php [quantidade] [--force]
```

- Quantidade padrão: **50**. Login `seed.<nome>.<sobrenome>.<n>`, e-mail fictício `@example.com`, senha de todos `Seed@12345`.
- Perfis: ~70% Padrão, ~20% Técnico, ~10% Gerente; entidade sorteada entre as existentes.
- Limpeza: `DELETE`/purge dos usuários com `name LIKE 'seed.%'` (ou `scripts/clean_tickets.sql`, que apaga todos exceto `glpi`).

## Troubleshooting: tickets/usuários "sumindo" após importar dump (403 `ERROR_RIGHT_MISSING`)

**Sintoma:** o banco tem mais tickets do que a UI mostra (ex.: 218 no banco, 58 na lista), e requisições como `GET /apirest.php/User/{id}` retornam 403 `["ERROR_RIGHT_MISSING", ...]` mesmo com Super-Admin. Reflete também no Ldesk (ex.: solicitante do ticket não aparece, pois o `/User/{id}` falha).

**Causa:** o cache do GLPI (`glpi/files/_cache`) guarda a lista de subentidades por entidade (chave `sons_cache_glpi_entities_<id>`). Depois de importar um dump, o cache antigo pode ficar com `[0]` para a entidade raiz, mesmo com as filiais existindo no banco. No login, `Session::loadEntity()` usa esse cache, então `glpiactiveentities` fica só com a entidade 0 (mesmo com `glpiactive_entity_recursive = 1`). Efeitos:
- Só aparecem tickets da entidade 0.
- `Session::canViewAllEntities()` (`glpi/src/Session.php`) fica falso, e `User::canViewItem()` (`glpi/src/User.php`) só libera usuários com perfil em alguma entidade ativa. Usuários sem perfil (ex.: solicitantes) dão 403.

**Diagnóstico:**
```bash
# Entidades ativas da sessão (deve listar todas, não só a 0)
docker exec glpi-web sh -c 'grep -ao "glpiactiveentities|a:[0-9]*:{[^}]*}" /var/www/html/files/_sessions/sess_* | head'
# Cache de subentidades da raiz (deve incluir 0,1,2,3...)
docker exec -u www-data glpi-web php -r 'define("GLPI_ROOT","/var/www/html"); include GLPI_ROOT."/inc/includes.php"; print_r(getSonsOf("glpi_entities",0));'
```

**Correção:**
```bash
docker exec -u www-data glpi-web php bin/console cache:clear
```
Depois, **fazer logout e login de novo** no GLPI e no Ldesk: a sessão ativa guarda a lista antiga de entidades, e limpar o cookie do navegador não renova isso. Rodar o `cache:clear` sempre que importar um dump.

**Outra causa possível (perfil não recursivo):** se o vínculo do perfil em `glpi_profiles_users` tem `is_recursive = 0`, o usuário só enxerga a entidade do vínculo. Para Super-Admin, o vínculo da entidade 0 deve ser recursivo (`UPDATE glpi_profiles_users SET is_recursive = 1 WHERE users_id = <id> AND entities_id = 0`).

## Notificações por E-mail (fluxo e troubleshooting)

Configuração validada em produção (helpdesk.nomades.listados.com.br) em 2026-07-06.

### Como funciona o envio

- O botão **"Enviar um e-mail de teste para o administrador"** (Configurar → Notificações) envia direto via SMTP, **sem passar pela fila** (`glpi/src/NotificationMailing.php`).
- Notificações de ticket (novo ticket, followup, etc.) entram na fila `glpi_queuednotifications` e só são enviadas quando a ação automática **`queuednotification`** roda (`glpi/src/QueuedNotification.php::cronQueuedNotification`).
- Cada notificação é segurada por **pelo menos 1 minuto** na fila antes do envio. Com o cron a cada 5 minutos, o atraso normal de entrega é de **até ~6 minutos** — não é defeito.

### Configuração atual em produção

- Ação automática `queuednotification`: modo **CLI**, frequência **5 minutos**, status Agendado.
- A coleta de e-mails (`mailgate`) e a fila dependem do cron CLI (`php /var/www/html/front/cron.php`) rodando no servidor.

### Checklist de troubleshooting (nesta ordem)

1. **Fila** (`/front/queuednotification.php`): se o e-mail **não aparece** na fila, o problema é na configuração da notificação ou do ator; se aparece e **fica preso**, o problema é no envio (cron/SMTP).
2. **Cron** (Configurar → Ações automáticas → `queuednotification`): verificar os logs de execução da ação.
3. **Global**: Configurar → Notificações → "Habilitar acompanhamento via e-mail" = Sim.
4. **Evento**: Configurar → Notificações → Notificações → "Ticket novo" ativa, com "Requerente" na aba Destinatários.
5. **Ator do ticket**: o requerente precisa estar com "Acompanhamento por e-mail" = Sim e e-mail preenchido (o padrão vem das preferências do usuário).

## Ambiente de teste IMAP (somente DEV)

`imap-test/` tem um `docker-compose.yml` próprio (GreenMail = IMAP/SMTP falso, Roundcube = webmail, Mailpit = captura de e-mails enviados) e o script `seed_emails.py`, que carrega 6000 e-mails fictícios na INBOX e simula a virada (filtro do Gmail, arquivamento). Serve para ensaiar a coleta do receptor de e-mails sem tocar em caixas reais. Uso e cenários: `imap-test/README.md`. O plano de inclusão do e-mail de suporte (marcador `GLPI` no Gmail) está em `Plans/Emails/mailgate.txt`.

Pontos que importam ao mexer no receptor (`glpi/src/MailCollector.php`):
- A pasta de aceitos/recusados só age **depois** do processamento; não filtra o que é lido. Sem ela, o e-mail processado é removido da pasta lida.
- O GLPI lê da mensagem mais antiga para a mais nova e examina no máximo "lote + 250" por execução. "Coletar apenas emails não lidos" **não** resolve uma caixa com milhares de e-mails já lidos: ele nunca chega aos novos.
- Não há filtro por data. Para não importar o histórico, aponte o coletor para uma pasta/marcador novo e vazio.

## Documentação de Referência

| Recurso | URL |
|---|---|
| Developer Documentation | https://glpi-developer-documentation.readthedocs.io/en/master/index.html |
| Advanced Help | https://help.glpi-project.org/documentation/advanced |
| REST API Reference | https://glpi-rest-api.netlify.app/ |

## Variáveis de Ambiente (`.env`)

```
DB_ROOT_PASSWORD=   # senha root do MySQL
DB_NAME=glpi
DB_USER=glpi
DB_PASSWORD=glpi
VIRTUAL_HOST=       # ex: suporte.listados.com.br
LETSENCRYPT_HOST=   # igual ao VIRTUAL_HOST
LETSENCRYPT_EMAIL=  # e-mail para renovação do certificado
```

A rede `nginx-proxy` está definida como interna (`external: false` por padrão). Mude para `external: true` ao usar um nginx-proxy externo com acme-companion para TLS.
