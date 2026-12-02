# Diagnóstico + Plano: "usuário final/cliente" no menu Usuários do GLPI

## Contexto
O Ldesk (frontend em `/home/juin/dev/listados/Ldesk`) permite abrir tickets informando apenas um e-mail
como requerente (cliente sem login no GLPI). A demanda era: fazer o menu de usuários (Ldesk) listar
esses "usuários finais" separadamente dos usuários comuns/staff. A hipótese inicial era que esse
cliente já é criado como um `User` real no GLPI, sem perfil associado.

## O que a investigação encontrou (diagnóstico)

**A hipótese não se confirma.** Nem o GLPI core, nem o Ldesk, criam um registro `User` (linha em
`glpi_users`) para um requerente identificado só por e-mail.

### Como funciona hoje

1. **Ldesk → GLPI**: ao criar ticket com um e-mail digitado como requerente/observador,
   o frontend monta o ator como:
   ```js
   { itemtype: "User", items_id: 0, use_notification: 1, alternative_email: "<email>" }
   ```
   e envia via `POST /apirest.php/Ticket` (`Ldesk/src/jsx/components/Ticket/CreateTicket.jsx:145-190`,
   `Ldesk/src/services/GlpiService.js:253-276`). Para adicionar ator em ticket existente, é
   `POST /apirest.php/Ticket/{id}/Ticket_User` com o mesmo padrão
   (`Ldesk/src/jsx/components/Ticket/EditTicket.jsx:827-850`).
   Não existe nenhuma chamada `POST /User` no Ldesk (`GlpiService.js` só tem GET/PUT/DELETE de User).

2. **GLPI core**: esse padrão (`users_id/items_id = 0` + `alternative_email`) é o mecanismo nativo de
   "ator anônimo" do GLPI (`glpi/src/CommonITILActor.php:76-86`, `379-410`), usado tanto pelo portal
   anônimo/self-service (`glpi/front/tracking.injector.php:79-88`) quanto por atores adicionados por
   e-mail avulso. **Nenhum `User` é criado** — a pessoa existe só como string `alternative_email` dentro
   de `glpi_tickets_users`/`glpi_tickets_suppliers`.

3. O único caminho no GLPI 10.0.18 que cria um `User` real a partir de um e-mail é o **mailgate**
   (`glpi/src/MailCollector.php:1098,1118,1139` → `User::getOrImportByEmail()`,
   `glpi/src/User.php:5268-5321`), e mesmo assim só quando existe um servidor LDAP configurado com
   "importar por e-mail" (`AuthLDAP::getServersWithImportByEmailActive()` /
   `ldapImportUserByServerId`, `glpi/src/AuthLDAP.php:2842`). Sem LDAP, cai no mesmo comportamento
   anônimo do item 2. Quando um `User` é criado por esse caminho, ele **sempre** recebe um perfil
   (via regra de importação ou `Profile::getDefault()`, `glpi/src/User.php:877-933`) — nunca fica
   "sem perfil".

4. Não existe plugin GLPI instalado (`glpi/files/_plugins`) relacionado a auto-registro de usuário —
   o único plugin presente é `fields` (campos customizados de Ticket/User), sem relação com isso.

5. `Contact.php` (glpi/src/Contact.php) é uma entidade totalmente separada (contatos de
   fornecedor), sem relação com este fluxo.

### Como filtrar "usuário sem perfil" no GLPI (mecanismo nativo já existente)

- Search option `id 20` de `User::rawSearchOptions()` (`glpi/src/User.php:3912-3932`) já faz
  `LEFT JOIN glpi_profiles_users` → `glpi_profiles`.
- Convenção padrão do GLPI para "campo vazio": `searchtype=contains` + `value=^$` vira
  `field IS NULL` (`glpi/src/Search.php:9353-9390`), isolando quem não tem nenhuma linha em
  `glpi_profiles_users`. Dá pra montar isso como parâmetro de busca:
  `criteria[0][field]=20&criteria[0][searchtype]=contains&criteria[0][value]=^$`.
- No lado PHP, o jeito canônico de checar é `Profile_User::getForUser($users_id)` retornando vazio.
- Via API REST, dá pra usar os mesmos `criteria` acima em `GET /apirest.php/search/User`.

## Conclusão do diagnóstico

Como o cliente por e-mail **não vira `User`** hoje, o requisito "menu de usuários deve mostrar a
lista de usuários finais" não pode ser implementado filtrando `glpi_users` — porque esses "clientes"
simplesmente não estão nessa tabela. Existiam duas opções:

- **(a)** Manter o modelo atual (sem `User` para o cliente) e listar "solicitantes anônimos" a partir
  de `Ticket_User.alternative_email` (não via tela de Usuários).
- **(b)** Mudar o fluxo do Ldesk para de fato criar um `User` real (via `POST /User`) para cada
  e-mail novo, com um perfil dedicado tipo "Self-Service"/cliente, e usar o filtro nativo do GLPI
  na tela de Usuários para separar esses "usuários finais" dos usuários comuns.

**Decisão: seguir com a opção (b).** Seção abaixo detalha a implementação no Ldesk.

---

## Implementação da opção (b) no Ldesk

### Objetivo
Ao criar um ticket (ou adicionar ator a um ticket existente) com um e-mail que ainda não corresponde
a nenhum `User` no GLPI, o Ldesk deve criar esse `User` de fato (com um perfil "cliente final" —
ex: o perfil "Self-Service" padrão do GLPI, ou um perfil dedicado criado para isso), e então usar o
`id` desse usuário como requerente real (`items_id`/`users_id`), em vez do padrão atual
`items_id: 0 + alternative_email`.

### Pré-requisitos a confirmar antes de codar
1. **Qual perfil usar** para esses usuários — o "Self-Service" padrão do GLPI (`is_default = 1`,
   `glpi/src/Profile.php:3765-3774`) ou um perfil novo dedicado (ex: "Cliente Externo") criado pelo
   time. Recomendado: criar um perfil dedicado para poder filtrar por nome de perfil também, não só
   por "sem perfil".
2. **Entidade** em que esse `User` deve ser criado (`entities_id` — provavelmente a mesma entidade
   do ticket).
3. **Direito de API**: o token/usuário de API usado pelo Ldesk (`GlpiService.js`) precisa ter direito
   `User::CREATE` habilitado no perfil da API.

### Passo 1 — Novo endpoint de serviço no Ldesk
Em `Ldesk/src/services/GlpiService.js`, adicionar uma função `findOrCreateUserByEmail(email)`:
```js
export const findOrCreateUserByEmail = async (email) => {
  // 1. Buscar usuário existente por e-mail
  const search = await glpi.get("/search/User", {
    params: {
      criteria: [
        { field: 5, searchtype: "equals", value: email }, // 5 = e-mail (glpi_useremails)
      ],
    },
  });

  if (search.data?.data?.length) {
    return search.data.data[0]["2"]; // coluna "2" = ID do usuário
  }

  // 2. Criar usuário novo, com perfil dedicado
  const created = await glpi.post("/User", {
    input: {
      name: email,          // ou gerar um login único a partir do e-mail
      _useremails: [email],
      entities_id: <ID_DA_ENTIDADE>,
      _profiles_id: <ID_DO_PERFIL_CLIENTE_EXTERNO>,
      is_active: 1,
    },
  });

  return created.data.id;
};
```
> Confirmar o `id` do search option "e-mail" (`5` é o valor padrão do core em `User::rawSearchOptions()`,
> mas deve ser conferido no schema atual) e o formato exato aceito por `_profiles_id`/`_profiles` no
> endpoint `POST /User` da API REST do GLPI 10.0.18 (checar `glpi/apirest.md` ou testar via Postman).

### Passo 2 — Usar esse fluxo em `CreateTicket.jsx`
Em `Ldesk/src/jsx/components/Ticket/CreateTicket.jsx`, na função `buildActors` (linhas ~145-190),
trocar a resolução de e-mails livres:
```js
const buildActors = async (items) => {
  if (!items || items.length === 0) return [];
  return Promise.all(items.map(async (item) => {
    const val = String(item.value ?? "");
    if (isValidEmail(val)) {
      const usersId = await findOrCreateUserByEmail(val.trim());
      return {
        itemtype: "User",
        items_id: usersId,
        use_notification: 1,
        alternative_email: "",
      };
    }
    return {
      itemtype: "User",
      items_id: Number(val),
      use_notification: 1,
      alternative_email: "",
    };
  }));
};
```
Como `buildActors` passa a ser assíncrona, ajustar o handler de submit (onde monta `_actors`) para
`await` essa função antes de chamar `createTicketAsync`.

### Passo 3 — Usar esse fluxo em `EditTicket.jsx`
Em `Ldesk/src/jsx/components/Ticket/EditTicket.jsx` (linhas ~827-850), aplicar o mesmo padrão antes
de chamar `linkTicketActorAsync`: resolver o e-mail para um `users_id` real via
`findOrCreateUserByEmail`, e enviar `users_id` (sem `alternative_email`) para
`POST /Ticket/{id}/Ticket_User`.

### Passo 4 — Ajustar exibição de ator
Hoje `EditTicket.jsx` (linhas ~858-869) trata `users_id === 0` como "Remetente desconhecido" e exibe
`alternative_email`. Com a opção (b), o requerente sempre terá um `users_id` real — então esse
fallback deixa de ser necessário para novos tickets (mas deve ser mantido para tickets antigos já
criados com `alternative_email`, por compatibilidade retroativa).

### Passo 5 — Menu de Usuários no Ldesk
Adicionar/ajustar a tela de listagem de usuários do Ldesk para separar "usuários finais" via a busca
nativa do GLPI:
- Se optar pelo perfil dedicado: filtrar por `criteria[field]=20&searchtype=equals&value=<Nome do Perfil>`.
- Se optar por "sem perfil": usar `criteria[field]=20&searchtype=contains&value=^$` (ver seção de
  diagnóstico acima).
- Endpoint: `GET /apirest.php/search/User` com esses `criteria`.

### Riscos / pontos de atenção
- **Duplicidade de usuários**: se dois tickets diferentes usarem o mesmo e-mail antes do primeiro
  `POST /User` terminar (condição de corrida), pode criar usuários duplicados. Mitigar com busca
  antes de criar (já contemplado no Passo 1) e, se necessário, tratar erro de "e-mail já em uso" no
  `POST /User` como fallback para buscar de novo.
- **Login/`name` único**: o campo `name` do `User` no GLPI precisa ser único — usar o e-mail como
  login pode colidir se já existir um `User` de staff com esse mesmo `name`. Validar necessidade de
  gerar um login diferente (ex: prefixo `ext_` + hash) versus usar o e-mail diretamente.
- **Volume de dados**: cada cliente novo vira uma linha permanente em `glpi_users` — validar se isso
  é aceitável a longo prazo (crescimento da tabela, exibição em outros relatórios que listam `User`).
- **Notificações**: confirmar que o novo `User` criado por e-mail continua recebendo notificações da
  mesma forma que o `alternative_email` recebia hoje (`use_notification: 1` + e-mail cadastrado em
  `glpi_useremails` como primário).

## Verificação end-to-end sugerida
1. Criar ticket no Ldesk usando um e-mail novo como requerente → conferir no GLPI
   (Administração > Usuários) que um `User` foi criado com o perfil esperado.
2. Repetir com o mesmo e-mail em um segundo ticket → confirmar que reaproveita o `User` existente
   (não duplica).
3. Verificar notificação de e-mail é enviada normalmente para esse novo `User` (ver fluxo de fila
   documentado no `CLAUDE.md` do projeto GLPI).
4. Na tela de usuários do Ldesk, aplicar o filtro (perfil dedicado ou `^$`) e confirmar que só
   aparecem os usuários finais, não o staff.
