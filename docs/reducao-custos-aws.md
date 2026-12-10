# Redução de custos da AWS: plano de execução

> Decidido em 2026-12-10, depois da reunião da diretoria: **gastar o mínimo possível**.
> Latência e redundância deixam de ser requisito ("se ficar ruim, não tem problema").
> Este documento é o plano para revisar ANTES de executar. Nada aqui foi executado,
> exceto onde está escrito ✅.

## 1. Onde estamos

Conta 890615325644. Ritmo de dezembro/2026: **~US$ 610/mês com imposto (~R$ 3.350)**.

| O quê | Região | US$/mês |
|---|---|---:|
| RDS MySQL `db.t4g.medium` **Multi-AZ** + disco + backup | SP | 211 |
| 2× EC2 `m7g.large` (app-1: web + Reverb; app-2: web + fila + scheduler) + discos | SP | 196 |
| ALB | SP | 25 |
| ElastiCache Redis `cache.t4g.micro` | SP | 22 |
| IPv4 públicos (2 dos nós + 2 do ALB) | SP | 15 |
| Gateway do Power BI (Windows `t3.large`, liga e desliga sozinho) + disco 50 GB | SP | ~15 |
| Licitações: `t4g.medium` + bastion `t3.nano` + discos + 2 IPs | Virgínia | ~40 |
| Bedrock (IA), S3, Route 53, Secrets Manager, KMS | — | ~15-20 |
| Imposto (~13%) | — | ~70 |

**Uso medido (14 dias até 08/12):** 58 mil requisições (~4 mil/dia), CPU média dos nós
0,1% e 0,7%, RDS 7% de CPU com 1 conexão em média, Redis com 7 MB.
**Banco:** 3,4 GB (`faturamentos` 2,3 GB, `pedido_itens` 750 MB). **S3:** 19 GB.

Conclusão: quase toda a fatura é redundância (2 nós, Multi-AZ, ALB) somada ao fato de
São Paulo ser **a região mais cara das 36** da AWS.

## 2. Para onde vamos

**Um servidor só para o CRM, em Mumbai (`ap-south-1`), a região mais barata da AWS**,
com nginx, PHP-FPM, MySQL 8.4, Redis, fila, Reverb e scheduler dentro.
Sem RDS, sem ElastiCache, sem ALB.

Preço de `t4g.large` (8 GB) por região, sob demanda: Mumbai US$ 32,70 · Virgínia 49,06
· **São Paulo 78,26**.

### 2.1 Custo-alvo

| Item | US$/mês |
|---|---:|
| CRM: EC2 `t4g.medium` (4 GB, ARM) em Mumbai | 16,40 |
| Disco gp3 60 GB (cabe a carga da Receita: zip de 2,2 GB + 7 GB descompactado) | 5,50 |
| IPv4 público | 3,65 |
| Backup: snapshot diário do disco (incremental) + dump do banco no S3 | ~3 |
| Licitações + bobcomerce: Lightsail 2 GB, sem bastion (medido: usam ~1 GB) | 12 |
| ~~Gateway do Power BI~~ (removido em 10/12: o BI_RADES não é mais usado) | 0 |
| S3 (19 GB, fica em SP), Route 53, KMS | ~2 |
| Bedrock (assistente de IA do CRM, **fica**), pelo uso | ~10 |
| Imposto (~13%) | ~7 |
| **Total** | **~US$ 60 (~R$ 330)** |

Alavancas extras, cada uma com o seu custo:

| Alavanca | Economia/mês | Custo da decisão |
|---|---:|---|
| Instância **Spot** com interrupção "stop" | ~US$ 10 | A AWS pode desligar o servidor a qualquer momento; o CRM cai até voltar sozinho |
| `t4g.small` (2 GB) para o CRM | ~US$ 8 | Banco de 3,4 GB numa máquina de 2 GB: telas e imports muito lentos, risco de faltar memória nos imports e no Excel |

**Sem Savings Plan, por decisão** (10/12): a economia não pode depender de compromisso.
A IA fica. Contra ~R$ 3.350 hoje.

### 2.2 Por que EC2 e não Lightsail para o CRM

Em Mumbai os preços empatam (4 GB: Lightsail US$ 24 contra EC2 ~US$ 24 com disco e IP).
O EC2 ganha porque:
- aceita Spot, se um dia for decidido;
- a conta está bloqueada para planos grandes no Lightsail (o de 8 GB foi recusado em 08/12);
- usa IAM role para o S3, sem chave no `.env`;
- é ARM como os servidores de hoje, então `infra/provisionar-servidor.sh` serve quase como está.

O Lightsail fica para o **Licitações**: no tamanho pequeno ele é mais barato (2 GB:
US$ 12 contra ~US$ 15,50).

### 2.3 Por que 4 GB e não 8 GB

O banco tem 3,4 GB, mas o Painel lê de caches e rollups, não do faturamento cru. Com o
`innodb_buffer_pool_size` em ~1,5 GB, 4 workers de FPM e 4 GB de swap, o sistema roda. As
telas pesadas e os imports vão ficar lentos, e isso foi aceito. Se ficar inviável, sobe
para `t4g.large` (8 GB, +US$ 16) trocando o tipo e reiniciando, **sem migrar de novo**.

## 3. O que se perde (aceito pela diretoria)

1. **Redundância:** se a máquina cair, o CRM fica fora até alguém religar ou restaurar o
   backup. Hoje existe failover automático do banco e dois nós.
2. **Latência:** SP ↔ Mumbai são ~300-330 ms de ida e volta. Cada clique fica ~0,3 s mais
   lento, e a primeira carga da página ~1-2 s mais lenta. **A Regra de ouro nº 9 do
   CLAUDE.md deixa de valer e precisa ser reescrita** quando isto for executado.
3. **Backup é nosso:** sem RDS, não há PITR. O histórico de faturamento 2018-2025 existe
   **só no banco de produção** (e nos CSVs da máquina do Tony). A Fase 2 entrega backup
   testado ANTES da virada, e isso não é opcional.
4. **Manutenção do MySQL é nossa:** atualizações de segurança, disco cheio, etc.

## 4. Pré-requisitos (bloqueiam a execução)

- [ ] **IAM consertada pela AWS.** Desde a reativação da conta (10/12), as instâncias
      recebem `AssumeRoleUnauthorizedAccess` do instance profile `crm-v2-app`. O servidor
      novo usaria o mesmo mecanismo. Caso aberto no AWS Support? Plano B: chave de acesso
      de um usuário IAM restrito ao bucket, no `.env`.
- [x] ~~Gateway do Power BI~~: o BI_RADES não é mais usado. Gateway, agendas, SG e a
      regra 3306 no SG do banco **removidos em 10/12** (✅). O schema `bi` e o usuário
      `bi_leitura` continuam no RDS, inofensivos, e **não vão para Mumbai**.
- [x] Licitações medido em 10/12 (via SSM, sem bastion): ~1 GB usado de 3,8 GB, 21 GB de
      disco. Roda em Docker: `licitacoes-prod-{app,worker,db,caddy}` e **`bobcomerce-app`**.
- [x] IA fica. Savings Plan não. Spot: em aberto.

## 5. Fases

Cada passo tem: o que muda · como verificar · como desfazer.

### Fase 1: cortes imediatos em SP (opcional, ~US$ 200/mês a menos)

Só vale a pena se a migração demorar mais de 2-3 semanas. Os dois passos são reversíveis.

**1a. RDS Multi-AZ → Single-AZ (−US$ 100/mês)**
- Muda: `aws rds modify-db-instance --db-instance-identifier crm-v2-prod --no-multi-az --apply-immediately`.
  O banco segue no ar, com uma pausa curta de I/O.
- Verifica: `MultiAZ=False`, status `available`, site respondendo.
- Desfaz: o mesmo comando com `--multi-az`.

**1b. Desligar o app-1 (−US$ 94/mês).** O Reverb mora no app-1, então ele vai primeiro:
1. No app-2: subir `crm-reverb` no supervisor e trocar `REVERB_HOST` para `127.0.0.1`
   (`config:cache`, reload do FPM, `queue:restart`).
2. Registrar o app-2 no target group `crm-v2-tg-reverb` e esperar ficar healthy.
3. Tirar o app-1 dos dois target groups, `crm-v2-tg-reverb` e `crm-v2-tg-web`, e
   esperar o draining.
4. **Parar** (não terminar) o app-1.
- ⚠️ Os passos 1 e 2 têm que ficar juntos e curtos. Entre eles o sino fica parcial: os
  navegadores estão num Reverb e as notificações vão para o outro.
- ⚠️ `infra/configurar-daemons.sh` amarra Reverb a `app-1` e fila a `app-2`. Com um nó
  só, criar um papel `unico` (Reverb + fila + scheduler) em vez de editar à mão. Senão o
  próximo `configurar-daemons.sh app-2` apaga o Reverb.
- Verifica: login, Painel, sino em tempo real (gerar uma notificação), fila consumindo.
- Desfaz: ligar o app-1, registrar de volta nos TGs, voltar o `REVERB_HOST`.
- ✅ Tentado em 10/12 e **revertido** no meio (faltava plano). O app-2 voltou ao estado
  original e o backup do `.env` ficou em `/var/www/crm/.env.bak-20261210`.

### Fase 2: preparação (sem mexer na conta) — ✅ scripts prontos em 10/12 (branch `feat/servidor-unico`)

O que existe, e como se usa no servidor novo (nesta ordem):

```bash
sudo bash infra/provisionar-servidor.sh unico   # MySQL 8.4 (Docker), Redis, swap, nginx, certbot, AWS CLI
# criar /var/www/crm/.env (DB_*/REDIS_HOST/REVERB_HOST=127.0.0.1; senha em /root/crm-mysql.env)
bash infra/deploy.sh --migrar                    # como ubuntu
sudo bash infra/configurar-daemons.sh unico      # Reverb + fila + IA + scheduler + cron do backup
sudo bash infra/emitir-certificado.sh EMAIL crm-novo.autopel.online
sudo bash infra/restaurar-banco.sh --arquivo /tmp/dump.sql.gz --banco=palma_v2   # banco vazio
```

- `infra/backup-banco.sh`: dump do `palma_v2` → zstd → `s3://<AWS_BUCKET>/backups/mysql/`,
  de hora em hora (minuto 40), cópia diária às 03h. Confere se o dump terminou
  ("Dump completed") antes de subir. Grava `/var/backups/crm/ultimo-ok`.
- `infra/restaurar-banco.sh`: por padrão restaura no banco NOVO `palma_v2_restauro` e imprime
  as contagens. Recusa restaurar em banco com tabelas (Regra de ouro nº 7).
- ⚠️ `bootstrap/app.php` confia em qualquer proxy. Sem ALB, quem torna isso seguro é o nginx
  do modo `unico`, que sobrescreve os `X-Forwarded-*`. Os dois arquivos se referenciam.

**Medido em 10/12:** dump completo do RDS de produção a partir do app-2 = **45 s, 345 MB**
(gzip -1), com o `mysqldump` 8.0 do Ubuntu contra o RDS 8.4, sem aviso nenhum. A janela da
virada passa a ser decidida pelo tempo de IMPORTAÇÃO no `t4g.medium`, a medir na Fase 3.

**Testado em containers locais em 10/12** (com o banco de DEV: 2,5 GB, 6 milhões de
faturamentos, 76 tabelas):

| Teste | Resultado |
|---|---|
| `nginx -t` do vhost `unico` (nginx 1.24, a do Ubuntu 24.04) | ✅ |
| `X-Forwarded-For/Proto/Host` falsos do cliente → PHP recebe o IP e o esquema reais | ✅ |
| `/app/...` vai para o proxy do Reverb, não para o PHP | ✅ |
| Redis 7.0 aceita o snippet (volatile-lru, AOF, 128 MB) | ✅ |
| MySQL 8.4 aplica o `crm.cnf` (buffer pool 1536 MB, sem perf schema, sem binlog) | ✅ após corrigir bug |
| Dump do dev (8.0) → importação no 8.4: **6,5 min**, contagens idênticas | ✅ |
| Backup (mysqldump 8.4 + zstd -3): **3,1 min, 166 MB**, termina com "Dump completed" | ✅ |
| Restauração do backup num banco novo: **7,1 min**, 7 tabelas conferidas, todas iguais | ✅ |

🐛 **Bug achado no teste e corrigido:** o `umask 077` do arquivo de senhas vazava para o
resto do script, e o `crm.cnf` e o `99-crm.ini` do PHP CLI nasceriam 600/root. O MySQL
ignora config que não consegue ler, ou que é gravável por todos, **só com um aviso no
log**. O script agora confere `@@innodb_buffer_pool_size` e aborta se a config não valeu.

Números de notebook com o container limitado a 2 GB: no `t4g.medium` a importação deve
ficar entre 10 e 20 min. **A janela da virada é dominada pela importação** (o dump do RDS
leva 45 s). Medir de novo na Fase 3.

Não dá para testar fora do servidor real: o `provisionar-servidor.sh unico` de ponta a ponta
(systemd, apt, certbot com DNS de verdade).

Itens originais da fase:

1. **`infra/provisionar-servidor.sh` com modo servidor único:** instala MySQL 8.4 e Redis
   locais e ajusta tudo para 4 GB:
   - `innodb_buffer_pool_size` ~1,5 G;
   - `pm.max_children` 4;
   - swap de 4 GB;
   - Redis com `maxmemory` 128 MB, `volatile-lru` (nunca `allkeys-lru`) e AOF ligado,
     porque agora a fila mora nele e não pode sumir num restart.
2. **HTTPS com Let's Encrypt** (certbot + nginx), já que sem ALB não há certificado do ACM.
   O Reverb passa a ser servido pelo nginx (proxy de WebSocket em `/app`), na mesma porta 443.
3. **`configurar-daemons.sh unico`:** Reverb + fila + fila `ia` + scheduler numa máquina.
4. **Backup:**
   - Política do Data Lifecycle Manager: snapshot diário do disco, guardar 7 (Fase 3).
   - Cron de hora em hora: `mysqldump --single-transaction` comprimido para o S3. Regras de
     ciclo de vida no bucket (Fase 3): `backups/mysql/horario/` 2 dias,
     `backups/mysql/diario/` 14 dias. ~18 GB guardados, ~US$ 0,75/mês.
5. **Teste de restauração:** subir uma máquina descartável a partir do dump do S3 e
   conferir as contagens (`clientes`, `faturamentos`, `pedidos`). Sem isso não há virada.
6. **Monitoramento mínimo:** os 3 alarmes customizados (fila, aquecimento, jobs falhados)
   continuam valendo. Trocar os nativos de ALB/RDS por um alarme de status check da
   instância e de disco > 80%.

## Licitações (Virgínia): enxugar no lugar, NÃO ir para o Lightsail — decidido em 10/12

A máquina `i-0db144d9beadfad5c` roda TRÊS sistemas, todos pela IAM role da instância (que
lá funciona): Licitações (S3, backup diário), bobcomerce (`bob.autopel.online`: Secrets
Manager, Parameter Store, Bedrock — é dele o gasto de IA de nov/2026) e **AUTOPRINT**
(ingestão Bling/ML do BI da Lele, `/etc/cron.d/autoprint-ingest`, alertas por SNS).
Lightsail não tem role: seriam 4 chaves de acesso e 3 sistemas reconfigurados para
ganhar ~US$ 9/mês. Decisão: enxugar no lugar, um passo por vez, conferindo entre eles.

| # | Passo | Status |
|---|---|---|
| 1 | Apagar o bastion `licitacoes-bastion` (t3.nano, SSH aberto ao mundo, sem acesso ao app) | ✅ 10/12 (−US$ 8) |
| 2 | Observar Licitações, bob e AUTOPRINT 1-2 dias | ⏳ |
| 3 | Swap de 2 GB no servidor | |
| 4 | t4g.medium → t4g.small, fora do expediente e longe das 03:30 UTC (rodada do AUTOPRINT) | (−US$ 12) |
| 5 | Observar memória 2-3 dias; voltar para medium se apertar | |
| 6 | PDF para a diretoria com os números finais | |

⚠️ A instância é do CDK (`LicitacoesStack`, repositório do Licitações): um `cdk deploy`
volta o tipo para t4g.medium. O bastion era manual, fora do CDK.

## ✅ SP APAGADO em 2026-12-10 (tarde)

Apagados em `sa-east-1`: app-1, app-2 e discos; RDS `crm-v2-prod` (Multi-AZ); ElastiCache
`crm-v2-redis`; ALB `crm-v2-alb` e os 2 target groups; os 4 EIPs; os SGs `crm-v2-app`,
`crm-v2-alb`, `crm-v2-db`, `crm-v2-redis`; os subnet groups; o snapshot
`pre-upgrade-84-20261104`; os 10 alarmes de infraestrutura.

**Sobrou de propósito:** o snapshot final `crm-v2-prod-final-20261210` (20 GB, ~US$ 2/mês),
o bucket S3 (o servidor novo usa), o tópico SNS e os 3 alarmes `CRM-V2`. A "volta para SP"
descrita abaixo **não existe mais**: recuperação = restaurar o snapshot final ou um dump
de `backups/mysql/` no servidor único (`infra/restaurar-banco.sh`).

Achado no caminho: `metricas:publicar` (e o cliente do Bedrock) não liam a chave do `.env`
e falhavam em silêncio — corrigido com `App\Support\Aws\Credenciais`. O alarme
`crm-v2-jobs-falhando` está vermelho com razão: 34 jobs falhados antigos, ~30 deles
e-mails de solicitação de cadastro recusados pelo SMTP desde set/2026 (o Tony decidiu
NÃO reenviar).

## ✅ VIRADA FEITA em 2026-12-10 (~12h BRT)

`crm.autopel.online` roda no servidor único de Mumbai desde 10/12/2026.

| O quê | Valor |
|---|---|
| Instância | `i-0e6768fb71e0a8046`, `t4g.medium`, `ap-south-1a`, EIP `13.126.194.240` |
| SG | `sg-055f377b90761ceba` (`crm-v2-unico`): 22 só de 177.118.0.135; 80/443 abertos |
| DNS | `crm.autopel.online` A 13.126.194.240 (TTL 60); `crm-novo` A idem (provisório) |
| Credencial AWS | usuário IAM `crm-v2-app-chave`, chave no `.env` (a role segue quebrada) |
| Certificado | Let's Encrypt `crm` (crm + crm-novo), renovação automática, sem e-mail |
| Backup | cron `/etc/cron.d/crm-backup` (minuto 40) → `s3://…/backups/mysql/`, lifecycle 2 d / 14 d |
| Medido | cópia final: dump+transferência 226 s, importação 5 min; páginas logadas 84-624 ms no servidor |

Conferido na virada: HTTPS, WebSocket (101), SMTP autenticando do IP novo, Portal
respondendo, S3 e CloudWatch pela chave, scheduler rodando, zero erro no log.

**SP desligado, NÃO apagado** (reserva): app-1/app-2 e `crm-v2-prod` em *stopped*;
ALB, ElastiCache e EIPs do ALB seguem cobrando até a Fase 5. Notificações dos 10 alarmes
de infraestrutura desligadas (`disable-alarm-actions`); os 3 da aplicação (namespace
`CRM-V2`) continuam e agora leem o servidor novo.
⚠️ **O RDS religa sozinho em 7 dias (17/12)** se não for apagado antes.

**Volta para SP** (perde o que entrou em Mumbai depois da virada):
1. `aws ec2 start-instances` app-1/app-2 e `aws rds start-db-instance crm-v2-prod` (~10 min).
2. Nos dois nós: `php artisan up`; no app-2: `crontab ~/crontab.bak-virada`.
3. Route 53: `crm.autopel.online` de volta para alias A →
   `dualstack.crm-v2-alb-40682473.sa-east-1.elb.amazonaws.com` (zona `Z2P70J7HTTTPLU`).
4. `aws cloudwatch enable-alarm-actions` nos 10 alarmes.

### Fase 3: servidor novo em Mumbai (produção intocada)

**Decisões de 10/12:** sem Spot. Sem esperar a AWS consertar a IAM: a credencial vai por
**chave de acesso no `.env`** (plano B).

**Chave de acesso (substitui o instance profile enquanto a IAM não volta):**
- Usuário IAM `crm-v2-app-chave`, com **as mesmas permissões da role `crm-v2-app`** e
  nada além: políticas gerenciadas `crm-v2-s3` (só o bucket do CRM) e
  `crm-v2-monitoramento` (métricas `CRM-V2` + SNS `crm-v2-*`), e a inline do Bedrock
  (só o Sonnet 4.6).
- A chave vai **só** para o `.env` do servidor (`AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`).
  Não é impressa, não vai para o repositório, não fica na máquina do Tony.
- Quando a IAM voltar: trocar para instance profile, apagar as duas linhas do `.env`,
  desativar e apagar a chave.

**Modo teste — até a virada, o servidor novo não pode agir no mundo real.** Ele roda com
uma cópia do banco de produção, e em produção hoje estão LIGADOS o Portal (pedido no
SIC), o resumo diário por e-mail e o SMTP de verdade. No `.env` de teste:

| Chave | Teste | Produção (na virada) |
|---|---|---|
| `APP_URL` | `https://crm-novo.autopel.online` | `https://crm.autopel.online` |
| `MAIL_MAILER` | `log` | `smtp` |
| `PORTAL_PEDIDOS_HABILITADO` | `false` | igual a SP |
| `RESUMO_EQUIPE_HABILITADO` | `false` | igual a SP |
| `RECEITA_INATIVACAO_HABILITADA` | `false` | igual a SP |
| scheduler (cron) | **sem cron** | `configurar-daemons.sh unico` de novo |

Sem scheduler também não há import do TOTVS, métrica no CloudWatch (que se misturaria com
a de SP nos alarmes) nem aquecimento automático. ⚠️ O `artisan serve` não vem ao caso aqui
(é nginx + FPM, que lê o `.env`), mas vale a regra de sempre: conferir pelo `.env`, nunca
por variável de ambiente.

Passos:
1. Usuário IAM + chave (acima).
2. Em `ap-south-1`, VPC padrão: SG `crm-v2-unico` com 22 só do IP da Autopel
   (177.118.0.135), 80/443 abertos. Par de chaves `crm-v2` (a mesma de SP).
3. EC2 `t4g.medium`, Ubuntu 24.04 ARM, 60 GB gp3, **sem** instance profile; Elastic IP.
4. Route 53: `crm-novo.autopel.online` A → EIP (registro novo; o `crm.` não é tocado).
5. `provisionar-servidor.sh unico` → `.env` em modo teste → `deploy.sh --migrar` →
   `configurar-daemons.sh unico` → remover o cron do scheduler → certificado do `crm-novo`.
6. Dump do RDS (a partir do app-2) → importar no `palma_v2` novo (`restaurar-banco.sh
   --arquivo`), medindo o tempo. `cache:aquecer`.
7. Ciclo do backup de verdade: `backup-banco.sh` → S3 → `restaurar-banco.sh` no
   `palma_v2_restauro` → contagens → apagar o `palma_v2_restauro`.
8. Regras de ciclo de vida no bucket (`backups/mysql/horario/` 2 dias, `diario/` 14 dias).
9. Conferir pelo navegador (`crm-novo`): login, Painel, Carteira, sino, foto, Excel.

Detalhe original:

1. Criar VPC/SG em `ap-south-1`: 22 só do IP da Autopel; 80/443 aberto; 3306 fechado.
2. EC2 `t4g.medium` Ubuntu 24.04 ARM, disco 60 GB gp3, IP público, IAM role com S3/Bedrock/CloudWatch.
3. Provisionar, fazer deploy e restaurar uma CÓPIA do banco (dump do RDS).
4. Testar por IP/host temporário: login, Painel, Carteira, Excel, upload de foto, cotação
   (o venv do motor Python), um `totvs:atualizar` manual.
5. Medir as telas pesadas e o import completo em 4 GB. Se inviável, `t4g.large`.

### Fase 4: virada (janela de 1-2 h, fim de tarde ou sábado)

1. Avisar os usuários. `php artisan down` nos nós de SP.
2. Parar scheduler e workers em SP (nada pode escrever no banco depois do dump).
3. `mysqldump` do RDS → S3 → importar em Mumbai. Medir o tempo na Fase 3, para a janela
   não ser chute.
4. `.env` final, `config:cache`, `cache:aquecer`.
5. Route 53: `crm.autopel.online` sai do alias do ALB para um registro A com o IP novo,
   TTL 60.
6. Conferir:
   - webhook do site (`/webhooks/wordpress-leads`): a URL não muda;
   - webhook do SIC;
   - e-mail (SMTP);
   - `POWERBI_*` e o `api_url` de quem chama a API.
7. **Volta segura:** SP fica **desligado, não apagado**, por 1-2 semanas. Para voltar,
   basta religar e repor o alias do ALB. Só que os dados escritos em Mumbai nesse meio
   tempo se perdem, então a decisão de voltar precisa sair nas primeiras horas.

### Fase 5: limpeza (depois de 1-2 semanas estáveis)

1. Snapshot final do RDS (guardar), depois apagar: RDS, ElastiCache, ALB, target groups,
   EC2 app-1/app-2, discos e EIPs.
2. Apagar o segredo do RDS no Secrets Manager (aquele da rotação de 7 dias que já derrubou
   produção).
3. Alarmes do CloudWatch de SP que não fazem mais sentido.
4. Licitações + bobcomerce: migrar para Lightsail 2 GB, sem o bastion (o Lightsail tem SSH
   pelo navegador). ⚠️ As imagens vêm do ECR em us-east-1, e o Lightsail não tem IAM role:
   o `docker pull` precisa de credencial de um usuário IAM só com leitura no ECR. Atualizar `licitacoes.autopel.online` e `bob.autopel.online`. Hoje ele está
   numa stack CloudFormation/CDK (`LicitacoesStack`): sair dela de forma explícita, sem
   deixar a stack apagar recursos sozinha.
5. Atualizar o CLAUDE.md (Regra nº 9, seção de hospedagem) e o `docs/deploy-aws.md`.

## 6. Em aberto

- O S3 fica em SP (19 GB, ~US$ 0,80/mês). Mover para Mumbai economiza centavos, e o
  download pelo navegador continua indo direto de SP para o usuário.
- Sair da AWS (Hetzner, Oracle) faria o mesmo por R$ 50-150/mês. É troca de fornecedor e
  de forma de pagamento, então fica com a diretoria.
