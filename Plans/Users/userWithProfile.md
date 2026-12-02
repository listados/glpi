# Criar usuário com perfil via API REST do GLPI

Guia para o backend do frontend criar um usuário e já atribuir um perfil (Admin, Gerente, Padrão, Super-Admin, Técnico) em uma única chamada.

Referência no código: `glpi/src/User.php` — `post_addItem` (linhas ~895-933) cria o vínculo de perfil quando o POST traz `_profiles_id`.

## 1. Pré-requisitos no GLPI (uma vez)

- **Configurar → Geral → API**: habilitar "API REST" e "login com credenciais".
- **Clientes da API**: criar/editar um cliente com o IP do backend e um **App-Token**. O `full_api_client` padrão só aceita localhost.
- `apirest.php` é servido de `glpi/public/` pelo vhost.

## 2. Conta de serviço da API

O usuário que autentica na API precisa de:

- Perfil com direito de **criar Usuários**. Super-Admin ou Admin resolvem.
- **Hierarquia** (`Profile::currentUserHaveMoreRightThan`): só atribui perfis com direitos iguais ou menores que os dele. Se o perfil pedido for maior, o GLPI **ignora o `_profiles_id` sem erro** e aplica o perfil padrão. Para atribuir Super-Admin, a conta de serviço precisa ser Super-Admin.
- Acesso à entidade informada em `_entities_id`.

## 3. Fluxo

### 3.1 Iniciar sessão
```http
POST /apirest.php/initSession
Authorization: Basic base64(usuario:senha)     # ou: Authorization: user_token <token>
App-Token: <app-token>
```
Resposta: `{ "session_token": "..." }`

Nas chamadas seguintes, enviar os headers `Session-Token` e `App-Token`.

### 3.2 Descobrir os IDs dos perfis
```http
GET /apirest.php/Profile?range=0-50
```
Mapear nome → id no backend. Não fixar números: os IDs só existem no banco de cada ambiente.

### 3.3 Criar usuário já com perfil
```http
POST /apirest.php/User
Session-Token: <session_token>
App-Token: <app-token>
Content-Type: application/json

{
  "input": {
    "name": "joao.silva",
    "password": "Senha@123",
    "password2": "Senha@123",
    "realname": "Silva",
    "firstname": "João",
    "is_active": 1,
    "_useremails": ["joao@listados.com.br"],
    "_profiles_id": 4,
    "_entities_id": 0,
    "_is_recursive": 1
  }
}
```
Resposta: `{ "id": N, "message": "..." }`

### 3.4 Verificar
```http
GET /apirest.php/User/N/Profile_User
```
Confirme que o perfil foi aplicado (a falha silenciosa da hierarquia é possível).

## 4. Campos

| Campo | Observação |
|---|---|
| `name` | Login. Obrigatório e único. |
| `password`, `password2` | Devem ser iguais. Sem eles, só entra via LDAP/SSO. |
| `_useremails` | Array de strings. |
| `_profiles_id` | Cria o vínculo em `glpi_profiles_users` com `is_dynamic=0`. |
| `_entities_id` | Entidade onde o perfil vale. Sem ele, usa a entidade ativa da sessão da API (normalmente 0). |
| `_is_recursive` | 1 = vale também nas sub-entidades. |
| `profiles_id`, `entities_id` (sem `_`) | Preferências de perfil/entidade padrão do usuário. **Não** criam o vínculo. |

Sem `_profiles_id`, entra o perfil padrão (`Profile::getDefault()`), marcado como dinâmico.

Se houver regra ativa em **Administração → Regras → Direitos de usuário**, `applyRightRules` roda e o `_profiles_id` é ignorado.

## 5. Gerenciar perfis de um usuário existente

Adicionar perfil (permite vários por usuário):
```http
POST /apirest.php/Profile_User
{ "input": { "users_id": N, "profiles_id": 2, "entities_id": 0, "is_recursive": 1 } }
```

Listar vínculos:
```http
GET /apirest.php/User/N/Profile_User
```

Remover vínculo:
```http
DELETE /apirest.php/Profile_User/{id}
```

Trocar o perfil padrão (o usuário precisa já ter esse perfil vinculado, senão o GLPI rejeita — `User.php:1136`):
```http
PUT /apirest.php/User/N
{ "input": { "profiles_id": X } }
```

## 6. Atenção

- **Não chamar o GLPI direto do navegador.** Isso expõe o App-Token e as credenciais da conta de serviço. Use um backend intermediário.
- Guardar o `session_token` e renová-lo quando expirar. Usar `killSession` em uso curto.
- Sempre validar o perfil aplicado após a criação (item 3.4).

## 7. Checklist: o usuário consegue logar?

Não há configuração global extra; o login depende do estado do usuário e do vínculo de perfil.

- [ ] `is_active = 1` (enviar explicitamente na criação).
- [ ] Senha definida (`password` + `password2`) e autenticação local. Sem senha, só LDAP/SSO.
- [ ] Ao menos um vínculo de perfil em uma entidade (`_profiles_id` + `_entities_id`). Sem vínculo, o login autentica mas o GLPI nega acesso por falta de direitos.
- [ ] Perfil com direitos e interface definida:
  - **central** (Admin, Super-Admin, Técnico, Gerente): interface completa;
  - **simplificada/helpdesk** (normalmente "Padrão"): só tela de chamados.
- [ ] `date_begin` / `date_end`, se preenchidos, dentro do período válido.
- [ ] Usuário fora da lixeira (`is_deleted = 0`).

### Pontos que podem atrapalhar

- **Política de senha** (Configurar → Geral → Segurança): tamanho mínimo, complexidade e expiração valem para a senha enviada pela API. Senha fraca faz o POST falhar.
- **Expiração de senha:** se ativa, o usuário pode ser forçado a trocar a senha no primeiro login.
- **Regras de direitos ativas** podem sobrescrever o `_profiles_id` enviado.
- **Entidade:** o perfil só vale na entidade vinculada. Use `_is_recursive: 1` para incluir subentidades.

### Verificação após criar

1. `GET /apirest.php/User/N` → conferir `is_active: 1`.
2. `GET /apirest.php/User/N/Profile_User` → conferir perfil e entidade.
3. Testar login real na interface, ou `initSession` com as credenciais do novo usuário.
