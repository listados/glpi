# Estratégia de Integração Frontend — GLPI Listados

Documento de referência com todas as decisões e estratégias definidas para o desenvolvimento do frontend integrado à API REST do GLPI.

---

## 1. Contexto

- Backend: **GLPI v10.0.18** rodando via Docker em `suporte.listados.com.br`
- Frontend: template comprado **Karciz - React (Vite) Ticketing Admin Dashboard** (ThemeForest / DexignZone)
- Objetivo: substituir os dados mockados do template por dados reais da API REST do GLPI

---

## 2. Pré-requisitos no GLPI (configuração obrigatória)

Antes de qualquer desenvolvimento, estas configurações devem estar ativas no GLPI:

| Configuração | Caminho no GLPI | Valor |
|---|---|---|
| Ativar API REST | Configuração → Geral → API | Sim |
| Habilitar login com credenciais | Configuração → Geral → API | Sim |
| Criar API Client | Configuração → Geral → API | Gera o `app_token` |

> **Importante:** sem "Habilitar login com credenciais", o login por usuário/senha é bloqueado pelo GLPI e só funciona via `user_token` individual.

---

## 3. Estratégia de Autenticação

### Fluxo decidido: login por usuário e senha (sem `user_token`)

```
1. Usuário digita login + senha na tela de login

2. Frontend envia:
   POST /apirest.php/initSession
   Headers:
     Authorization: Basic base64(login:senha)
     App-Token: <app_token fixo da aplicação>

3. GLPI retorna:
   { "session_token": "..." }

4. Todas as requisições seguintes usam:
   Session-Token: <session_token>
   App-Token: <app_token>

5. No logout:
   GET /apirest.php/killSession
   Session-Token: <session_token>
```

### Por que essa abordagem?

- Remove a dependência do `user_token` individual (que exige configuração manual por usuário)
- O `app_token` é fixo por aplicação — fica como variável de ambiente no frontend
- O `session_token` é dinâmico por sessão — gerado no login, descartado no logout

### Expiração de sessão

O GLPI tem timeout de sessão configurável. Quando o `session_token` expira, a API retorna `401`. O interceptor Axios deve capturar esse código e redirecionar o usuário para a tela de login automaticamente.

```js
// Exemplo de interceptor de resposta
axiosInstance.interceptors.response.use(null, (error) => {
  if (error.response?.status === 401) {
    authStore.getState().logout();
    window.location.href = '/login';
  }
  return Promise.reject(error);
});
```

### Exemplo do header Basic Auth

```bash
echo -n "glpi:glpi" | base64
# Z2xwaTpnbHBp

# Header resultante:
Authorization: Basic Z2xwaTpnbHBp
```

---

## 4. Stack Técnica do Frontend

| Camada | Tecnologia | Motivo |
|---|---|---|
| Framework | React + Vite | Template já usa |
| Estilo | Bootstrap 5 + SCSS | Template já usa |
| Roteamento | React Router DOM | Template já usa |
| HTTP | **Axios** | Suporte a interceptors (injeta tokens automaticamente) |
| Estado global | **Zustand** | Leve, sem boilerplate, adequado para Vite sem Redux |

---

## 5. Variáveis de Ambiente (`.env` do frontend)

```
VITE_GLPI_BASE_URL=http://suporte.listados.com.br/apirest.php
VITE_GLPI_APP_TOKEN=<app_token gerado no GLPI>
```

---

## 6. Estrutura de Pastas Planejada

```
src/
  services/
    glpi.js          ← toda a comunicação com a API (axios + interceptors)
  store/
    authStore.js     ← session_token e dados do usuário logado (Zustand)
  hooks/
    useAuth.js       ← login() e logout()
    useTickets.js    ← getTickets(), getTicket(), createTicket(), updateTicket()
  pages/             ← páginas do template (substituir mock data aqui)
```

---

## 7. Mapeamento de Telas → Endpoints GLPI

| Tela do Template | Método | Endpoint GLPI |
|---|---|---|
| Login | POST | `/initSession` |
| Logout | GET | `/killSession` |
| Dashboard (cards/gráficos) | GET | `/Ticket` com filtros de status |
| Lista de Tickets | GET | `/Ticket` com paginação e ordenação |
| Detalhe do Ticket | GET | `/Ticket/{id}` + `/Ticket/{id}/ITILFollowup` |
| Criar Ticket | POST | `/Ticket` |
| Editar Ticket | PUT | `/Ticket/{id}` |
| Adicionar Followup | POST | `/Ticket/{id}/ITILFollowup` |
| Perfil do Usuário | GET | `/User/{id}` |
| Dados do usuário logado | GET | `/User/me` |
| Soluções do Ticket | GET | `/Ticket/{id}/ITILSolution` |
| Anexos do Ticket | GET | `/Ticket/{id}/Document_Item` |

---

## 8. Ordem de Desenvolvimento (prioridade)

1. **Configurar GLPI** — habilitar API, login com credenciais, gerar `app_token`
2. **Estrutura base** — instalar Axios e Zustand, criar `.env`, montar `src/services/glpi.js`
3. **Login** — substituir formulário do template para chamar `initSession` (desbloqueia todo o resto)
4. **Interceptor Axios** — injetar `Session-Token` e `App-Token` automaticamente em todas as requisições
5. **Lista de Tickets** — trocar mock data da tabela por `GET /Ticket`
6. **Detalhe do Ticket** — `GET /Ticket/{id}` com followups
7. **Criar / Editar Ticket** — formulários do template → `POST /Ticket` e `PUT /Ticket/{id}`

---

## 9. Observações Técnicas

- **CORS**: o Apache do GLPI pode precisar de cabeçalhos CORS configurados para aceitar requisições do domínio do frontend. Verificar no `000-default.conf` se necessário.
- **Sessão**: armazenar o `session_token` em memória (Zustand) ou `sessionStorage` — evitar `localStorage` por segurança.
- **App-Token**: se o API Client foi criado com um `app_token`, ele é **obrigatório** em todas as chamadas — o GLPI rejeita requisições sem ele. O token ficará exposto no bundle do Vite, o que é aceitável (é público por design, identifica a aplicação, não o usuário).
- **Paginação**: a API do GLPI usa o header `Range` (ex: `Range: 0-49`) para paginar resultados. O total de registros vem no header de resposta `Content-Range` (ex: `Content-Range: 0-49/320`) — use esse valor para calcular o número de páginas.
- **HTTPS**: a autenticação Basic envia credenciais em base64 (não criptografado). Em produção, **sempre use HTTPS** para proteger login e `session_token`.

---

## 10. Tratamento de Erros da API

| Código HTTP | Causa provável | Ação recomendada |
|---|---|---|
| `401` | Sessão expirada ou `app_token` inválido | Redirecionar para login |
| `400` | Parâmetros inválidos no corpo da requisição | Exibir mensagem de validação |
| `403` | Usuário sem permissão no GLPI | Exibir erro de acesso negado |
| `206` | Resposta parcial (paginação ativa) | Comportamento normal — ler `Content-Range` |