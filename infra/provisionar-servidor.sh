#!/usr/bin/env bash
#
# Provisiona um app server do CRM-V2 (Ubuntu 24.04 ARM na AWS).
#
# Substitui o Laravel Forge: faz o que ele faria — PHP, nginx, Composer, Node — mas
# versionado no repositório, então é reproduzível e auditável. Rodar como root na máquina:
#
#   sudo bash provisionar-servidor.sh            # nó atrás do ALB (cluster de SP)
#   sudo bash provisionar-servidor.sh unico      # servidor único: MySQL + Redis + TLS
#
# O modo `unico` existe desde 2026-12-10 (docs/reducao-custos-aws.md): uma máquina de
# 4 GB com tudo dentro, sem RDS, ElastiCache nem ALB. Diferenças, todas neste script:
#   - MySQL 8.4 em container Docker (mesma versão do RDS; o Ubuntu só traz 8.0),
#     escutando só em 127.0.0.1, dados em /var/lib/crm-mysql;
#   - Redis nativo com AOF (a fila passa a morar só nele);
#   - swap de 4 GB e pool do FPM menor;
#   - nginx termina o TLS (certbot) e faz proxy do WebSocket do Reverb;
#   - AWS CLI para o backup do banco no S3 (infra/backup-banco.sh).
#
# Inclui os clientes `mysql` e `redis-cli` de propósito: não são usados pela aplicação
# (o PHP fala com os dois pelas suas próprias extensões), mas TODO o diagnóstico da
# seção 12 do docs/deploy-aws.md depende deles — e a carga inicial de dados, da seção 6,
# é literalmente um `mysql < dump.sql` rodado a partir daqui.
#
# É IDEMPOTENTE: rodar de novo não quebra nada, só reaplica a configuração.
#
# Este script NÃO faz deploy da aplicação nem configura daemons — isso é o
# `deploy.sh` e o `configurar-daemons.sh`, que dependem do .env já existir.

set -euo pipefail

APP_DIR=/var/www/crm
APP_USER=ubuntu
MODO="${1:-cluster}"

if [ "$MODO" != "cluster" ] && [ "$MODO" != "unico" ]; then
  echo "ERRO: modo inválido '$MODO' — use 'unico' ou nada."
  exit 1
fi
echo "==> Modo: $MODO"

echo "==> Pacotes do sistema"
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get upgrade -y -qq

# Ubuntu 24.04 (noble) já traz PHP 8.3 no repositório oficial — não precisa de PPA.
# As extensões são exatamente as do docker/dev/Dockerfile, para dev e produção
# rodarem o mesmo conjunto.
#
# ⚠️ php8.3-opcache é pacote SEPARADO no Ubuntu e NÃO vem por dependência do
# php8.3-cli/fpm. Sem ele o provisionamento passa, o site sobe e tudo parece certo —
# só que cada requisição recompila o PHP inteiro. Foi pego pela conferência abaixo no
# provisionamento real de 2026-08-28. Não remover da lista.
apt-get install -y -qq \
  nginx \
  php8.3-fpm php8.3-cli php8.3-common \
  php8.3-mysql php8.3-redis php8.3-mbstring php8.3-xml php8.3-curl \
  php8.3-zip php8.3-gd php8.3-bcmath php8.3-intl php8.3-opcache \
  git unzip curl supervisor \
  mysql-client redis-tools \
  python3 python3-venv

if [ "$MODO" = "unico" ]; then
  echo "==> Pacotes do servidor único"
  apt-get install -y -qq docker.io redis-server certbot python3-certbot-nginx zstd
  systemctl enable --now docker > /dev/null

  # AWS CLI v2 (o pacote do apt é a v1, abandonada). Usado só pelo backup do banco.
  if ! command -v aws > /dev/null; then
    curl -sS "https://awscli.amazonaws.com/awscli-exe-linux-$(uname -m).zip" -o /tmp/awscli.zip
    unzip -q -o /tmp/awscli.zip -d /tmp && /tmp/aws/install --update > /dev/null
    rm -rf /tmp/awscli.zip /tmp/aws
  fi
  aws --version

  echo "==> Swap de 4 GB"
  # ⚠️ Numa máquina de 4 GB com MySQL + PHP + Redis, um import grande ou um Excel de 90 mil
  # linhas passa da RAM. Sem swap o kernel mata o maior processo — quase sempre o MySQL.
  # Com swap fica lento, mas termina. swappiness baixo: só usa quando precisa.
  if [ ! -f /swapfile ]; then
    fallocate -l 4G /swapfile && chmod 600 /swapfile && mkswap /swapfile > /dev/null
    echo '/swapfile none swap sw 0 0' >> /etc/fstab
  fi
  swapon /swapfile 2>/dev/null || true
  echo 'vm.swappiness=10' > /etc/sysctl.d/99-crm.conf && sysctl -q -p /etc/sysctl.d/99-crm.conf

  echo "==> Redis"
  # ⚠️ volatile-lru, NUNCA allkeys-lru: só descarta chave COM TTL, protegendo os jobs da
  # fila (que não têm TTL). Mesma regra do dev e do ElastiCache — ver CLAUDE.md.
  # ⚠️ appendonly yes: no ElastiCache a fila sobrevivia a reboot do nó do app; aqui ela
  # mora na mesma máquina, e um restart sem AOF apagaria todo job pendente.
  cat > /etc/redis/redis.conf.d-crm <<'REDIS'
bind 127.0.0.1 -::1
protected-mode yes
maxmemory 128mb
maxmemory-policy volatile-lru
appendonly yes
appendfsync everysec
REDIS
  grep -q 'redis.conf.d-crm' /etc/redis/redis.conf || echo 'include /etc/redis/redis.conf.d-crm' >> /etc/redis/redis.conf
  systemctl enable redis-server > /dev/null && systemctl restart redis-server
  redis-cli ping

  echo "==> MySQL 8.4 (container)"
  # Senhas geradas uma vez e guardadas só para o root. A do usuário `palma` vai para o
  # DB_PASSWORD do .env (o script imprime no fim).
  SEGREDOS=/root/crm-mysql.env
  # ⚠️ umask DENTRO de um subshell. Solto, ele valeria para o resto do script: o crm.cnf
  # e o 99-crm.ini do PHP nasceriam 600/root, e o MySQL (usuário mysql no container) e o
  # PHP CLI (ubuntu) os ignorariam EM SILÊNCIO — o MySQL só avisa no log. Pego testando
  # o container em 2026-12-10.
  if [ ! -f "$SEGREDOS" ]; then
    ( umask 077
      printf 'MYSQL_ROOT_PASSWORD=%s\nMYSQL_PALMA_PASSWORD=%s\n' \
        "$(openssl rand -hex 24)" "$(openssl rand -hex 24)" > "$SEGREDOS" )
  fi
  # shellcheck disable=SC1090
  . "$SEGREDOS"

  mkdir -p /etc/crm-mysql /var/lib/crm-mysql
  # Dimensionado para 4 GB de RAM dividindo com PHP e Redis. performance_schema desligado
  # economiza ~200 MB. Sem binlog: o backup é o dump de hora em hora no S3, e o binlog
  # só comeria disco. Se um dia precisar de PITR, ligar aqui.
  cat > /etc/crm-mysql/crm.cnf <<'CNF'
[mysqld]
innodb_buffer_pool_size = 1536M
innodb_redo_log_capacity = 512M
innodb_flush_log_at_trx_commit = 1
max_connections = 60
performance_schema = OFF
skip-name-resolve
skip-log-bin
table_open_cache = 1000
tmp_table_size = 64M
max_heap_table_size = 64M
CNF
  # O mysqld ignora (só com aviso no log) arquivo de config gravável por todos, e não lê
  # o que não consegue abrir. 644 é o único estado certo.
  chmod 644 /etc/crm-mysql/crm.cnf

  if ! docker ps -a --format '{{.Names}}' | grep -qx crm-mysql; then
    docker run -d --name crm-mysql --restart unless-stopped \
      -p 127.0.0.1:3306:3306 \
      -v /var/lib/crm-mysql:/var/lib/mysql \
      -v /etc/crm-mysql:/etc/mysql/conf.d:ro \
      -e MYSQL_ROOT_PASSWORD="$MYSQL_ROOT_PASSWORD" \
      -e MYSQL_DATABASE=palma_v2 \
      -e MYSQL_USER=palma \
      -e MYSQL_PASSWORD="$MYSQL_PALMA_PASSWORD" \
      mysql:8.4 > /dev/null
  fi
  echo -n "    esperando o MySQL"
  # ⚠️ Pela porta TCP, não pelo socket. Na primeira subida a imagem oficial roda um MySQL
  # TEMPORÁRIO (só socket, port 0) para criar os usuários e depois reinicia: o ping pelo
  # socket respondia nesse temporário e o comando seguinte caía no reinício. Pego no
  # primeiro provisionamento real, em 2026-12-10.
  PRONTO=0
  for _ in $(seq 1 90); do
    if docker exec crm-mysql mysqladmin ping -h127.0.0.1 --protocol=tcp -uroot \
         -p"$MYSQL_ROOT_PASSWORD" --silent 2>/dev/null; then PRONTO=1; break; fi
    echo -n "."; sleep 2
  done
  echo ""
  [ "$PRONTO" = "1" ] || { echo "ERRO: o MySQL não respondeu em 3 min."; docker logs crm-mysql 2>&1 | tail -20; exit 1; }
  docker exec crm-mysql mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "SELECT VERSION();" 2>/dev/null
  # Config ignorada não dá erro: o MySQL sobe com o buffer pool padrão (128 MB) e o
  # sistema fica lento sem motivo aparente. Conferir que o crm.cnf valeu.
  BP=$(docker exec crm-mysql mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -N -e "SELECT @@innodb_buffer_pool_size" 2>/dev/null)
  if [ "$BP" != "1610612736" ]; then
    echo "ERRO: innodb_buffer_pool_size=$BP — o /etc/crm-mysql/crm.cnf não foi aplicado."
    docker logs crm-mysql 2>&1 | grep -i 'config file' | tail -3
    exit 1
  fi
  echo "    crm.cnf aplicado (buffer pool 1536 MB)"
fi

# Motor da Cotação (motor/cotacao): venv próprio, fora do repositório, no mesmo caminho do
# docker/dev/Dockerfile. Os pacotes (rapidfuzz, openpyxl) quem instala é o deploy.sh, a
# partir do requirements.txt versionado — aqui só nasce o venv, com dono APP_USER.
if [ ! -x /opt/cotacao-venv/bin/python ]; then
  python3 -m venv /opt/cotacao-venv
fi
chown -R ${APP_USER}:${APP_USER} /opt/cotacao-venv

echo "==> Conferindo extensões obrigatórias"
# ⚠️ O OPcache se apresenta no `php -m` como "Zend OPcache", não como "opcache" — ele sai
# na seção [Zend Modules]. Comparar direto com "^opcache$" dá falso negativo mesmo com a
# extensão instalada e ativa (custou uma rodada no provisionamento real de 2026-08-28).
# Daí normalizar: minúsculas + remover o prefixo "zend ".
MODULOS=$(php -m | tr '[:upper:]' '[:lower:]' | sed 's/^zend //')
FALTANDO=""
for ext in pdo_mysql redis mbstring xml curl zip gd bcmath intl opcache pcntl exif; do
  echo "$MODULOS" | grep -qx "$ext" || FALTANDO="$FALTANDO $ext"
done
if [ -n "$FALTANDO" ]; then
  echo "ERRO: extensões faltando:$FALTANDO"
  exit 1
fi
echo "    todas presentes"

echo "==> Composer"
if ! command -v composer > /dev/null; then
  curl -sS https://getcomposer.org/installer -o /tmp/composer-setup.php
  php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer --quiet
  rm -f /tmp/composer-setup.php
fi
composer --version

echo "==> Node.js 22 (para o build do Vite)"
if ! command -v node > /dev/null || [ "$(node -v | cut -d. -f1)" != "v22" ]; then
  curl -fsSL https://deb.nodesource.com/setup_22.x | bash - > /dev/null 2>&1
  apt-get install -y -qq nodejs
fi
node -v

echo "==> Configuração do PHP"
# ⚠️ php_value, NÃO php_admin_value: o trait ExportaPlanilha chama ini_set('memory_limit')
# em runtime para os exports síncronos, e php_admin_value tornaria isso impossível de
# sobrescrever — o export daria 500 silencioso só em produção.
cat > /etc/php/8.3/fpm/conf.d/99-crm.ini <<'INI'
memory_limit = 512M
max_execution_time = 60
upload_max_filesize = 16M
post_max_size = 16M

; validate_timestamps=0 elimina um stat() por arquivo incluído em CADA requisição.
; Custo: o código novo só passa a valer depois de recarregar o FPM (o deploy.sh faz).
opcache.enable = 1
opcache.validate_timestamps = 0
opcache.memory_consumption = 256
opcache.max_accelerated_files = 20000
opcache.interned_strings_buffer = 16
realpath_cache_size = 4096k
INI

cp /etc/php/8.3/fpm/conf.d/99-crm.ini /etc/php/8.3/cli/conf.d/99-crm.ini
# O CLI roda migrations, imports e o worker: precisa de mais folga que o FPM.
sed -i 's/^memory_limit = 512M/memory_limit = 1024M/; s/^max_execution_time = 60/max_execution_time = 0/' \
  /etc/php/8.3/cli/conf.d/99-crm.ini

echo "==> Pool do PHP-FPM"
# pm=static evita o custo de fork a cada requisição. 12 workers × ~500MB de pico no pior
# caso (export síncrono) contra 7GB de RAM — com folga para o SO e o worker de fila.
# No servidor único (4 GB, MySQL junto) são 4: com ~4 mil requisições por dia, sobra.
FPM_FILHOS=12
[ "$MODO" = "unico" ] && FPM_FILHOS=4
cat > /etc/php/8.3/fpm/pool.d/crm.conf <<CONF
[crm]
user = ${APP_USER}
group = ${APP_USER}
listen = /run/php/php8.3-fpm-crm.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

pm = static
pm.max_children = ${FPM_FILHOS}
pm.max_requests = 500

catch_workers_output = yes
php_admin_value[error_log] = /var/log/php8.3-fpm-crm.log
php_admin_flag[log_errors] = on
CONF

# O pool default (www) não é usado — deixá-lo de pé só consome memória.
rm -f /etc/php/8.3/fpm/pool.d/www.conf

echo "==> Diretório da aplicação"
mkdir -p "$APP_DIR"
chown -R ${APP_USER}:${APP_USER} "$APP_DIR"

echo "==> nginx"
rm -f /etc/nginx/sites-enabled/default
cat > /etc/nginx/sites-available/crm <<'NGINX'
server {
    listen 80 default_server;
    server_name _;
    root /var/www/crm/public;

    index index.php;
    charset utf-8;

    # ⚠️ O TLS termina no ALB, que fala HTTP com esta máquina. O Laravel descobre que a
    # requisição original era HTTPS pelos headers X-Forwarded-*, confiados via
    # trustProxies no bootstrap/app.php.

    # O JSON do Inertia comprime muito: cada navegação é um payload de 15-90 KB.
    gzip on;
    gzip_comp_level 5;
    gzip_min_length 256;
    gzip_types application/json application/javascript text/css text/plain application/xml image/svg+xml;

    client_max_body_size 16M;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    # Assets com hash no nome nunca mudam de conteúdo — cache eterno.
    location /build/ {
        expires 1y;
        add_header Cache-Control "public, immutable";
        try_files $uri =404;
    }

    # PWA: o Chrome revalida o SW para saber se mudou. Cache longo aqui faria um
    # worker velho viver horas depois do deploy. O manifest segue o mesmo ciclo.
    location = /sw.js {
        add_header Cache-Control "no-cache";
        access_log off;
    }
    location = /manifest.json {
        default_type application/manifest+json;
        add_header Cache-Control "no-cache";
        access_log off;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.3-fpm-crm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        include fastcgi_params;
        # PHP-FPM/fastcgi_params não passa Authorization. Sem isto o Bearer do
        # webhook de leads do WordPress chega vazio. X-Webhook-Token continua
        # como fallback (não depende desta linha).
        fastcgi_param HTTP_AUTHORIZATION $http_authorization;

        # Precisa acomodar os exports síncronos, que podem passar de 60s.
        fastcgi_read_timeout 300;

        # O padrão (4 KB) não comporta o header Link de preload do Vite + os
        # Set-Cookie: a Carteira passou disso em 2026-10-28 e dava 502 ("upstream
        # sent too big header") em todo carregamento completo da página.
        fastcgi_buffer_size 32k;
        fastcgi_buffers 16 16k;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
NGINX

if [ "$MODO" = "unico" ]; then
  # ⚠️ Sem ALB na frente, o nginx é a borda. Duas mudanças no vhost acima:
  #
  # 1) X-Forwarded-* SOBRESCRITOS com os valores reais. O bootstrap/app.php confia em
  #    qualquer proxy (trustProxies at '*'); sem isto, um cliente mandaria
  #    "X-Forwarded-For: 1.2.3.4" e o Laravel acreditaria — furando o rate limit do login
  #    e envenenando o IP da auditoria de simulação.
  # 2) WebSocket do Reverb em /app e /apps, que antes o ALB roteava para a porta 8080.
  #    O navegador continua em wss://crm.autopel.online:443 (VITE_REVERB_* não mudam).
  sed -i 's#        include fastcgi_params;#        include fastcgi_params;\n        fastcgi_param HTTP_X_FORWARDED_FOR $remote_addr;\n        fastcgi_param HTTP_X_FORWARDED_PROTO $scheme;\n        fastcgi_param HTTP_X_FORWARDED_HOST $host;\n        fastcgi_param HTTP_X_FORWARDED_PORT $server_port;#' /etc/nginx/sites-available/crm
  sed -i 's#    location / {#    location ~ ^/apps?/ {\n        proxy_pass http://127.0.0.1:8080;\n        proxy_http_version 1.1;\n        proxy_set_header Upgrade $http_upgrade;\n        proxy_set_header Connection "upgrade";\n        proxy_set_header Host $host;\n        proxy_set_header X-Forwarded-For $remote_addr;\n        proxy_set_header X-Forwarded-Proto $scheme;\n        proxy_read_timeout 120s;\n    }\n\n    location / {#' /etc/nginx/sites-available/crm
  sed -i 's#    \# ⚠️ O TLS termina no ALB.*#    \# Servidor único: o TLS termina aqui (certbot, infra/emitir-certificado.sh).#' /etc/nginx/sites-available/crm
fi

ln -sf /etc/nginx/sites-available/crm /etc/nginx/sites-enabled/crm
nginx -t

echo "==> Reiniciando serviços"
systemctl restart php8.3-fpm
systemctl restart nginx
systemctl enable php8.3-fpm nginx supervisor > /dev/null

echo ""
echo "=== PROVISIONAMENTO CONCLUÍDO ==="
php -v | head -1
nginx -v 2>&1
echo "app dir: $APP_DIR (vazio — rode o deploy.sh)"
if [ "$MODO" = "unico" ]; then
  echo ""
  echo "Servidor único — no .env:"
  echo "  DB_HOST=127.0.0.1  DB_DATABASE=palma_v2  DB_USERNAME=palma"
  echo "  DB_PASSWORD=(MYSQL_PALMA_PASSWORD em $SEGREDOS)"
  echo "  REDIS_HOST=127.0.0.1  REVERB_HOST=127.0.0.1  REVERB_PORT=8080"
  echo "Depois: deploy.sh → configurar-daemons.sh unico → emitir-certificado.sh"
fi
