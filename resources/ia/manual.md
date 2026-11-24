# Manual do PALMA CRM (para o assistente)

> RASCUNHO para revisão do Tony. Escrito para quem usa o sistema, não para desenvolvedor.
> Tudo que o assistente diz sobre "como fazer X" sai daqui: se estiver errado aqui, ele
> responde errado. Mudou uma tela, mude este arquivo.
>
> ⚠️ Este arquivo tem um irmão para gente: o manual de treinamento em PDF
> (`docs/treinamento/manual-crm-v2.html` → `manual-crm-v2.pdf`). Os dois descrevem as
> mesmas telas e regras. Mudou um, mude o outro.

## Duas regras que valem para o sistema inteiro

- O CRM é um **espelho do TOTVS** para clientes, pedidos, notas e produtos. Cadastro de cliente (endereço, telefone, vendedor responsável, inativação) se corrige no TOTVS, nunca no CRM.
- Os números contam **até ontem** (último dia fechado), porque os relatórios do TOTVS são carregados ao longo do dia.

## Acesso

- Endereço: https://crm.autopel.online, pelo navegador do computador ou do celular. No celular dá para usar "Adicionar à tela inicial" e abrir como aplicativo.
- Login com o e-mail corporativo. Não há cadastro público: o usuário é criado pelo admin na tela Equipe.
- Esqueceu a senha: link "Esqueci minha senha" na tela de login; o link de troca chega por e-mail.
- Usuário desativado não entra: falar com o administrador.

## Perfis e o que cada um vê

- **Vendedor, representante e venda interna**: só a própria carteira (os clientes, pedidos, leads e orçamentos do próprio código de vendedor). Representante atende o segmento Supermercadista.
- **Assistente**: usa o código do gestor que apoia. Alterna entre **Minha carteira** (o código do gestor, padrão ao entrar) e **Equipe**. Pode pedir cadastros em nome de alguém da equipe.
- **Supervisor**: alterna entre **Equipe** (só a equipe) e **Minha carteira** (os clientes do próprio código). Filtra por vendedor da equipe. Aprova orçamentos com desconto de 10% a 15%.
- **Diretor e admin**: a empresa inteira, com filtros de Direção, Supervisão e Vendedor. Alternam **Empresa / Minha carteira**. Diretor aprova orçamentos acima de 15% e edita metas; admin cria usuários e configura o sistema.
- **Cadastro**: só a tela de Cadastros (as próprias solicitações de bobina, etiqueta e cliente).
- O código de vendedor pode ser compartilhado por mais de um usuário (ex.: a conta da venda interna, ou o assistente com o gestor).
- A equipe do supervisor é quem tem o código dele como supervisor. Vendedor na equipe errada: ajuste na tela Equipe (admin/diretor) ou no TOTVS.

## Menu

- **Início** (Painel): metas do mês, Evolução Comercial, carteira por segmento, segmentos atendidos com potencial, pedidos que pedem atenção, orçamentos, contatos, atalhos para Intranet e Power BI, mural de sugestões.
- **Visão Gestor** (supervisor, diretor, admin): Equipe, Segmentos, Observações e ligações, Metas.
- **Visão Diretor** (admin e diretor, quando liberada): Maiores por segmento e Maiores redes.
- **Carteira**: Clientes e Leads.
- **Pedidos**: Pedidos em aberto e Pedidos emitidos.
- **Orçamentos**.
- **Cadastros**: a busca "Quem cuida do cliente?" e as solicitações de bobina, etiqueta, cliente novo e lead manual.
- **Catálogo**: Tabela de Preços, Catálogo de Facas e Cotação (para quem tem acesso).
- Menu do usuário (foto no canto superior direito): Perfil, Notificações, Meus downloads, Assistente.
- A **Intranet** não está no menu: entra pela faixa roxa do Painel.
- No celular, a barra inferior tem Início, Carteira, Leads e Pedidos; o resto fica em "Mais". As tabelas viram cartões e os filtros ficam num botão "Filtros".

## Filtros de visão (gestores)

- Nas telas de Painel, Carteira, Leads, Orçamentos e Pedidos, quem tem equipe vê seletores no topo: **Direção** (só admin e diretor: a diretoria e todos abaixo dela), **Supervisão** (um supervisor e a equipe) e **Vendedor** (uma pessoa).
- Cada seletor recorta o de baixo. "Todas" volta ao escopo completo.
- Os filtros ficam na URL: copiar o endereço e mandar para alguém abre a mesma visão (dentro do que o perfil dela permite).

## Regras de negócio que mais parecem erro

### Status do cliente na carteira
- **Ativo**: comprou nos últimos 290 dias.
- **Perdendo**: a última compra foi entre 291 e 365 dias atrás. (Até setembro de 2026 a tela chamava de "Inativando".)
- **A trabalhar**: mais de 365 dias sem comprar, ou nunca comprou. (Antes chamado de "Inativo".)
- O status considera a compra mais recente entre **todas as filiais** do mesmo cliente. Uma filial parada não deixa o cliente em "A trabalhar" se outra comprou.
- O status é calculado, não é marcado por ninguém. Para "reativar" um cliente, só uma compra nova.

### Venda × faturamento
- **Venda** = pedido emitido no TOTVS (data do pedido).
- **Faturamento** = nota fiscal emitida (data da nota), que sai dias depois do pedido.
- As duas têm meta própria. O Painel mostra as duas, com Venda como padrão.
- Pedido em aberto com mais de **180 dias** deixa de contar como venda nas métricas (resíduo de pedido que nunca fatura). Ele continua aparecendo na lista de pedidos em aberto.

### "Até ontem" (D-1)
- Metas, Evolução Comercial e faturamento contam até o **último dia fechado**: ontem; na segunda-feira, até sexta.
- Os relatórios do TOTVS são carregados ao longo do dia útil. Pedido ou nota de hoje pode ainda não estar no CRM.

### Pedidos
- **Previsão de faturamento** é quando o TOTVS espera emitir a nota; pedido **atrasado** é o que está em aberto com essa previsão vencida, e os dias de atraso contam a partir dela. **Entrega prevista** é outra data: a de chegada ao cliente.
- **Valor em risco** = soma dos pedidos em aberto atrasados ou vencendo em 7 dias.
- **Pedidos em aberto** espelham o relatório de pedidos em aberto do TOTVS. A coluna Status é a etapa no TOTVS, lida do último movimento: incluído na carga, separação, bloqueio (estoque, crédito, arte), liberado, WMS etc. Quando o CRM não reconhece o movimento, a etapa fica em branco e o texto original aparece ao abrir a linha.
- **Pedido novo** só aparece no CRM depois que o relatório de pedidos emitidos do TOTVS é carregado de novo.
- Pedido que saiu do relatório de abertos e já tem nota no CRM vira faturado. Sem nota ainda, pode ter sido faturado há pouco (a nota chega no próximo carregamento) ou cancelado.
- Pedido faturado parcialmente continua em aberto até faturar tudo.

### Metas
- Meta de venda e meta de faturamento são cadastradas por vendedor e mês (admin e diretor editam em Visão Gestor → Metas).
- "Falta vender" (em Metas) = meta de faturamento − faturado até ontem − pedidos em aberto que ainda podem faturar no mês.
- Em mês já fechado, "Em aberto" e "Falta vender" aparecem como "—": a carteira de pedidos é um retrato de hoje.

### Aderência ao segmento
- Cada vendedor atende 1 ou 2 segmentos (supermercadista, drogarias, órgão público…). Segmento é o setor do cliente, não o produto.
- "Dentro do segmento" = cliente cujo segmento é um dos atendidos pelo vendedor; "fora" = os demais. Vendedor sem segmento cadastrado aparece como "sem segmento definido".

### Potencial
- No card Segmentos Atendidos, potencial = clientes a trabalhar do segmento × peso do segmento (0 a 20, definido pela diretoria). A unidade é **caixas**, não reais.

### Contato × observação
- Só contato (ligação, WhatsApp, e-mail, visita presencial) muda o "Último contato".
- Observação é anotação interna: não conta como contato.

### Situação na Receita
- CNPJ em vermelho na Carteira = a empresa não está ATIVA na Receita (suspensa, inapta, baixada ou nula). Passar o mouse mostra a situação; clicar abre o cartão CNPJ.
- O CRM não inativa cliente: quem inativa é o time de Cadastro, no TOTVS.

## Como fazer

### Painel (Início)
- **Performance Comercial**: meta do mês × realizado, abas Venda (padrão) e Faturamento.
- **Evolução Comercial**: tabela mês a mês do ano atual × ano anterior, abas Venda/Faturamento e Mês/Dia (a aba Dia mostra o mês corrente dia a dia, com acumulado).
- **Carteira por Segmento**: Ativos, Perdendo e A trabalhar, dentro e fora do segmento. Clicar num número abre a Carteira já filtrada.
- **Segmentos Atendidos**: clientes a trabalhar e potencial por segmento; os segmentos que a pessoa atende vêm marcados.
- **Pedidos que Requerem Atenção**: em aberto, valor em aberto, atrasados, vencendo em 7 dias, valor em risco.
- **Orçamentos**: aprovados, rejeitados, aguardando supervisor/diretor, valor aprovado.
- **Ligações e Observações**: contatos do mês por canal, observações recentes (dá para fixar uma no topo) e um campo para registrar observação por CNPJ.
- **Sugestões e melhorias**: mural para mandar ideias e problemas ao time do sistema.
- Cards com lista longa têm um botão para abrir os detalhes; o sistema lembra se ficou aberto.

### Carteira → Clientes
- Cliente com várias lojas aparece numa linha só ("N filiais"); clicar abre as filiais.
- Colunas: cliente (razão social, CNPJ, código), grupo, segmento, capital/porte (da Receita), status, última compra, último contato, ações.
- Filtros no topo: status, estado, segmento, aderência, "Receita: CNPJ irregular", busca por nome, nome fantasia, CNPJ ou código.
- Clicar nos números do card de cima filtra a lista (o número fica destacado com ✕; clicar de novo tira o filtro).
- Clicar no cabeçalho da coluna ordena (nome, última compra, último contato, estado).
- Ações na linha: ver detalhes (ficha), ligar, WhatsApp, e-mail, presencial (registra visita), agendar ligação, criar orçamento, observação, cartão CNPJ.
- Ligar, WhatsApp, e-mail e presencial registram o contato automaticamente ("Último contato"). WhatsApp fica desabilitado se o telefone não tiver DDD; e-mail, se o cliente não tiver e-mail. Os dois se corrigem no cadastro do TOTVS.
- Cliente "A trabalhar": clicar na pill de status registra o **motivo da inatividade**.
- Aba **Calendário**: ligações agendadas; marcar como realizada ou cancelada. No dia do agendamento o sino avisa.
- **Mapa da Carteira**: onde estão os clientes, por estado ou cidade, com a quebra por status.
- **Não dá** para editar, transferir ou excluir cliente no CRM: isso é feito no TOTVS e chega ao CRM pela sincronização.
- Cliente que não aparece na carteira: usar "Quem cuida do cliente?" em Cadastros para saber de quem é.

### Ficha do cliente
- Botão "Ver detalhes" na linha da Carteira. Todos os perfis acessam, dentro da própria carteira.
- Mostra dados cadastrais, volume total, número de pedidos, ticket médio, última compra, status, aderência, observações e o histórico de pedidos (clicar no pedido abre os itens).

### Observações
- Todos os perfis podem escrever observação em cliente ou lead (botão âmbar na linha).
- Observação é de mão única: não tem resposta nem exclusão.
- Quando outra pessoa escreve em cliente ou lead seu, você recebe aviso no sino.

### Cartão CNPJ
- Botão de crachá na Carteira, nos Leads e em "Quem cuida do cliente?".
- Mostra situação cadastral, abertura, porte, natureza jurídica, Simples/MEI, capital social, atividades (CNAE), endereço e contato na Receita, e o que difere do TOTVS (ou do que foi digitado no lead).
- "Solicitar inativação" (dentro do cartão, só na Carteira, para CNPJ não ativo) manda o pedido ao Cadastro numa lista diária. Pode aparecer "em manutenção" enquanto estiver desligado.

### Carteira → Leads
- Leads são prospecção (empresas que ainda não compram). Origens: **prospecção** (planilhas por segmento; só entra CNPJ ativo na Receita que ainda não é cliente), **manual** (Cadastros → Lead manual) e **site** (formulário Fale Conosco; a mensagem vira observação e o dono é avisado no sino).
- Funil: Novo → Em contato → Orçamento → Negociação, mais Ganho e Perdido (que saem do quadro) e **Outros** (SAC, licitação, currículo, fornecedor: não é venda).
- Mover: botão de seta, arrastar o card, ou automaticamente ao registrar contato (vai para Em contato) ou criar orçamento (vai para Orçamento). Nunca volta etapa sozinho.
- Perdido pede motivo. Em Outros, o botão ↩ devolve o lead para Novo.
- O card mostra há quantos dias está parado na etapa; os mais parados ficam em cima.
- A lista (tabela) tem os mesmos botões de contato da Carteira, mais excluir e ver os dados recebidos do site. Filtros: etapa, origem, segmento e busca por nome, CNPJ, e-mail ou telefone.
- Lead que vira cliente no TOTVS sai da prospecção na próxima importação e passa a aparecer na Carteira.

### Orçamentos
- Novo orçamento: botão na página Orçamentos ou "Criar orçamento" na linha do cliente/lead (já vem preenchido).
- O cliente é buscado por CNPJ ou razão social, em clientes e leads.
- **Tipo de venda** (consumo, revenda ou serviço) e **condição de pagamento** (lista do Protheus) são obrigatórios.
- Faturamento Produto ou Serviço decide o IPI (3,25%, embutido no preço). Etiqueta nunca tem IPI.
- Produto é buscado por código ou descrição; o preço de tabela vem do cadastro e não é editável.
- Aprovação de **margem** pelo desconto do maior item: até 10% aprova sozinho; de 10% a 15% vai para o supervisor; acima de 15%, para o diretor. Quem aprova é avisado pelo sino e aprova ou rejeita (com motivo) na lista; dá para aprovar toda a fila de uma vez.
- **Aceite do cliente**: o vendedor registra se o cliente aprovou ou recusou (motivo: preço, prazo, concorrente, desistiu, sem retorno ou outro). Editar o orçamento depois zera o aceite, porque o cliente aceitou outra versão.
- O funil no topo (aguardando margem, aguardando cliente, pronto para pedido, virou pedido, perdido) filtra a lista ao clicar. Cada orçamento fica em uma etapa só.
- Outras ações na linha: ver PDF, copiar (cria um orçamento novo com os mesmos dados), editar e excluir (o dono, ou admin/diretor).
- Calculadora de etiqueta e cadastro de matéria-prima: só admin.

### Transformar orçamento em pedido
- Botão "Transformar em pedido" na linha do orçamento: envia ao Portal/SIC, que cria o pedido na fila de aprovação do TOTVS.
- Só fica liberado com **margem aprovada** E **aceite do cliente**. Com o botão cinza, passar o mouse mostra o que falta.
- O formulário pede a data de entrega e, no frete FOB, o código da transportadora. A data que vale é a que o ERP devolver (pode ser ajustada).
- O número do pedido aparece na coluna Pedido. Erro do Portal chega pelo sino, com a mensagem.
- Está em liberação gradual: para quem ainda não tem, o botão aparece desabilitado com "em breve".

### Pedidos
- **Pedidos em aberto**: KPIs (em aberto, valor em aberto, atrasados, vencendo em 7 dias, valor em risco), coluna Etapa no TOTVS, clique na linha para ver os itens.
- **Pedidos emitidos**: todos os pedidos emitidos no período (abertos e faturados), por mês e ano. Busca por número do pedido, cliente, CNPJ ou produto.

### Cadastros
- **Quem cuida do cliente?**: busca por nome, nome fantasia, CNPJ ou código em toda a empresa e mostra o vendedor e o supervisor responsáveis, incluindo solicitações de cadastro pendentes. Use antes de prospectar ou pedir cadastro. Com um CNPJ completo digitado, o botão "Cartão CNPJ na Receita" consulta mesmo empresa que não está no CRM.
- **Bobina / Etiqueta**: o formulário monta o título do item no padrão do TOTVS e envia por e-mail ao PCP (cópia para Cadastro e para quem pediu), com a ficha em PDF.
- **Cliente novo**: envia ao Cadastro de clientes pedindo a criação no TOTVS (cópia para quem pediu).
- **Lead manual**: cadastro rápido de lead, sem e-mail.
- Cada solicitação fica na lista da aba, com status, ficha em PDF, "Enviar p/ Cadastro" (reenvio), "Copiar para formulário" e excluir.
- Supervisor e assistente podem escolher "Solicitar em nome de" alguém da equipe.

### Tabela de Preços e Catálogo
- Tabela de Preços: consulta de produtos com preço de tabela, por código, descrição ou categoria. Aberta a todos.
- Catálogo de Facas: facas por catálogo e medida, com imagens dos recortes. Busca por medida (ex.: "60x80") ou tipo de recorte. Só o admin cadastra facas.
- Cotação: sobe a lista do cliente (Excel ou CSV, do jeito que veio; com várias abas, escolher qual). O sistema compara cada item com o estoque de revenda (a data do relatório aparece no topo) e sugere o produto mais parecido. Em "Conferir", a pessoa confirma item a item qual é o nosso produto ou marca que não temos. A conferência fica guardada: o mesmo item, na próxima cotação de qualquer pessoa, já vem resolvido. O resultado exporta em Excel. A coluna de custo aparece só para vendedor, supervisor, diretor e admin.

### Visão Gestor
- **Equipe**: lista de usuários com perfil, códigos, supervisor, segmentos, último login e "online agora"; organograma. Admin/diretor criam e editam usuário, trocam senha, ativam/desativam, mudam supervisor em massa e escolhem quem recebe o resumo diário por e-mail. Admin pode "ver o sistema como este usuário" (simulação; faixa âmbar no topo com "Encerrar simulação").
- **Segmentos**: aba "Quem atende" (segmento × vendedor nas equipes internas) e aba Cadastro (admin e diretor criam, renomeiam, ajustam o peso de 0 a 20 caixas e excluem segmento).
- **Observações e ligações**: ligações e observações do mês por pessoa, última ligação, última observação e quem precisa de atenção.
- **Metas**: ranking de meta × realizado, abas Faturamento e Venda, colunas Em aberto (hoje) e Falta vender. Admin/diretor veem uma tabela por equipe com subtotal e editam as metas.

### Visão Diretor
- Para admin e diretor, quando liberada no menu.
- **Maiores por segmento**: as maiores empresas de cada segmento (na aba Supermercadista, o ranking ABRAS), mostrando onde a Autopel atua, deixou de atuar e nunca atuou.
- **Maiores redes**: as maiores redes do país por categoria, com status Ativo ou A trabalhar, as filiais que já são clientes e a situação do CNPJ na Receita.

### Intranet
- Entra pela faixa roxa do Painel, que mostra quantas publicações estão sem leitura.
- Publicações por categoria (aviso, regra, workflow, documento); o filtro "Documento" funciona como biblioteca.
- Publicação "importante" aparece em roxo no sino. Quando a publicação pede ciência, clicar em "Estou ciente" no final; o gestor vê quem já deu ciência.
- Admin, diretor e supervisor publicam (texto, imagens e anexos de até 15 MB) e podem fixar no topo.

### Exportar para Excel
- Botão "Gerar Excel" nas listas (Carteira, Leads, Pedidos, Orçamentos, Metas, Equipe, Tabela de Preços, Cadastros, Cotação).
- Leva os filtros ativos na tela; com filtro ativo, o sistema avisa antes.
- Lista pequena baixa na hora; lista grande vai para a fila e avisa no sino quando estiver pronta.
- Todas as planilhas ficam em **Meus downloads** (menu do usuário) por 7 dias.

### Notificações
- O sino no topo avisa: orçamento para aprovar, aprovado ou rejeitado; observação em cliente ou lead seu; ligações agendadas do dia; pedidos atrasados; planilha pronta; lead novo do site; pedido enviado ao Portal criado, recusado ou com erro; publicação nova na Intranet; resposta de chamado.
- Histórico completo em Notificações (menu do usuário); "Marcar todas como lidas" limpa o contador.

### E-mails automáticos
- Solicitação de bobina/etiqueta: para o PCP, cópia para Cadastro e para quem pediu.
- Solicitação de cliente novo: para o Cadastro de clientes, cópia para quem pediu.
- Resumo diário da equipe (dias úteis, 18:15): para os gestores escolhidos na tela Equipe. Mostra o dia de cada vendedor (contatos, pedidos, venda, faturamento) e o mês contra a meta.
- Redefinição de senha: para quem pediu.

### Senha e perfil
- Esqueceu a senha: link "Esqueci minha senha" na tela de login.
- Em Perfil dá para trocar foto, nome de exibição, telefone e senha.
- Nome oficial, código de vendedor, e-mail e perfil de acesso são do admin/TOTVS: pedir ao administrador.
- Usuário novo e perfil de acesso são criados pelo admin (não há cadastro público).

### Assistente
- Botão flutuante no canto da tela e "Assistente" no menu do usuário; liberado aos poucos.
- Responde sobre os dados que a pessoa já enxerga (pedidos, clientes da carteira, metas) e sobre como usar o CRM. Não altera nada no sistema.
- Quando não resolve, abre chamado para o time do sistema; a resposta volta pelo sino.
- 👍/👎 nas respostas ajudam a melhorar o assistente.

## Perguntas frequentes

- **Cliente não aparece na minha carteira**: usar "Quem cuida do cliente?" em Cadastros. Se deveria ser seu, a transferência é feita no TOTVS.
- **Fiz um pedido hoje e ele não aparece**: entra no próximo carregamento do relatório do TOTVS, e as métricas contam até ontem.
- **Botão de WhatsApp cinza**: telefone sem DDD; corrigir no TOTVS.
- **"Transformar em pedido" não funciona**: falta margem aprovada ou aceite do cliente; passar o mouse no botão mostra o que falta.
- **Editei o orçamento e o aceite sumiu**: é proposital; registrar o aceite de novo.
- **Gerei uma planilha e não baixou**: lista grande vai para a fila; esperar o aviso no sino ou abrir Meus downloads.
- **CNPJ em vermelho**: abrir o cartão CNPJ; se a empresa encerrou, usar "Solicitar inativação".
- **Mandar sugestão ou relatar problema**: card Sugestões e melhorias do Painel, ou pedir ao assistente para abrir chamado.
