#!/usr/bin/env bash
#
# Configura os processos de segundo plano do CRM-V2 via supervisor + cron.
#
# Rodar como root, informando o PAPEL da máquina:
#
#   sudo bash configurar-daemons.sh app-1     # Reverb (WebSocket)
#   sudo bash configurar-daemons.sh app-2     # fila + scheduler
#   sudo bash configurar-daemons.sh unico     # servidor único: tudo na mesma máquina
#
# `unico` (2026-12-10, docs/reducao-custos-aws.md): Reverb ouvindo só em 127.0.0.1 (o
# nginx faz o proxy do WebSocket) + fila + fila `ia` com 1 processo + scheduler.
#
# Os dois nós são idênticos em código; o que muda é qual processo roda em cada um.
# Ver docs/deploy-aws.md §1 ("Distribuição de papéis entre os dois nós").
#
# É IDEMPOTENTE.

set -euo pipefail

APP_DIR=/var/www/crm
APP_USER=ubuntu
PAPEL="${1:-}"

if [ "$PAPEL" != "app-1" ] && [ "$PAPEL" != "app-2" ] && [ "$PAPEL" != "unico" ]; then
  echo "ERRO: informe o papel — 'app-1' (Reverb), 'app-2' (fila + scheduler) ou 'unico'."
  exit 1
fi

# Os papéis compõem: `unico` = Reverb do app-1 + fila e scheduler do app-2.
TEM_REVERB=0; TEM_FILA=0
[ "$PAPEL" = "app-1" ] && TEM_REVERB=1
[ "$PAPEL" = "app-2" ] && TEM_FILA=1
[ "$PAPEL" = "unico" ] && TEM_REVERB=1 && TEM_FILA=1

# app-1: 0.0.0.0, para o health check do ALB alcançar a porta pela rede.
# unico: 127.0.0.1 — quem fala com o Reverb é o nginx da própria máquina, e a porta 8080
# não tem por que ficar exposta.
REVERB_BIND=0.0.0.0
[ "$PAPEL" = "unico" ] && REVERB_BIND=127.0.0.1

# 3 respostas de IA simultâneas no cluster; 1 no servidor de 4 GB (cada worker é ~80 MB).
WORKERS_IA=3
[ "$PAPEL" = "unico" ] && WORKERS_IA=1

[ -f "$APP_DIR/.env" ] || { echo "ERRO: $APP_DIR/.env não existe. Faça o deploy antes."; exit 1; }

# Começa limpando as configs deste projeto, para que trocar o papel de uma máquina não
# deixe o daemon antigo rodando junto com o novo.
rm -f /etc/supervisor/conf.d/crm-*.conf

if [ "$TEM_REVERB" = "1" ]; then
  echo "==> Reverb (WebSocket) — só neste nó"
  # ⚠️ Um Reverb só, de propósito: o ALB roteia /app/* e /apps/* para o target group
  # dele. Dois nós publicando WebSocket exigiriam sticky sessions ou um backend de
  # escalonamento — complexidade sem retorno no volume atual.
  # --host=0.0.0.0 para o health check do ALB alcançar a porta pela rede.
  cat > /etc/supervisor/conf.d/crm-reverb.conf <<CONF
[program:crm-reverb]
process_name=%(program_name)s
command=php ${APP_DIR}/artisan reverb:start --host=${REVERB_BIND} --port=8080
directory=${APP_DIR}
autostart=true
autorestart=true
user=${APP_USER}
redirect_stderr=true
stdout_logfile=/var/log/crm-reverb.log
stopwaitsecs=10
CONF

fi

if [ "$PAPEL" = "app-1" ]; then
  # Garante que o scheduler não fique ligado aqui se esta máquina já foi app-2 antes.
  # ⚠️ `|| true` em cada etapa: `crontab -l` sai com erro quando não há crontab, e `grep -v`
  # sai com erro quando o resultado é vazio. Com set -e + pipefail isso aborta o script.
  RESTO=$(crontab -u ${APP_USER} -l 2>/dev/null | grep -v 'artisan schedule:run' || true)
  printf '%s\n' "$RESTO" | grep -v '^$' | crontab -u ${APP_USER} - 2>/dev/null || \
    crontab -u ${APP_USER} -r 2>/dev/null || true
fi

if [ "$TEM_FILA" = "1" ]; then
  echo "==> Worker da fila"
  # ⚠️ --timeout=700 tem que ser MAIOR que o $timeout do job mais longo
  # (GerarExportacaoCarteiraJob declara 600). Se for menor, o worker mata o processo sem
  # passar pelo failed(), e o registro fica preso em "processando" para sempre.
  #
  # ⚠️ stopwaitsecs=720 > 700 pelo mesmo motivo, na outra ponta: no restart, o supervisor
  # precisa esperar o job terminar em vez de matá-lo no meio.
  cat > /etc/supervisor/conf.d/crm-worker.conf <<CONF
[program:crm-worker]
process_name=%(program_name)s_%(process_num)02d
command=php ${APP_DIR}/artisan queue:work redis --tries=1 --timeout=700 --sleep=1 --max-time=3600
directory=${APP_DIR}
autostart=true
autorestart=true
user=${APP_USER}
numprocs=1
redirect_stderr=true
stdout_logfile=/var/log/crm-worker.log
stopwaitsecs=720
CONF

  echo "==> Worker do assistente de IA (fila ia)"
  # ⚠️ Fila PRÓPRIA. O worker acima processa exportação de 95 s e import do TOTVS; atrás
  # dele, o chat esperaria minutos para começar a responder. Três processos = três
  # respostas ao mesmo tempo; a quarta pergunta espera alguns segundos na fila.
  #
  # ⚠️ --timeout=180 > 150 do ResponderMensagemIaJob (config ia.timeout_job), e
  # stopwaitsecs=190 > 180: no deploy, a resposta em andamento termina antes do restart.
  cat > /etc/supervisor/conf.d/crm-worker-ia.conf <<CONF
[program:crm-worker-ia]
process_name=%(program_name)s_%(process_num)02d
command=php ${APP_DIR}/artisan queue:work redis --queue=ia --tries=1 --timeout=180 --sleep=1 --max-time=3600
directory=${APP_DIR}
autostart=true
autorestart=true
user=${APP_USER}
numprocs=${WORKERS_IA}
redirect_stderr=true
stdout_logfile=/var/log/crm-worker-ia.log
stopwaitsecs=190
CONF

  echo "==> Scheduler (cron)"
  # ⚠️ Sem isto o cache warming não roda e as páginas voltam a esfriar — em silêncio,
  # sem erro nenhum. É o erro mais provável de passar despercebido no primeiro deploy.
  # A pill de fogo no Painel existe para tornar isso visível.
  CRON="* * * * * cd ${APP_DIR} && php artisan schedule:run >> /var/log/crm-scheduler.log 2>&1"
  # ⚠️ Montar a lista numa variável ANTES de canalizar. Escrito como
  # `( crontab -l | grep -v ...; echo "$CRON" ) | crontab -`, o `set -e`/`pipefail` mata o
  # subshell no `crontab -l` de uma máquina sem crontab — e o resultado é um crontab VAZIO
  # instalado em silêncio, ou seja, scheduler desligado sem ninguém perceber. Foi o que
  # aconteceu no provisionamento real de 2026-08-28.
  RESTO=$(crontab -u ${APP_USER} -l 2>/dev/null | grep -v 'artisan schedule:run' || true)
  printf '%s\n%s\n' "$RESTO" "$CRON" | grep -v '^$' | crontab -u ${APP_USER} -
fi

if [ "$PAPEL" = "unico" ]; then
  echo "==> Backup do banco (cron de hora em hora, como root)"
  # Minuto 40: longe da hora cheia, quando roda o totvs:atualizar (import grande + dump
  # ao mesmo tempo disputariam os 2 vCPU). Ver infra/backup-banco.sh.
  cat > /etc/cron.d/crm-backup <<CRON
40 * * * * root bash ${APP_DIR}/infra/backup-banco.sh >> /var/log/crm-backup.log 2>&1
CRON
  chmod 644 /etc/cron.d/crm-backup
fi

echo "==> Logs"
for f in /var/log/crm-reverb.log /var/log/crm-worker.log /var/log/crm-worker-ia.log /var/log/crm-scheduler.log /var/log/crm-backup.log; do
  touch "$f"; chown ${APP_USER}:${APP_USER} "$f"
done

# Rotação: sem isto o log cresce até encher o disco de 30GB — lento o bastante para
# ninguém reparar, e súbito o bastante para derrubar a máquina quando acontecer.
cat > /etc/logrotate.d/crm <<'ROT'
/var/log/crm-*.log {
    daily
    rotate 14
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
}
ROT

echo "==> Aplicando"
supervisorctl reread
supervisorctl update
sleep 2

echo ""
echo "=== DAEMONS CONFIGURADOS ($PAPEL) ==="
supervisorctl status || true
echo "--- crontab de ${APP_USER} ---"
crontab -u ${APP_USER} -l 2>/dev/null || echo "(vazio)"
