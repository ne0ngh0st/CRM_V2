#!/usr/bin/env bash
#
# Certificado HTTPS (Let's Encrypt) do servidor único. Sem ALB não há certificado do ACM:
# o nginx termina o TLS.
#
#   sudo bash emitir-certificado.sh EMAIL dominio1 [dominio2 ...]
#   sudo bash emitir-certificado.sh ti@autopel.com crm-novo.autopel.online
#   sudo bash emitir-certificado.sh ti@autopel.com crm-novo.autopel.online crm.autopel.online
#
# ⚠️ O desafio é HTTP-01: cada domínio já precisa apontar (DNS) para ESTA máquina, com a
# porta 80 aberta. Por isso a sequência no plano é: testar com um nome provisório
# (crm-novo) antes da virada e, na virada, depois de trocar o DNS do crm.autopel.online,
# rodar de novo com os dois nomes (o certbot expande o mesmo certificado).
#
# A renovação é automática (timer do pacote certbot) e recarrega o nginx sozinha.
# O EMAIL é só para aviso de expiração da Let's Encrypt; use uma caixa do time, ou
# `sem-email` (a renovação é automática; sem e-mail só não chega o aviso se ela falhar).

set -euo pipefail

[ "$(id -u)" = "0" ] || { echo "ERRO: rode como root."; exit 1; }
[ $# -ge 2 ] || { echo "Uso: $0 EMAIL dominio1 [dominio2 ...]"; exit 1; }

EMAIL="$1"; shift
ARGS=()
for d in "$@"; do ARGS+=(-d "$d"); done

if [ "$EMAIL" = "sem-email" ]; then CONTA=(--register-unsafely-without-email); else CONTA=(-m "$EMAIL"); fi
certbot --nginx "${ARGS[@]}" --non-interactive --agree-tos "${CONTA[@]}" \
  --redirect --expand --cert-name crm

nginx -t && systemctl reload nginx
systemctl list-timers certbot.timer --no-pager | head -3
echo "=== CERTIFICADO OK: $* ==="
