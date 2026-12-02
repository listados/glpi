#!/usr/bin/env python3
"""Carga e simulação de e-mails no servidor IMAP de teste (somente DEV).

Só usa a biblioteca padrão do Python. Fala IMAP com o GreenMail em
127.0.0.1:3143 (veja docker-compose.yml). Tudo é fictício (domínios .test e
example.*); nunca use dados reais do cliente aqui.

Comandos:
  init                   cria as pastas (GLPI, GLPI-Processados, GLPI-Recusados,
                         Historico-Zendesk, Archive)
  seed [--count 6000]    carrega e-mails antigos na INBOX (a maioria já lida)
  deliver [--count 5]    simula e-mails novos pós-virada: caem na INBOX e na
                         pasta GLPI (o que o filtro do Gmail faria)
  archive --before AAAA-MM-DD
                         simula "arquivar a INBOX": copia para Historico-Zendesk
                         e para Archive e remove da INBOX
  status                 mostra total e não lidos por pasta
  reset                  apaga todas as mensagens de todas as pastas

Variáveis: IMAP_HOST, IMAP_PORT, IMAP_USER, IMAP_PASS.
"""

import argparse
import imaplib
import os
import random
import re
import sys
import time
from datetime import datetime, timedelta, timezone
from email.message import EmailMessage
from email.utils import format_datetime, formataddr

HOST = os.environ.get("IMAP_HOST", "127.0.0.1")
PORT = int(os.environ.get("IMAP_PORT", "3143"))
USER = os.environ.get("IMAP_USER", "meajuda")
PASSWORD = os.environ.get("IMAP_PASS", "meajuda123")

MAILBOX = "meajuda@portalnomades.test"
FOLDERS = ["GLPI", "GLPI-Processados", "GLPI-Recusados", "Historico-Zendesk", "Archive"]
TZ = timezone(timedelta(hours=-3))

FIRST = ["Ana", "Bruno", "Carla", "Diego", "Elisa", "Fábio", "Gabriela", "Hugo", "Isabela",
         "João", "Karina", "Lucas", "Marina", "Nelson", "Olívia", "Paulo", "Renata", "Sérgio"]
LAST = ["Almeida", "Barbosa", "Cardoso", "Dias", "Ferreira", "Gomes", "Lima", "Martins",
        "Nogueira", "Oliveira", "Pereira", "Ribeiro", "Santos", "Teixeira", "Vieira"]
DOMAINS = ["example.com", "example.org", "example.net", "exemplo.test", "cliente.test"]
TOPICS = [
    "Segunda via do boleto de aluguel", "Dúvida sobre reajuste do contrato",
    "Pagamento não identificado", "Solicitação de reparo no imóvel",
    "Agendamento de vistoria", "Atualização cadastral", "Problema ao acessar o portal",
    "Informe de rendimentos", "Rescisão de contrato", "Dúvida sobre taxa de condomínio",
    "Renovação de contrato", "Comprovante de pagamento", "Cobrança em duplicidade",
]
OPENINGS = ["Bom dia,", "Boa tarde,", "Olá,", "Prezados,", "Boa noite,"]
BODIES = [
    "Gostaria de ajuda com o assunto acima. Podem me retornar ainda hoje?",
    "Estou tentando resolver isso há alguns dias e não consegui. Segue meu contato.",
    "Preciso de uma posição sobre o andamento da minha solicitação.",
    "Anexei o comprovante para conferência. Aguardo a confirmação.",
    "Houve uma divergência no valor e gostaria de entender o motivo.",
]
ZENDESK_SUBJECT = "[Nomades #{n}] {topic}"  # formato ilustrativo: ajuste ao real do Zendesk


def connect():
    last = None
    for _ in range(30):
        try:
            imap = imaplib.IMAP4(HOST, PORT)
            imap.login(USER, PASSWORD)
            return imap
        except (OSError, imaplib.IMAP4.error) as exc:
            last = exc
            time.sleep(2)
    sys.exit(f"Não foi possível conectar em {HOST}:{PORT} como {USER}: {last}")


def person(rng):
    name = f"{rng.choice(FIRST)} {rng.choice(LAST)}"
    login = f"{name.lower().replace(' ', '.')}{rng.randint(1, 999)}"
    login = login.translate(str.maketrans("áàâãéêíóôõúç", "aaaaeeiooouc"))
    return name, f"{login}@{rng.choice(DOMAINS)}"


def build(rng, idx, when, subject=None, headers=None, attach=False):
    name, addr = person(rng)
    topic = rng.choice(TOPICS)
    msg = EmailMessage()
    msg["From"] = formataddr((name, addr))
    msg["To"] = MAILBOX
    msg["Subject"] = subject or topic
    msg["Date"] = format_datetime(when)
    msg["Message-ID"] = f"<seed-{when:%Y%m%d%H%M%S}-{idx}-{rng.randint(0, 10**6)}@{addr.split('@')[1]}>"
    for key, value in (headers or {}).items():
        msg[key] = value
    msg.set_content(f"{rng.choice(OPENINGS)}\n\n{rng.choice(BODIES)}\n\nAtenciosamente,\n{name}\n")
    if attach:
        msg.add_attachment(b"Comprovante ficticio\n" * 20, maintype="text", subtype="plain",
                           filename="comprovante.txt")
    return msg


def append(imap, folder, msg, when, seen):
    flags = "(\\Seen)" if seen else None
    typ, data = imap.append(folder, flags, imaplib.Time2Internaldate(when), msg.as_bytes())
    if typ != "OK":
        sys.exit(f"Falha ao gravar em {folder}: {data}")


def cmd_init(imap, _args):
    for folder in FOLDERS:
        typ, data = imap.create(folder)
        print(f"{folder}: {'criada' if typ == 'OK' else 'já existe'}")


def cmd_seed(imap, args):
    cmd_init(imap, args)
    rng = random.Random(args.random_seed)
    now = datetime.now(TZ)
    span = 540 * 24 * 3600  # ~18 meses de histórico
    print(f"Gravando {args.count} e-mails antigos na INBOX...")
    for i in range(args.count):
        when = now - timedelta(seconds=rng.randint(24 * 3600, span))
        subject = None
        if rng.random() < 0.10:  # parte do histórico veio de respostas a tickets do Zendesk
            subject = "Re: " + ZENDESK_SUBJECT.format(n=rng.randint(1, 9000), topic=rng.choice(TOPICS))
        msg = build(rng, i, when, subject=subject, attach=rng.random() < 0.03)
        append(imap, "INBOX", msg, when, seen=rng.random() >= args.unread_ratio)
        if (i + 1) % 500 == 0:
            print(f"  {i + 1}/{args.count}")
    print("Concluído.")
    cmd_status(imap, args)


def cmd_deliver(imap, args):
    rng = random.Random(args.random_seed or int(time.time()))
    now = datetime.now(TZ)
    for i in range(args.count):
        kind = args.kind if args.kind != "mix" else rng.choices(
            ["new", "zendesk-reply", "auto"], weights=[60, 25, 15])[0]
        headers, subject = {}, None
        if kind == "zendesk-reply":
            subject = "Re: " + ZENDESK_SUBJECT.format(n=rng.randint(1, 50), topic=rng.choice(TOPICS))
        elif kind == "auto":
            subject = "Resposta automática: " + rng.choice(TOPICS)
            headers["Auto-Submitted"] = "auto-replied"
        when = now - timedelta(seconds=rng.randint(0, 30))
        msg = build(rng, f"new{i}", when, subject=subject, headers=headers)
        append(imap, "INBOX", msg, when, seen=False)  # a INBOX continua recebendo
        append(imap, "GLPI", msg, when, seen=False)   # o "filtro" aplica o marcador GLPI
        print(f"entregue [{kind}]: {msg['Subject']}")


def cmd_archive(imap, args):
    cutoff = datetime.strptime(args.before, "%Y-%m-%d")
    imap.select("INBOX")
    typ, data = imap.uid("SEARCH", None, "BEFORE", cutoff.strftime("%d-%b-%Y"))
    uids = data[0].split() if typ == "OK" and data[0] else []
    print(f"{len(uids)} e-mails anteriores a {args.before} na INBOX.")
    for start in range(0, len(uids), 500):
        batch = b",".join(uids[start:start + 500]).decode()
        for dest in (args.label, "Archive"):
            typ, data = imap.uid("COPY", batch, dest)
            if typ != "OK":
                sys.exit(f"Falha ao copiar para {dest}: {data}")
        imap.uid("STORE", batch, "+FLAGS", "(\\Deleted)")
        imap.expunge()
    print("Arquivados (copiados para o marcador e para Archive, removidos da INBOX).")
    cmd_status(imap, args)


def folder_names(imap):
    typ, data = imap.list()
    names = []
    for raw in data or []:
        match = re.match(r'\([^)]*\) (?:"[^"]*"|NIL) (.+)$', raw.decode())
        if match:
            names.append(match.group(1).strip('"'))
    return names


def cmd_status(imap, _args):
    print(f"{'Pasta':<20}{'Total':>8}{'Não lidos':>12}")
    for folder in folder_names(imap):
        typ, data = imap.status(folder, "(MESSAGES UNSEEN)")
        if typ == "OK":
            text = data[0].decode()
            vals = text[text.rfind("(") + 1:text.rfind(")")].split()
            info = dict(zip(vals[0::2], vals[1::2]))
            print(f"{folder:<20}{info.get('MESSAGES', '?'):>8}{info.get('UNSEEN', '?'):>12}")


def cmd_reset(imap, _args):
    for folder in folder_names(imap):
        if imap.select(folder)[0] == "OK":
            imap.store("1:*", "+FLAGS", "(\\Deleted)")
            imap.expunge()
    print("Todas as mensagens apagadas.")
    cmd_status(imap, _args)


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawTextHelpFormatter)
    sub = parser.add_subparsers(dest="cmd", required=True)
    sub.add_parser("init")
    p = sub.add_parser("seed")
    p.add_argument("--count", type=int, default=6000)
    p.add_argument("--unread-ratio", type=float, default=0.05, help="fração de não lidos (padrão 0.05)")
    p.add_argument("--random-seed", type=int, default=42)
    p = sub.add_parser("deliver")
    p.add_argument("--count", type=int, default=5)
    p.add_argument("--kind", choices=["mix", "new", "zendesk-reply", "auto"], default="mix")
    p.add_argument("--random-seed", type=int, default=0)
    p = sub.add_parser("archive")
    p.add_argument("--before", required=True, help="AAAA-MM-DD")
    p.add_argument("--label", default="Historico-Zendesk")
    sub.add_parser("status")
    sub.add_parser("reset")
    args = parser.parse_args()

    imap = connect()
    try:
        {"init": cmd_init, "seed": cmd_seed, "deliver": cmd_deliver, "archive": cmd_archive,
         "status": cmd_status, "reset": cmd_reset}[args.cmd](imap, args)
    finally:
        try:
            imap.logout()
        except Exception:
            pass


if __name__ == "__main__":
    main()
