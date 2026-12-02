# Ambiente de teste IMAP (somente DEV)

Simula uma caixa de suporte com milhares de e-mails para ensaiar a coleta do GLPI (receptor de e-mails) sem tocar em caixas reais e sem consumir a cota de envio do Gmail/Workspace. Contexto e plano: `Plans/Emails/mailgate.txt`.

| Serviço | Para quê | Acesso |
|---|---|---|
| GreenMail | Servidor IMAP/SMTP falso (caixa `meajuda`) | IMAP `127.0.0.1:3143`, sem TLS |
| Roundcube | Webmail para ver pastas, arquivar e mover | http://localhost:8082 |
| Mailpit | Captura os e-mails **enviados** pelo GLPI | http://localhost:8025 |

Login nos dois: usuário `meajuda`, senha `meajuda123` (e-mail fictício `meajuda@portalnomades.test`). O GreenMail guarda tudo em memória: reiniciar o container zera a caixa.

## Subir

```bash
docker compose up -d --build   # na raiz: o GLPI precisa estar no ar (rede glpi_nginx-proxy)
cd imap-test && docker compose up -d
python3 seed_emails.py seed          # 6000 e-mails antigos na INBOX (~4 min); --count para outro total
python3 seed_emails.py status
```

## Comandos do `seed_emails.py`

| Comando | O que faz |
|---|---|
| `init` | Cria as pastas `GLPI`, `GLPI-Processados`, `GLPI-Recusados`, `Historico-Zendesk`, `Archive` |
| `seed [--count N] [--unread-ratio 0.05]` | Carrega e-mails antigos na INBOX (a maioria lida; 10% com assunto `Re: [Nomades #N] ...`) |
| `deliver [--count N] [--kind mix\|new\|zendesk-reply\|auto]` | Simula e-mails novos pós-virada: entram na INBOX **e** na pasta `GLPI` (o que o filtro do Gmail faria) |
| `archive --before AAAA-MM-DD` | Simula arquivar a INBOX: copia para `Historico-Zendesk` e `Archive` e remove da INBOX |
| `status` | Total e não lidos por pasta |
| `reset` | Apaga todas as mensagens de todas as pastas |

O formato do assunto de resposta do Zendesk (`[Nomades #N]`) é ilustrativo; ajuste `ZENDESK_SUBJECT` no script quando tivermos um exemplo real.

## Coletor no GLPI

Dentro do container `glpi-web` os serviços respondem pelo nome do container:

- Servidor `imap-test-greenmail`, porta `3143`, IMAP, **sem SSL/TLS** (string: `{imap-test-greenmail:3143/imap/notls}GLPI`)
- Login `meajuda`, senha `meajuda123`
- Pasta de recebidos `GLPI`; aceitados `GLPI-Processados`; recusados `GLPI-Recusados`
- Nome do coletor: `meajuda@portalnomades.test`
- Para as notificações (`/front/notificationmailingsetting.form.php`): modo SMTP, servidor `imap-test-mailpit`, porta `1025`, **sem** SSL/TLS, **login e senha SMTP vazios** (o Mailpit não autentica; se o login for preenchido, o GLPI exige senha). Use `meajuda@portalnomades.test` só como e-mail do administrador/remetente. Se a senha SMTP antiga não decifra (chave diferente), salve com a senha em branco.

## Cenários para ensaiar

1. **Pasta GLPI vazia:** "Obter e-mails agora" deve informar 0 mensagens disponíveis, com 6000 na INBOX.
2. **Virada:** `deliver --count 5`, coletar e conferir os chamados e as pastas de aceitados/recusados (a regra *Auto-Reply Auto-Submitted* recusa os `auto`).
3. **Armadilha dos não lidos:** aponte um coletor para a INBOX com "Coletar apenas emails não lidos" e veja que ele examina só os primeiros ~260 e-mails.
4. **Arquivamento:** `archive --before AAAA-MM-DD` e confirme que o coletor da pasta `GLPI` não muda.
5. **Respostas `[Nomades #N]`:** observe se viram acompanhamento de chamados existentes.

## Limitações

Isto valida o lado do GLPI. Não reproduz o Gmail: um marcador do Gmail permite a mesma mensagem em várias pastas e aqui o filtro é simulado por cópia; também não cobre senha de app, o filtro `deliveredto:` nem o comportamento do IMAP do Gmail. Para isso, use uma conta Gmail gratuita de teste.

## Parar e limpar

```bash
docker compose down        # mantém o volume do Roundcube
docker compose down -v     # remove tudo
```
