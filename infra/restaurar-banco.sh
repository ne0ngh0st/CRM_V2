#!/usr/bin/env bash
#
# Restaura um dump do S3 (gerado por backup-banco.sh) no MySQL do servidor único.
#
#   sudo bash restaurar-banco.sh                          # último dump → palma_v2_restauro
#   sudo bash restaurar-banco.sh backups/mysql/diario/2026-12-20.sql.zst
#   sudo bash restaurar-banco.sh --arquivo /tmp/dump.sql.zst
#   sudo bash restaurar-banco.sh ... --banco=palma_v2     # SÓ com o palma_v2 vazio
#
# 🚨 Regra de ouro nº 7: por padrão restaura num banco NOVO (palma_v2_restauro), nunca
# por cima do de produção. Serve para o teste de restauração (Fase 2 do plano) e para
# conferir um backup sem derrubar nada. Restaurar no palma_v2 só é aceito se ele estiver
# VAZIO (sem tabelas): é o caso da virada e de uma máquina reconstruída do zero. Para
# substituir um banco com dados, apague-o à mão antes — de propósito, isso não é atalho
# deste script.
#
# O --arquivo também aceita .sql puro ou .sql.gz (o dump do RDS na virada, por exemplo).

set -euo pipefail

APP_DIR=/var/www/crm
SEGREDOS=/root/crm-mysql.env
BANCO=palma_v2_restauro
CHAVE=""
ARQUIVO=""

for a in "$@"; do
  case "$a" in
    --banco=*) BANCO="${a#--banco=}" ;;
    --arquivo) : ;;
    *) if [ "${prev:-}" = "--arquivo" ]; then ARQUIVO="$a"; else CHAVE="$a"; fi ;;
  esac
  prev="$a"
done

[ "$(id -u)" = "0" ] || { echo "ERRO: rode como root."; exit 1; }
# shellcheck disable=SC1090
. "$SEGREDOS"
ler_env() { grep -E "^$1=" "$APP_DIR/.env" | tail -1 | cut -d= -f2- | tr -d '"\r'; }
mysql_root() { docker exec -i -e MYSQL_PWD="$MYSQL_ROOT_PASSWORD" crm-mysql mysql -uroot "$@"; }

echo "==> Banco de destino: $BANCO"
TABELAS=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$BANCO'")
if [ "$TABELAS" != "0" ]; then
  echo "ERRO: $BANCO já tem $TABELAS tabelas. Este script não sobrescreve banco com dados."
  exit 1
fi

if [ -z "$ARQUIVO" ]; then
  BUCKET=$(ler_env AWS_BUCKET); REGIAO=$(ler_env AWS_DEFAULT_REGION)
  # Chave do .env se houver (ver backup-banco.sh).
  if [ -n "$(ler_env AWS_ACCESS_KEY_ID)" ]; then
    export AWS_ACCESS_KEY_ID="$(ler_env AWS_ACCESS_KEY_ID)" AWS_SECRET_ACCESS_KEY="$(ler_env AWS_SECRET_ACCESS_KEY)"
  fi
  if [ -z "$CHAVE" ]; then
    CHAVE=$(aws s3 ls --region "$REGIAO" "s3://$BUCKET/backups/mysql/horario/" \
      | sort | tail -1 | awk '{print "backups/mysql/horario/"$4}')
  fi
  ARQUIVO="/var/backups/crm/restauro-$(basename "$CHAVE")"
  echo "==> Baixando s3://$BUCKET/$CHAVE"
  aws s3 cp --only-show-errors --region "$REGIAO" "s3://$BUCKET/$CHAVE" "$ARQUIVO"
fi

case "$ARQUIVO" in
  *.zst) LER="zstdcat" ;;
  *.gz)  LER="zcat" ;;
  *)     LER="cat" ;;
esac

echo "==> Importando $ARQUIVO (pode levar dezenas de minutos)"
INICIO=$(date +%s)
mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$BANCO\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci"
mysql_root -e "GRANT ALL ON \`$BANCO\`.* TO 'palma'@'%'"
$LER "$ARQUIVO" | mysql_root "$BANCO"
echo "    $(( ($(date +%s) - INICIO) / 60 )) min"

echo "==> Conferência (comparar com a origem)"
for t in users clientes faturamentos pedidos pedido_itens leads orcamentos; do
  printf '    %-14s %s\n' "$t" "$(mysql_root -N -e "SELECT COUNT(*) FROM \`$BANCO\`.$t" 2>/dev/null || echo '(não existe)')"
done
mysql_root -N -e "SELECT CONCAT('    faturamento ', MIN(data_emissao), ' → ', MAX(data_emissao)) FROM \`$BANCO\`.faturamentos"

case "$ARQUIVO" in /var/backups/crm/restauro-*) rm -f "$ARQUIVO" ;; esac
echo "=== RESTAURAÇÃO CONCLUÍDA em $BANCO ==="
