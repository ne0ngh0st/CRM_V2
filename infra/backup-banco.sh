#!/usr/bin/env bash
#
# Backup do banco do servidor único: dump do palma_v2 comprimido para o S3.
#
# Roda de hora em hora pelo cron (/etc/cron.d/crm-backup, instalado por
# `configurar-daemons.sh unico`). Pode rodar à mão:
#
#   sudo bash /var/www/crm/infra/backup-banco.sh
#
# Por que existe: sem RDS não há backup automático nem PITR. O histórico de faturamento
# 2018-2025 existe SÓ neste banco (o espelho do TOTVS tem só o ano corrente). Ver
# docs/reducao-custos-aws.md §3.
#
# Destino, no bucket do AWS_BUCKET do .env:
#   backups/mysql/horario/AAAA-MM-DD_HH.sql.zst   (regra de ciclo de vida: 2 dias)
#   backups/mysql/diario/AAAA-MM-DD.sql.zst       (a cópia das 03h; ciclo de vida: 14 dias)
# ⚠️ As regras de expiração moram no BUCKET (lifecycle), não aqui. Sem elas o prefixo
# cresce ~350 MB por hora para sempre (dump medido em 10/12: 345 MB gzip, 45 s). Conferir
# na Fase 3 do plano.
#
# Falha = sai com erro, e o cron manda para /var/log/crm-backup.log. O arquivo
# /var/backups/crm/ultimo-ok guarda a data do último backup que CHEGOU ao S3: é ele que um
# alarme de idade deve ler (dado velho não acende luz vermelha sozinho).

set -euo pipefail

APP_DIR=/var/www/crm
SEGREDOS=/root/crm-mysql.env
LOCAL=/var/backups/crm

[ "$(id -u)" = "0" ] || { echo "ERRO: rode como root (lê $SEGREDOS)."; exit 1; }
# Um backup por vez: o cron e um disparo manual na mesma hora escrevem o MESMO arquivo e
# um apaga o do outro (aconteceu em 2026-12-10). -n: o segundo desiste na hora.
exec 9>/var/lock/crm-backup.lock
flock -n 9 || { echo "[$(date -Is)] outro backup em andamento; saindo."; exit 0; }
# shellcheck disable=SC1090
. "$SEGREDOS"

ler_env() { grep -E "^$1=" "$APP_DIR/.env" | tail -1 | cut -d= -f2- | tr -d '"\r'; }
BUCKET=$(ler_env AWS_BUCKET)
REGIAO=$(ler_env AWS_DEFAULT_REGION)
[ -n "$BUCKET" ] || { echo "ERRO: AWS_BUCKET vazio no .env."; exit 1; }
# Credencial: a chave do .env da aplicação, se houver; senão a IAM role da instância.
# Sem este export a AWS CLI só procura a role — e no servidor único de Mumbai não há role
# (2026-12-10: o primeiro backup gerou o dump e falhou no envio, "Unable to locate
# credentials"). Mesmo motivo de App\Support\Aws\Credenciais no PHP.
CHAVE=$(ler_env AWS_ACCESS_KEY_ID)
if [ -n "$CHAVE" ]; then
  export AWS_ACCESS_KEY_ID="$CHAVE"
  export AWS_SECRET_ACCESS_KEY="$(ler_env AWS_SECRET_ACCESS_KEY)"
fi

mkdir -p "$LOCAL"
AGORA=$(date -u +%Y-%m-%d_%H)
ARQUIVO="$LOCAL/palma_v2-$AGORA.sql.zst"

echo "[$(date -Is)] dump → $ARQUIVO"
# --single-transaction: retrato consistente do InnoDB sem travar as escritas.
# --quick: linha a linha, sem carregar a tabela de 2,3 GB na memória.
# MYSQL_PWD em vez de -p: a senha não aparece no `ps`.
docker exec -e MYSQL_PWD="$MYSQL_ROOT_PASSWORD" crm-mysql \
  mysqldump -uroot --single-transaction --quick --routines --triggers \
  --no-tablespaces --set-gtid-purged=OFF palma_v2 \
  | zstd -q -3 -T0 -o "$ARQUIVO" -f

# Dump truncado (MySQL caiu no meio) ainda gera um .zst válido: conferir a última linha.
zstdcat "$ARQUIVO" | tail -1 | grep -q 'Dump completed' \
  || { echo "ERRO: dump incompleto"; rm -f "$ARQUIVO"; exit 1; }

DESTINO="s3://$BUCKET/backups/mysql/horario/$AGORA.sql.zst"
aws s3 cp --only-show-errors --region "$REGIAO" "$ARQUIVO" "$DESTINO"
echo "[$(date -Is)] enviado: $DESTINO ($(du -h "$ARQUIVO" | cut -f1))"

if [ "$(date -u +%H)" = "06" ]; then   # 06 UTC = 03h em Brasília
  aws s3 cp --only-show-errors --region "$REGIAO" "$ARQUIVO" \
    "s3://$BUCKET/backups/mysql/diario/$(date -u +%Y-%m-%d).sql.zst"
  echo "[$(date -Is)] cópia diária enviada"
fi

date -Is > "$LOCAL/ultimo-ok"
# Só o mais recente fica no disco: a cópia de verdade é a do S3.
find "$LOCAL" -name 'palma_v2-*.sql.zst' ! -name "$(basename "$ARQUIVO")" -delete
