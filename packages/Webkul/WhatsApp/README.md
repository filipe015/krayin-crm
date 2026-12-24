# Módulo WhatsApp (WAHA) — publicação no Easypanel

Inbox de WhatsApp dentro do Krayin, ligado a um servidor **WAHA**. Recebe e envia texto,
mostra o status de entrega (✓ ✓✓), reconhece edições e exclusões, e vincula cada conversa a um lead.

```
 WhatsApp ⇄ WAHA (já existe) ──webhook (HMAC)──▶ Krayin ──▶ MySQL
                  ▲                                 │
                  └──── sendText (X-Api-Key) ◀── fila (worker) ◀── Inbox
```

O endpoint antigo do n8n (`…/whatsapp/messages/receive`) continua funcionando sem mudanças.

## 1. Antes de começar

1. **Backup do MySQL.** A publicação cria 3 migrações e altera duas tabelas existentes
   (`whatsapp_conversations` e `whatsapp_messages`).
2. **Teste primeiro num serviço separado**, com uma cópia do banco, antes de tocar no Krayin
   que você usa no dia a dia:
   ```bash
   # no console do serviço MySQL
   mysqldump -u root -p krayin > /tmp/krayin.sql
   mysql -u root -p -e "CREATE DATABASE krayin_teste CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
   mysql -u root -p krayin_teste < /tmp/krayin.sql
   ```
3. **Envie a branch para o GitHub** (o Easypanel constrói a partir dele):
   ```bash
   git push origin feat/whatsapp-inbox
   ```

## 2. Variáveis de ambiente do serviço do Krayin

Mantenha as que já existem (`APP_KEY`, `DB_*`, e-mail…) e acrescente ou ajuste:

| Variável | Valor | Observação |
|---|---|---|
| `APP_ENV` | `production` | |
| `APP_DEBUG` | `false` | |
| `APP_URL` | `https://seu-krayin.exemplo.com` | O endereço público, com https |
| `APP_TIMEZONE` | `America/Sao_Paulo` | Os horários das mensagens dependem disso |
| `QUEUE_CONNECTION` | `database` | Usa as tabelas `jobs`/`failed_jobs` que já existem. Sem Redis novo |
| `QUEUE_WORKER` | `true` | O container roda o worker sozinho (padrão) |
| `WAHA_API_URL` | `https://seu-waha.exemplo.com` | Sem barra no final |
| `WAHA_API_KEY` | a chave do WAHA | **Nunca** colocar no repositório |
| `WAHA_HMAC_SECRET` | `openssl rand -hex 24` | 16+ caracteres. Tem que ser **igual** ao do webhook do WAHA |
| `RUN_MIGRATIONS` | `true` só no 1º deploy | Aplica as migrações ao iniciar. Depois volte para `false` |

Gerar os segredos: `openssl rand -hex 24`.

## 3. Volumes

- Se ainda não existir, monte um volume em `/var/www/html/storage/app` (anexos e uploads).
- Sessões de login ficam em arquivo, então **um novo deploy desloga os usuários**. É esperado.

## 4. Passo a passo

1. Backup feito (seção 1).
2. No Easypanel, no serviço do Krayin (ou no serviço de teste): **Source → branch `feat/whatsapp-inbox`**.
3. Ajuste as variáveis (seção 2) e faça o **Deploy**.
4. Confirme as migrações. No console do serviço:
   ```bash
   php artisan migrate:status | grep -i whatsapp
   ```
   As três migrações novas devem aparecer como `Ran`. Se usou `RUN_MIGRATIONS=true`, volte agora para `false`.
5. **Permissões.** Administradores com acesso total já veem tudo. Para os outros perfis, em
   Configurações → Usuários → Perfis, marque **WhatsApp**, **Gerenciar conversas** e **Enviar mensagens**.
6. Entre no Krayin: o menu **WhatsApp** deve aparecer na barra lateral.
7. **Webhook no WAHA** (painel do WAHA → sessão → Webhooks):
   - **URL:** `https://seu-krayin.exemplo.com/admin/whatsapp/waha/webhook`
   - **Eventos:** `message.any`, `message.ack`, `message.edited`, `message.revoked`, `session.status`
   - **HMAC (chave):** o mesmo valor de `WAHA_HMAC_SECRET`
   - **Retries:** política `exponential`, atraso 2 s, 5 tentativas

   Salvar reinicia a sessão do WAHA por alguns segundos. É isso que faz o número aparecer no Krayin: ele
   só conhece um número depois de receber um evento `session.status`. Se o webhook antigo do n8n de teste
   ainda estiver lá, remova.
8. **Teste ponta a ponta**, com um número de teste:
   1. Mande uma mensagem de outro celular para o número do WAHA. Ela deve aparecer no Inbox em até 5 s.
   2. Responda pelo Inbox. Deve chegar no celular, com ✓ e depois ✓✓.
   3. Leia no celular: o ✓✓ fica azul.
   4. Edite e apague uma mensagem no celular: o Inbox mostra "editada" e "Mensagem apagada".

## 5. Como conferir que está saudável

No console do serviço do Krayin:

```bash
ps aux | grep "queue:work" | grep -v grep     # o worker está de pé
php artisan schedule:list | grep -i whatsapp  # limpeza de envios travados agendada
php artisan queue:failed                      # deve estar vazio
tail -n 50 storage/logs/laravel.log           # erros da aplicação
tail -n 20 storage/logs/scheduler.log         # saída do agendador
```

## 6. Como o envio funciona (e por que ele é assim)

- O envio vai para uma **fila**. O worker roda no mesmo container do Krayin e é reiniciado a cada hora.
- Mensagens do mesmo número saem com **1,2 s a 2 s de intervalo**, para reduzir o risco de bloqueio.
- A tentativa é **única**. Reenviar automaticamente poderia mandar a mesma mensagem duas vezes se a primeira
  tivesse chegado e a resposta se perdido. Se falhar, aparece "tentar de novo" na mensagem.
- Se o WAHA **recusar** o envio, a mensagem fica como falha, com o motivo. Se o WAHA **não responder** a tempo,
  ela fica "enviando" (pode ter saído). O eco do webhook a confirma, ou, sem confirmação em 5 minutos, ela vira falha.
- O Krayin tenta o **LID** do contato e, se falhar, o **telefone**.

**Para escalar depois:** separe o worker num serviço próprio (mesma imagem, `QUEUE_WORKER=false` no serviço web e o
comando `php artisan queue:work --sleep=3 --tries=1 --timeout=75` no serviço worker). Nesse caso troque
`CACHE_DRIVER` para `redis`, porque o controle de intervalo por número usa cache compartilhado.

## 7. Voltar atrás

- **Código:** volte o serviço para a branch anterior e faça o deploy.
- **Banco:** o mais seguro é **restaurar o backup** feito antes. As migrações têm `down()`
  (`php artisan migrate:rollback`), mas ele apaga as colunas novas e troca por vazio o conteúdo nulo das mensagens
  de mídia.

## 8. Segurança

- O endpoint do webhook é público, mas só aceita requisições **assinadas** (HMAC-SHA512 do corpo). Sem a chave certa,
  responde 401. Sem `WAHA_HMAC_SECRET` de 16+ caracteres, recusa tudo.
- Os anexos passam pelo Krayin, então o navegador **nunca vê** a chave do WAHA. Só tipos seguros abrem na tela;
  qualquer outro é baixado como arquivo.
- Hoje, quem tem a permissão **WhatsApp** vê **todas** as conversas, independentemente do dono do lead.
- Se a chave do WAHA vazar (print, chat, repositório), troque-a: `WAHA_API_KEY` no WAHA e no Krayin.

## 9. Problemas comuns

| Sintoma | Causa provável |
|---|---|
| Aparece o **instalador do Krayin** ("Bem-vindo à Instalação") | O Krayin não achou o arquivo `.env` e acha que não está instalado. **Não clique em Continuar**: o instalador recria as tabelas. No Easypanel, deixe **"Create env file"** ligado e não exclua `.env` no `.dockerignore`. Correção imediata, no console do serviço: `touch /var/www/html/storage/installed` |
| Webhook responde 401 | `WAHA_HMAC_SECRET` diferente do configurado no WAHA (confira espaços e aspas) ou com menos de 16 caracteres |
| O campo de resposta diz que o número está desconectado | O Krayin ainda não recebeu um `session.status`. Salve de novo o webhook no WAHA para reiniciar a sessão |
| Mensagens ficam em "enviando" e viram falha | O worker parou (veja `ps aux`) ou o WAHA está fora do ar. Confira `php artisan queue:failed` |
| Anexos não abrem (503) | `WAHA_API_URL` ou `WAHA_API_KEY` ausentes no Krayin |
| Horários errados | `APP_TIMEZONE` |
| Erro `no LID found` ao enviar | O WAHA não achou o contato. O Krayin já tenta o telefone em seguida; se falhar, a mensagem mostra o motivo |
| Nada acontece ao enviar | `QUEUE_CONNECTION` continua `sync`, ou o worker está desligado (`QUEUE_WORKER=false`) |


## Envio de imagens, documentos e áudios

Na Inbox, o clipe anexa um arquivo (até 16 MB) e o microfone grava uma mensagem de voz. O texto digitado vira a legenda.

| Tipo | Formatos | Como vai pelo WAHA |
|---|---|---|
| Imagem | jpg, png, webp, gif | `sendImage` (com legenda) |
| Documento | pdf, doc(x), xls(x), ppt(x), txt, csv, zip, rtf | `sendFile` (com legenda) |
| Áudio | ogg, mp3, m4a, aac, wav, webm (e gravação do navegador) | `sendVoice` com `convert` (sai como mensagem de voz) |
| Vídeo | mp4, 3gp, mov, webm | `sendVideo` com `convert` |

- O arquivo fica em `storage/app/whatsapp/outbound` até o WAHA devolver o eco da mensagem; depois a mensagem passa a apontar para o arquivo do WAHA e a cópia local é apagada.
- O limite de upload do PHP vem de `docker/uploads.ini` (20 MB).
- **Requer WAHA com envio de mídia.** Se o seu WAHA responder que `sendImage`/`sendFile`/`sendVoice` exigem a versão Plus, a mensagem fica "Falha no envio" com o motivo.
- Receber e ouvir áudio e ver imagens/documentos já funcionava: o Krayin busca o arquivo no WAHA e o mostra dentro da conversa.


## Respostas rápidas

Mensagens prontas para o atendimento. Quem tem a permissão **Gerenciar respostas rápidas** cria, edita e exclui em **WhatsApp > Respostas rápidas** (link no topo da Inbox).

- **Usar:** na conversa, digite `/` (ou clique em ⚡) e escolha com o mouse, as setas + Enter/Tab. `Esc` fecha a lista. O texto entra no campo para você revisar antes de enviar.
- **Atalho:** letras minúsculas, números, `-` ou `_` (até 30), único.
- **Variáveis:** `{{nome}}` (primeiro nome do contato), `{{nome_completo}}`, `{{telefone}}` e `{{atendente}}` (seu nome). Variável desconhecida fica como está; se o contato não tem nome, a variável some e a pontuação é ajustada.
- **Migração nova:** `2026_10_12_000001_create_whatsapp_quick_replies_table`. Rode `php artisan migrate --force` depois do deploy.
- **Permissões:** usar as respostas vem com o acesso à Inbox (`whatsapp`); o cadastro exige `whatsapp.quick-replies` em Configurações → Usuários → Perfis.


## Funil do lead na conversa

No painel da conversa, quando ela está vinculada a um lead, o bloco **Funil** mostra o funil do lead:

- **Etapa:** a lista traz as etapas do funil do próprio lead. Trocar muda a etapa do lead no Krayin, do mesmo jeito que arrastar no Kanban (mesmos eventos, `closed_at` e `stage_entered_at`). Em **Ganho** pede confirmação; em **Perdido** pede o motivo (opcional).
- **Etiquetas:** adiciona e remove as etiquetas (tags) que já existem no Krayin. Criar etiquetas novas continua sendo em Configurações.
- **Lista de conversas:** a etapa atual do lead aparece ao lado do nome.
- **Permissões:** ver o funil vem com o acesso à Inbox; mudar etapa e etiquetas exige **Gerenciar conversas**. Só leads que o usuário pode ver (equipe/hierarquia) aparecem.
- Sem migração nova.


## Criar lead pela conversa

Na conversa sem lead, o botão **Criar lead** (bloco *Lead*, ao lado de *Vincular a um lead*) abre o lead em um clique:

- **Funil e etapa:** funil padrão do Krayin, primeira etapa. Depois, mude a etapa no bloco **Funil**.
- **Origem:** `WhatsApp` (criada na primeira vez). **Tipo:** o primeiro tipo cadastrado. **Valor:** 0.
- **Responsável:** quem está atendendo a conversa (ou quem clicou, se ninguém assumiu).
- **Contato:** reaproveita a pessoa que já tem esse telefone (com ou sem o 9º dígito); se não houver, cria uma com o nome do WhatsApp (ou o número) e o telefone.
- **Sem duplicar:** se já existe um lead com esse número, ele é só vinculado à conversa. Se ele for de outra equipe, o Krayin avisa e não cria outro.
- **Permissão:** exige poder criar leads (`leads.create`) e **Gerenciar conversas**. Sem migração nova.


## Um WAHA para vários CRMs (`WAHA_SESSIONS`)

Quando o mesmo servidor WAHA atende várias instalações do Krayin (CRM principal, agência de viagens, Assertiva...),
cada uma diz quais sessões são suas:

| Variável | Padrão | O que faz |
|---|---|---|
| `WAHA_SESSIONS` | vazio | Nomes das sessões do WAHA desta instalação, separados por vírgula (ex.: `crm-principal,crm-suporte`). Vazio = todas as sessões do servidor (comportamento antigo). O nome é o da sessão no WAHA, com as mesmas maiúsculas/minúsculas. |

Com a lista preenchida:

- **Conexões** mostra e controla (QR, código de pareamento, iniciar/parar/reiniciar/desconectar) só as sessões da lista.
  Ação sobre outra sessão responde 404; o cliente do WAHA também recusa (403) qualquer chamada a uma sessão fora da lista.
- **Webhook:** eventos de sessões fora da lista são respondidos com 200 e ignorados (log de nível `debug`), para o WAHA
  não reenviar e as mensagens de um CRM não caírem no outro. A assinatura HMAC continua sendo conferida antes.
- **Inbox**, **Abrir WhatsApp do lead** (escolha do primeiro número conectado), tela de usuários (acesso por número) e
  endpoint de saúde consideram só as sessões permitidas. Números da API oficial (Cloud) não são afetados.
- Conversas antigas que já estejam no banco não são apagadas nem escondidas.

Sem migração. Depois de mudar a variável, faça o deploy (ou `php artisan config:clear` se usar cache de configuração).

## Central do WhatsApp (menu próprio)

`WHATSAPP_HUB=true` no ambiente (precisa implantar) liga a área com menu lateral próprio (Conversas, Respostas rápidas,
Modelos, Campanhas, Automações, Agente de IA e Conexões, conforme as permissões de cada pessoa) e o visual novo da Inbox:
contador em cada aba, nome do número em cada conversa, ordenação "Esperando há mais tempo", painel do contato que abre e
fecha e o bloco **Origem do lead**. Vazio ou `false`, as telas ficam como antes. Não há migration.

**Origem do lead** mostra `utm_source`, `utm_medium`, `utm_campaign`, `utm_content` e `utm_term`, lidos dos campos do lead
(achados pelo código ou nome) ou das linhas "UTM source: ..." da descrição. Quem veio de anúncio que abre direto o WhatsApp
não traz UTM: o painel usa o ID do anúncio para achar campanha, conjunto e anúncio nos dados sincronizados do Meta Ads.

## Origem: anúncio (click-to-WhatsApp) e lead automático

Quando a primeira mensagem de um contato vem de um anúncio do Meta que abre o WhatsApp, a conversa guarda a origem
(id do anúncio, link, tipo, título, texto e `ctwa_clid`), e o painel lateral da Inbox mostra o bloco **Origem: anúncio**
(título, texto, link e id). Só a primeira mensagem de anúncio é guardada; uma posterior não sobrescreve.
No WAHA/GOWS a origem vem em `contextInfo.externalAdReply` da mensagem; na API oficial, no objeto `referral`.

**Migração nova:** `2026_11_15_000001_add_ad_source_to_whatsapp_conversations` (colunas `ad_*` em `whatsapp_conversations`,
todas opcionais). Em **cada** CRM: `php artisan migrate --force` no console do serviço.

### Lead automático

**Tela de configuração (recomendado):** Configurações → Outras configurações → **Criação de leads pelo WhatsApp**
(permissões "Criação de leads pelo WhatsApp" para ver e "Alterar a criação de leads pelo WhatsApp" para salvar). Vale
para a instalação inteira (todos os números). Modos:

- **Manual** (padrão): nenhum lead é criado sozinho; a equipe usa **Criar lead** na Inbox (escolhendo funil e etapa)
  ou **Vincular a um lead**.
- **Só anúncios**: cria lead só para conversa que veio de anúncio click-to-WhatsApp.
- **Toda conversa nova**: todo contato novo que escrever vira lead.

Padrões da criação automática na tela: funil, etapa (tem que ser uma etapa aberta do funil), origem, etiquetas e
responsável — equivalem às variáveis abaixo.

**Precedência:** se a tela já foi salva (existe a linha em `whatsapp_lead_settings`), **ela manda** e as variáveis
`WHATSAPP_AUTO_LEAD*` não são mais lidas. Enquanto a tela nunca foi salva, valem as variáveis (comportamento antigo,
nada muda no deploy). `off` é aceito como sinônimo de `manual`. A leitura é feita a cada mensagem recebida com cache
de 60 s (limpo ao salvar a tela); se a tabela não existir ou a leitura falhar, usa as variáveis e segue.

**Migração nova:** `2026_11_23_000001_create_whatsapp_lead_settings_table`. Em **cada** CRM:
`php artisan migrate --force`.

**Criar lead na Inbox:** o botão abre um mini-formulário com **Funil** (pré-selecionado no funil padrão) e **Etapa**
(1ª etapa aberta do funil); só cria ao clicar em **Confirmar**. Exige a permissão `leads.create`; respeita a restrição de
funis do usuário. Se já existir lead para o número, ele é vinculado (o funil/etapa escolhidos não se aplicam).

Variáveis de ambiente (valor inicial, usado só enquanto a tela não foi salva):

| Variável | Padrão | O que faz |
|---|---|---|
| `WHATSAPP_AUTO_LEAD` | `off` | `off` = não cria nada. `ads` = cria lead só para conversa que veio de anúncio. `all` = todo contato novo que escrever vira lead. |
| `WHATSAPP_AUTO_LEAD_PIPELINE_ID` | vazio | Id do funil. Vazio (ou id inexistente) = funil padrão. |
| `WHATSAPP_AUTO_LEAD_STAGE_ID` | vazio | Id da etapa (tem que ser do funil acima). |
| `WHATSAPP_AUTO_LEAD_STAGE` | vazio | Nome da etapa no funil (ex.: `Novo Lead`; não diferencia maiúsculas). Útil porque o id muda de um CRM para outro. Se não achar, usa a 1ª etapa e registra um aviso no log. O id, quando preenchido e válido, tem prioridade. |
| `WHATSAPP_AUTO_LEAD_SOURCE` | vazio | Nome da origem do lead. Vazio = `WhatsApp Anúncio` quando veio de anúncio e `WhatsApp` nos demais. Criada se não existir. |
| `WHATSAPP_AUTO_LEAD_TAGS` | vazio | Etiquetas, separadas por vírgula (criadas se não existirem). Vazio = nenhuma. |
| `WHATSAPP_AUTO_LEAD_USER_ID` | vazio | Responsável quando ninguém assumiu a conversa. Vazio = sem responsável. |

Exemplo (todo número novo vira lead no funil padrão, etapa "Novo Lead"):

```
WHATSAPP_AUTO_LEAD=all
WHATSAPP_AUTO_LEAD_STAGE=Novo Lead
```

Como funciona:

- **Gatilho:** mensagem **recebida** do contato (nunca as enviadas por nós; grupos, status e listas de transmissão nunca
  viram conversa) numa conversa ainda sem lead. Vale para WAHA e para a API oficial.
- **Mesmas regras do botão Criar lead** (o código é compartilhado, `Support/ConversationLead`): pessoa encontrada pelo
  telefone (com ou sem o 9º dígito) ou criada com o nome do WhatsApp; se já existe lead para o número, ele é só vinculado;
  tipo = o primeiro cadastrado; valor 0; eventos `lead.create.before/after` (automações e webhooks da API disparam).
- **Título:** `<Nome do contato ou telefone> - WhatsApp (<título do anúncio>)`; sem anúncio, `<Nome> - WhatsApp`.
  A descrição traz os dados do anúncio (id, link, título, `ctwa_clid`).
- **Sem duplicar:** trava por número + nova checagem dentro da trava; webhook repetido não cria dois leads.
- **Nunca derruba o webhook:** se a criação falhar, a mensagem fica salva e o erro vai para o log
  (`WhatsApp: the automatic lead could not be created`).
- O padrão é `off`: nada muda em produção até a variável ser ligada em cada CRM.

## Aviso no WhatsApp da equipe (novo lead e nova mensagem)

Manda um aviso curto por WhatsApp para um número ou **grupo** da equipe quando:

- **`new_lead`:** um lead é criado **automaticamente** a partir de mensagem recebida (`WHATSAPP_AUTO_LEAD`);
- **`new_message`:** chega mensagem **recebida** numa conversa que **já tem lead** (a mensagem que acabou de criar o lead
  não gera o segundo aviso).

O aviso **sempre sai pelo WAHA** (`POST /api/sendText`), também no CRM que só usa a API oficial (Cloud): o grupo da
equipe não tem janela de 24 h. Tudo vem desligado.

| Variável | Padrão | O que faz |
|---|---|---|
| `WHATSAPP_NOTIFY_TO` | vazio | Destinos separados por vírgula. Só dígitos = número (sem `55` na frente, o `55` é colocado; vira `55…@c.us`). Com `@` = chatId usado como está (ex.: `120363…@g.us` para grupo). |
| `WHATSAPP_NOTIFY_SESSION` | vazio | Nome da sessão do WAHA que envia os avisos. Vazio (ou `WHATSAPP_NOTIFY_TO` vazio) = recurso desligado. |
| `WHATSAPP_NOTIFY_EVENTS` | vazio | `new_lead`, `new_message` ou os dois (vírgula). Vazio = não manda nada. |
| `WHATSAPP_NOTIFY_COOLDOWN_MINUTES` | `30` | No máximo 1 aviso de `new_message` por conversa nesse intervalo (`0` = sem limite). |
| `WHATSAPP_NOTIFY_WAHA_URL` / `WHATSAPP_NOTIFY_WAHA_API_KEY` | vazio | Opcionais: outro WAHA só para os avisos. Vazio = `WAHA_API_URL` / `WAHA_API_KEY`. No CRM só-Cloud, preencha um dos dois pares. |

Exemplo (grupo da equipe, os dois avisos):

```
WHATSAPP_NOTIFY_TO=120363000000000000@g.us
WHATSAPP_NOTIFY_SESSION=avisos
WHATSAPP_NOTIFY_EVENTS=new_lead,new_message
WHATSAPP_NOTIFY_COOLDOWN_MINUTES=30
```

Textos:

- `Novo lead no CRM: <nome> (+<telefone>) — origem: <título do anúncio ou "mensagem direta">. Abrir: <link>`
- `Nova mensagem de <nome> (+<telefone>): «<trecho de até 120 caracteres>». Responder: <link>`
  (mídia sem legenda aparece como `[imagem]`, `[áudio]`, `[vídeo]`, `[documento]`, `[figurinha]`...)
- O link é `APP_URL` + Inbox já aberta na conversa (`/admin/whatsapp/inbox?c=<id>`), então `APP_URL` tem de estar certo.

Como funciona:

- **Nunca atrasa nem derruba o webhook:** cada aviso (um por destino) vai para a **fila** (job `SendAgentNotification`,
  1 tentativa, timeout curto). Falha do WAHA só vira `warning` no log (`WhatsApp notice ...`). Requer o worker da fila
  rodando (o mesmo que já envia as mensagens da Inbox).
- **Nunca avisa** de mensagem enviada por nós (`fromMe`/eco), de grupo, status ou lista de transmissão (nem viram conversa).
- **A sessão de aviso não vira conversa nem lead:** com `WAHA_SESSIONS` preenchido, basta **não** colocá-la na lista;
  com `WAHA_SESSIONS` vazio, os eventos da sessão `WHATSAPP_NOTIFY_SESSION` são ignorados de propósito.
- A sessão de aviso precisa estar conectada (WORKING) no WAHA; não precisa existir na tela de Conexões do CRM.

Sem migração. Depois de mudar as variáveis, faça o deploy (ou `php artisan config:clear` se usar cache de configuração).

## Filtrar conversas por etapa e etiqueta

Abaixo da busca da lista, dois seletores filtram pelo lead da conversa:

- **Etapa:** uma etapa do funil, ou **Sem lead** para as conversas que ainda não viraram lead. Com mais de um funil, a etapa aparece como `Funil · Etapa`.
- **Etiqueta:** as tags do Krayin.
- Os dois combinam entre si e com as abas (Fila, Minhas, Todas, Fechadas), a busca, "Não lidas" e o número.
- Sem migração nova.


## "Digitando…" e contagem de não lidas na aba

- **Aba do navegador:** o título mostra `(3) WhatsApp Inbox` com o número de conversas abertas, não lidas, que estão na fila ou são suas. Em aba de fundo a lista é atualizada a cada ~15 s.
- **Digitando… / gravando áudio…:** aparece no cabeçalho da conversa aberta e no lugar da prévia na lista. Some sozinho em ~12 s sem novo sinal do WhatsApp.
- **Requer o evento no webhook do WAHA:** na sessão, em Webhooks, marque também **`presence.update`** (além de `message.any`, `message.ack`, `message.edited`, `message.revoked` e `session.status`) e salve.
- Ao abrir uma conversa, o Krayin pede ao WAHA para acompanhar a presença daquele chat (`POST /api/{sessão}/presence/{chat}/subscribe`, no máximo 1x a cada 10 min por chat). O contato só aparece como "digitando" se o WhatsApp dele compartilha essa informação.
- Sem migração nova.


## O cliente vê "digitando…"

Enquanto o atendente escreve na Inbox, o WhatsApp do cliente mostra "digitando…" (e "gravando áudio…" na gravação de voz).

- Avisa uma vez a cada ~5 s enquanto se digita e limpa depois de 4 s sem digitar, ao enviar, ao trocar de conversa ou sair da página.
- Não avisa ao digitar um atalho de resposta rápida (`/...`) nem ao restaurar um rascunho.
- **Desligar:** `WHATSAPP_SEND_TYPING=false` no ambiente do krayin (precisa implantar).
- Usa `POST /api/{sessão}/presence` do WAHA (`typing`, `recording`, `paused`). Sem migração nova.


## Botão WhatsApp do lead abre a Inbox

Em quem tem a permissão **Enviar mensagens** (`whatsapp.send`), os atalhos de WhatsApp do lead levam para a conversa dele na Inbox, em vez do `wa.me`:

- o botão verde **WhatsApp** da página do lead;
- o ícone ao lado de cada telefone do contato;
- o ícone no card do Kanban.

Quem não tem a permissão continua indo para o `wa.me`.

`GET /admin/whatsapp/inbox/open-lead/{lead}` decide o destino:

1. já existe conversa ligada ao lead: abre ela;
2. existe conversa com o mesmo telefone ainda sem lead: liga ao lead e abre;
3. nunca conversaram: cria a conversa no primeiro número conectado (`WORKING`), atribuída a quem clicou, e abre pronta para escrever.

O telefone é o primeiro do contato, só dígitos, com `55` quando faltar. Lead sem telefone responde 422. A Inbox abre com a conversa selecionada (`?c=ID`), mesmo que ela esteja em outra aba (Fila/Minhas/Todas/Fechadas).


## Agendar mensagem

No composer, o relógio 🕒 (ao lado de Enviar, quando há texto ou anexo) agenda a mensagem para uma data e hora, em vez de enviar já.

- **Escolher:** campo de data e hora (fuso do CRM, `APP_TIMEZONE`) ou os atalhos "Amanhã 9h" e "Em 1 hora". Mínimo 1 minuto à frente, máximo 1 ano.
- **Na conversa:** a mensagem fica ao final, tracejada, com "Agendada para dd/mm hh:mm", **Mudar horário** e **Cancelar agendamento**. Na lista de conversas aparece 🕒 N.
- **Envio:** o agendador (`whatsapp:send-scheduled`, a cada minuto, via `schedule:run` do cron do container) libera as vencidas e elas seguem o fluxo normal (fila, intervalo entre mensagens, ✓ e ✓✓).
- **Número desconectado:** a mensagem espera; passados 30 min do horário sem o número voltar, vira "Falha no envio" (com **tentar de novo**).
- Não altera a conversa (última mensagem, status) até ser enviada. Funciona com texto, imagem, documento, áudio e vídeo.
- **Atenção a anexos:** o arquivo fica em `storage/app/whatsapp/outbound` até o envio. Um deploy entre o agendamento e a hora apaga o arquivo e a mensagem falha com aviso; para texto não há esse risco.
- **Migração nova:** `2026_10_13_000001_add_scheduled_at_to_whatsapp_messages`. Rode `php artisan migrate --force` depois do deploy. Sem ela a Inbox dá erro ao abrir uma conversa.
- **Permissões:** quem pode enviar mensagens (`whatsapp.send`) agenda, muda o horário e cancela.


### Agendar pelo painel lateral

No painel direito da conversa, o bloco **Agendamentos** (🕒) lista as mensagens agendadas dela e permite preparar uma nova sem usar o composer:

1. **Novo agendamento**.
2. **Título** (opcional, só para você se organizar, ex.: "Lembrete da consulta"), **data e hora** (ou "Amanhã 9h" / "Em 1 hora") e **mensagem**.
3. **Inserir resposta rápida...** preenche o texto já com `{{nome}}` e `{{atendente}}` resolvidos.
4. **Salvar agendamento**. Cada item tem **Editar** (título, horário e texto) e **Cancelar agendamento**.

- O título também aparece em negrito na mensagem agendada, no fim da conversa, e pode ser dado pelo relógio do composer.
- O painel agenda **texto**; para agendar com arquivo, use o relógio do composer. Um agendamento com arquivo pode ter horário, título e legenda editados no painel.
- **Migração nova:** `2026_10_13_000002_add_scheduled_title_to_whatsapp_messages`. Rode `php artisan migrate --force` depois do deploy.

## API oficial do WhatsApp (Meta Cloud API) — Fase 1

Segundo canal, em paralelo ao WAHA. Cada número oficial é uma "sessão" com canal `cloud`
(o ID do número da Meta é o `external_id`; o token fica criptografado no banco).
A conexão manual (ID + token) continua disponível; a conexão pela janela da Meta e a
coexistência estão na Fase 2, mais abaixo.

### Variáveis de ambiente (serviço `krayin`)

| Variável | Para quê |
| --- | --- |
| `WHATSAPP_CLOUD_APP_SECRET` | "Chave secreta do app" da Meta; valida a assinatura `X-Hub-Signature-256` dos webhooks |
| `WHATSAPP_CLOUD_VERIFY_TOKEN` | texto qualquer (≥ 16 caracteres) que você inventa; a Meta o devolve ao verificar o webhook |
| `WHATSAPP_CLOUD_GRAPH_VERSION` | opcional, padrão `v23.0` |

Depois de publicar: `php artisan migrate --force` (cria `template_payload` em `whatsapp_messages`).

### Passo a passo na Meta

1. App do tipo Business com o produto **WhatsApp**; adicione o número novo em *API Setup*.
2. Em *WhatsApp → Configuration*: Callback URL = a URL exibida na tela **Conexões** do Krayin
   (`/admin/whatsapp/cloud/webhook`), Verify token = o valor de `WHATSAPP_CLOUD_VERIFY_TOKEN`;
   assine o campo **messages**.
3. Crie um usuário do sistema (Business Settings → System users) com permissões
   `whatsapp_business_messaging` e `whatsapp_business_management` e gere um token **permanente**.
4. Em **Conexões → WhatsApp oficial**, informe ID do número, ID da conta (WABA) e o token.

### Comportamento

- **Janela de 24 h:** texto livre, mídia e áudio só dentro de 24 h da última mensagem do cliente.
  Fora dela o campo de texto é bloqueado e o botão **Enviar modelo** abre os modelos APROVADOS.
- **Modelos:** listados da própria conta (cache de 5 min). Suportados: corpo com variáveis `{{n}}`,
  cabeçalho de texto sem variável e botões sem variável de URL. Os demais aparecem como não suportados
  (a criação de modelos pelo CRM está na Fase 2, abaixo).
- **Status:** ✓ enviado, ✓✓ entregue, lido e falha (com o motivo) via webhook `statuses`.
- **Mídia recebida** é servida por proxy (token nunca vai ao navegador). **Mídia enviada:** imagem
  JPEG/PNG, vídeo MP4/3GP, áudio AAC/AMR/MP3/MP4/OGG-Opus e documentos; WebM/WebP/WAV são recusados.
- Agendamentos para número oficial são reavaliados contra a janela no momento do envio.
- A API oficial não devolve eco de mensagens enviadas pela própria API (só status) e não tem "digitando…".

### Fase 2 — Embedded Signup (cada cliente conecta o próprio número), coexistência e modelos

Em **Conexões → WhatsApp oficial** há o botão **Conectar com WhatsApp (API oficial)**. Ele abre
a janela oficial da Meta (Facebook JS SDK, Embedded Signup v4); o cliente entra com o Facebook,
escolhe a empresa e o número e o CRM faz o resto, sem copiar ID nem token:

1. o navegador recebe um `code` de uso único (`FB.login` com `config_id`, `response_type: 'code'`)
   e os IDs da conta e do número (evento `message` do tipo `WA_EMBEDDED_SIGNUP`);
2. `POST /admin/whatsapp/inbox/connections/cloud/embedded` troca o `code` pelo token
   (`/oauth/access_token`), confere o número, grava o token **criptografado** em
   `whatsapp_sessions.credentials` (nunca volta ao navegador nem vai para log);
3. assina o app na conta (`POST /{waba_id}/subscribed_apps`) pedindo que os webhooks **dessa
   conta** venham para a URL **desta instalação** (`override_callback_uri` + `verify_token`) —
   é o que permite um único app da Meta atender várias instalações. Se a Meta recusar o
   override, assina sem ele (vale a URL salva no app);
4. se o número **não** é de coexistência e ainda não está na Cloud API, registra-o
   (`POST /{phone_number_id}/register`) com o PIN informado ou um PIN gerado (guardado criptografado).
   Número em coexistência não é registrado (continua ativo no app do celular).

**Coexistência** (opção marcada por padrão): o número continua no aplicativo WhatsApp Business
do celular e também funciona pela API. O que for enviado pelo celular chega pelo webhook
`smb_message_echoes` e aparece na conversa como mensagem enviada. Os webhooks `history` e
`smb_app_state_sync` (histórico e contatos do app) são aceitos e apenas contados no log — o
histórico **não** é importado nesta versão.

**Desconectar** cancela a assinatura do app na conta (`DELETE /{waba_id}/subscribed_apps`, a não
ser que outro número conectado use a mesma conta) e apaga o token; as conversas ficam.

**Modelos de mensagem** (link na Inbox e em Conexões; permissão "Criar e ver modelos de
mensagem"): lista os modelos da conta com o status da análise (Aprovado / Em análise / Rejeitado)
e cria modelos novos (`POST /{waba_id}/message_templates`: nome, categoria Utilidade/Marketing,
idioma, cabeçalho e rodapé opcionais, corpo com `{{1}}`, `{{2}}`… e um exemplo de cada variável).
O envio continua na Inbox, botão **Enviar modelo**.

**Variáveis com significado no CRM** (2026-11-22): em Modelos de mensagem, cada `{{n}}` pode ser ligado a uma
origem: primeiro nome / nome do contato, responsável (profissional), nome da clínica (`APP_NAME`),
data/hora/local do agendamento, título do lead, campo personalizado do lead (`custom:<código>`) ou texto
fixo (`text:...`). O mapa fica só no CRM (tabela `whatsapp_template_variables`, chave nome+idioma), então vale
também para modelos já aprovados (botão "Definir variáveis" no card). A Inbox pré-preenche o **Enviar modelo**
com os valores do lead da conversa (editáveis) e os lembretes da Agenda usam o mesmo mapa (o mapa do modelo
vence a lista de variáveis da configuração do lembrete). Resolvedor: `Support/TemplateVariables.php`.
**Tem migration nova** → rodar `php artisan migrate --force` no console após o deploy.

**Editar e excluir modelos** (2026-11-22): botões em cada card de Modelos de mensagem. Excluir usa
`DELETE /{waba_id}/message_templates?name=&hsm_id=` (só aquele idioma; nome bloqueado 30 dias na Meta se já foi
aprovado; recusado se os lembretes de consulta usam o modelo). Editar usa `POST /{template_id}` com só o texto
**ou** só a categoria (a Meta não aceita os dois juntos); devolve botões e cabeçalho de mídia sem mudança; vale só
para APPROVED/REJECTED/PAUSED, com limite da Meta de 1 edição/24 h e 10/30 dias. Mesma permissão de "Criar e ver
modelos de mensagem". Sem migration nova.

#### Variáveis de ambiente novas (serviço `krayin`)

| Variável | Para quê |
| --- | --- |
| `META_APP_ID` | ID do app da Meta (público; usado pelo SDK do Facebook) |
| `META_ES_CONFIG_ID` | ID da configuração do Embedded Signup (Login do Facebook para Empresas → Configurações) |
| `WHATSAPP_CLOUD_APP_SECRET` | a mesma chave secreta do app já usada no webhook; também troca o `code` pelo token |
| `META_APP_SECRET` | só quando o app acima **não é** o do `WHATSAPP_CLOUD_APP_SECRET`: a chave secreta dele. Dispensável se `META_ADS_APP_ID` é o mesmo `META_APP_ID` (vale a `META_ADS_APP_SECRET`). O webhook aceita as duas assinaturas; **não troque** a chave antiga |
| `META_ES_COEXISTENCE` | opcional, padrão `true`: a opção de coexistência já vem marcada |
| `WHATSAPP_CLOUD_WEBHOOK_OVERRIDE` | opcional, padrão `true`: pedir à Meta o webhook por conta apontando para esta instalação |

Esta fase **não tem migration nova** (o token e os IDs ficam na coluna criptografada
`credentials`, que já existia). Mesmo assim, como o Easypanel não roda migrations sozinho,
rode `php artisan migrate --force` no console do serviço depois de publicar, para garantir que
as migrations das fases anteriores estão aplicadas. Depois de trocar variáveis, reimplante.

#### No painel da Meta (developers.facebook.com → app)

1. **Login do Facebook para Empresas → Configurações**: ligar "Login com o SDK do JavaScript";
   em "Domínios permitidos para o SDK do JavaScript" e em "URIs de redirecionamento OAuth válidos"
   colocar o endereço **https** de cada instalação (ex.: `https://crm.telwaymarketing.com.br/`).
2. **Configurações → Básico → Domínios do app**: o mesmo domínio.
3. **Login do Facebook para Empresas → Configurações (Configurations)**: criar uma configuração
   com a variação "WhatsApp Embedded Signup", token do tipo "System-user access token" e as
   permissões `whatsapp_business_management` e `whatsapp_business_messaging`. O ID dela é o
   `META_ES_CONFIG_ID`.
4. **WhatsApp → Configuração → Webhook**: Callback URL de uma instalação
   (`/admin/whatsapp/cloud/webhook`), Verify token = `WHATSAPP_CLOUD_VERIFY_TOKEN` (use o mesmo
   valor em todas as instalações que compartilham o app); assinar os campos `messages`,
   `message_template_status_update` e, para coexistência, `smb_message_echoes`, `history` e
   `smb_app_state_sync`.
5. Enquanto o app não passa na Análise, só administradores/desenvolvedores/testadores do app
   conseguem concluir a janela de conexão.

### Áudio gravado no navegador (API oficial)

A Meta não aceita WebM, que é o que o Chrome grava. Por isso, ao enviar uma gravação (ou um
áudio em formato recusado) por um número oficial, o servidor converte com `ffmpeg` para
OGG/Opus mono e envia como mensagem de voz. O `ffmpeg` vem na imagem Docker; se estiver em outro
caminho, defina `WHATSAPP_FFMPEG_BINARY`. Sem `ffmpeg`, o microfone fica escondido nas conversas
oficiais e o envio de gravações é recusado com aviso. Arquivos de áudio já aceitos (MP3, M4A, AAC,
OGG, AMR) anexados manualmente seguem como arquivo de áudio, sem conversão.

### Lembretes de consulta com modelo (API oficial)

- **Agendar um modelo:** em *Enviar modelo*, marque "Agendar o envio deste modelo", escolha data/hora
  (e um título opcional). Aparece em "Agendamentos" no painel lateral; ali só dá para mudar data e título
  (o texto fica como foi preenchido). O envio acontece mesmo com a janela de 24h fechada.
- **Respostas de botões → funil:** em *Conexões → Respostas de botões*, cadastre o texto do botão
  (ex.: "Confirmar") e a etapa e/ou etiqueta a aplicar. Quando o cliente toca no botão, o lead da
  conversa é movido/etiquetado. Só vale para toque em botão (não para texto digitado igual) e a etapa
  precisa ser do funil do lead. A conversa precisa estar vinculada a um lead.
- Depois do deploy: `php artisan migrate --force` (cria `whatsapp_button_rules`).

### Lembretes automáticos de consulta

Em *Conexões → Lembretes de consulta* escolha: a etapa que dispara (ex.: "Consulta agendada"), as
etapas em que os lembretes continuam valendo (ex.: "Consulta confirmada"), o tipo de atividade que marca
a consulta (padrão: Reunião), o modelo aprovado, o valor de cada variável e os horários (24h, 2h…).

- A cada minuto, `whatsapp:sync-reminders` agenda, move e cancela lembretes (mensagens agendadas do
  tipo modelo, aparecem em *Agendamentos* e podem ser canceladas à mão; um lembrete cancelado à mão
  não é recriado).
- Só considera atividades futuras, não concluídas, de leads na etapa. Lembrete cujo horário já passou
  é pulado (nunca enviado atrasado). Se a atividade muda de horário, os lembretes pendentes acompanham;
  se for concluída/excluída ou o lead sair das etapas que mantêm lembretes, os pendentes são cancelados.
- Usa a conversa do lead no número oficial; se não houver, vincula uma conversa existente com o telefone
  do lead ou cria uma (um modelo pode abrir conversa). Lead sem telefone é ignorado.
- Depois do deploy: `php artisan migrate --force` (cria `whatsapp_reminder_settings` e `whatsapp_reminders`).

### Painel de super admin: endpoint de saúde

Defina `WHATSAPP_CONTROL_KEY` (24+ caracteres, aleatória, única por instalação) e o painel passa a ler
`GET /admin/whatsapp/control/health` com o cabeçalho `X-Control-Key`. A resposta traz versão do módulo,
última execução do agendador, números conectados (status/qualidade) e contadores do mês (mensagens
recebidas, enviadas, modelos, falhas em 24h, agendadas, usuários e leads). Nenhum dado de cliente final.
Sem a variável, a rota responde 404. Opcional: `APP_VERSION` aparece como `app_version`.

### Instalar o Krayin para um novo cliente

Um projeto/serviço novo no Easypanel, banco MySQL próprio, `APP_KEY` fixo e volume em
`/var/www/html/storage/app`. Depois do deploy, **no console do app**:
`cd /var/www/html && php artisan krayin-crm:install` (nunca pela tela do navegador, que roda
`migrate:fresh`). O aviso "APP_KEY is already present" é esperado. O `docker-entrypoint.sh` cria um
`.env` vazio quando não existe, para o Krayin reconhecer a instalação a cada deploy.

### Menu lateral do admin (Krayin): fixo e recolhível

O menu abre fixo por padrão e tem um botão na base para recolher (só ícones, com o nome ao passar o
mouse). Quando aberto, o conteúdo ganha recuo e nada fica escondido; a escolha fica salva no navegador
(`localStorage` → `krayin.sidebar`). Arquivos: `packages/Webkul/Admin/src/Resources/views/components/layouts/index.blade.php`,
`.../layouts/sidebar/desktop/index.blade.php` e `.../assets/js/app.js`.

**Importante:** o tema do admin é compilado e o resultado é versionado em `public/admin/build` (o
Dockerfile NÃO compila o tema). Depois de mexer em JS/CSS/classes do admin:
`cd packages/Webkul/Admin && npm install && npm run build` e commitar `public/admin/build`.
Ao atualizar o Krayin oficial, reaplique esses 3 arquivos.

### Funcionalidades desligadas por instalação (`config/crm.php`)

Para clientes de prestação de serviços, o Krayin sai com estes recursos desligados: **Cotações, E-mail,
Ajuda e recursos, Almoxarifados (estoque), Eventos e Campanhas de marketing, Modelos de e-mail, Tipos de lead, Formulários Web, Grupos e Fluxos de Trabalho**. Em Configurações ficam: Usuários, Funções, Funis, Origens, Campos Personalizados (antes "Atributos"), Webhooks, Importar e Exportar, Tags e Configuração.
Os itens somem do menu, da busca rápida, do botão "+", do Início e das colunas de Serviços, valem
para o administrador também e as páginas respondem 404. "Produtos" aparece como **Serviços** em
português. Para mudar numa instalação, defina `CRM_DISABLED_FEATURES` (chaves do ACL separadas por vírgula; vazio =
tudo ligado). Mapa de rotas por funcionalidade em `config/crm.php` → `feature_routes`.

### Velocidade

A imagem liga o OPcache (`docker/opcache.ini`). Para medir em produção, antes e depois do deploy:
`for i in 1 2 3 4 5; do curl -s -o /dev/null -w "%{time_total}\n" https://SEU-ENDERECO/admin/login; done`
(ignore a primeira). `route:cache` não funciona neste projeto; `config:cache`/`view:cache` ficaram de fora
até haver medição que justifique.

### Agenda

Item **Agenda** no menu (`/admin/agenda`): as consultas (atividades do tipo **Reunião**) da semana ou do dia,
com paciente, serviço, profissional e a etapa do funil do lead (cada etapa tem uma cor). Filtro por
profissional, "mostrar concluídas" e a lista de **hoje** ao lado. Clicar num horário vazio abre "Nova consulta"
(busca o lead, profissional, duração); o conflito de horário do **mesmo profissional** avisa e permite
"agendar mesmo assim". Clicar numa consulta mostra o detalhe, com atalhos para a oportunidade, a conversa do
WhatsApp, a edição da atividade e "marcar como concluída".

- Permissões (Funções): `agenda` (ver) e `agenda.create` (marcar e concluir).
- Criar pela Agenda grava a atividade e a liga ao lead exatamente como o resto do Krayin, então os
  **lembretes automáticos** já a enxergam.
- Não precisa recompilar o tema (tela própria do módulo).

**Vocabulário e distribuição (por instalação):** em **Configurações → Outras Configurações → Agenda**
(`/admin/settings/agenda`) cada cliente define como chama o compromisso ("Consulta", "Call de demonstração",
"Reunião"…, singular, plural e gênero), quem atende ("Profissional", "Vendedor"…), a duração padrão, o horário
do dia da agenda e **quem fica responsável**: escolher na hora, **rodízio** entre pessoas escolhidas, ou **quem tem
menos compromissos no dia** (quem já tem algo no mesmo horário é pulado). Há modelos prontos (saúde, demonstração,
reunião, neutro). O padrão de uma instalação nova é neutro ("Agendamento" / "Responsável").

Ao marcar, o formato é **Online** (link) ou **Presencial** (endereço); vai para o campo `location` da atividade, aparece
no detalhe e pode entrar nos lembretes pela variável **"Link ou local do agendamento"**. "Compareceu?"/no-show é só
uma etapa do funil.

## Novo negócio em card (Oportunidades)

Em **Oportunidades**, "Adicionar Negócio" (cabeçalho, "+" de cada coluna e botão da coluna vazia) abre um **card na própria
tela** em vez de outra aba. Ele mostra a etapa (já escolhida quando o clique veio de uma coluna), a pessoa de contato e os
campos marcados como **adição rápida** nos Campos Personalizados de Negócios. Ao salvar, o kanban atualiza sem recarregar.
A tela completa (`/admin/leads/create`) continua existindo.

- **E-mail deixou de ser obrigatório** (formulário e atributo `persons.emails`).
- A migration `2026_10_18_000001_adjust_lead_form_attributes` ajusta o atributo e marca valor, origem e responsável como
  adição rápida. Rodar `php artisan migrate --force` em cada instalação (`krayin` e `financerize-crm`).
- Não precisa recompilar o tema.

### Botão "Agendar" no card do lead e "Retomar contato"

No card do lead (ao lado de WhatsApp, Nota e Atividade) há o botão **Agendar** (permissão `agenda.create`). Ele abre o
**mesmo card da Agenda**, já com o lead escolhido, com duas opções:

- **Compromisso** (consulta, call, reunião… conforme o vocabulário): responsável (manual, rodízio ou menos ocupado),
  duração, Online/Presencial, aviso de conflito. Vira atividade **Reunião**: aparece na Agenda e entra nos lembretes.
- **Retomar contato**: o lead pediu para falar numa data específica. Pede só data/hora (padrão: amanhã 9h), quem vai
  retomar e o que ficou combinado. Vira uma atividade **Ligação** marcada com `additional.kind = followup`: aparece na
  Agenda (borda tracejada e etiqueta "Retorno"), nas atividades do lead e em Atividades. **Não** gera lembrete nem envia
  mensagem ao lead (os lembretes automáticos ignoram retornos). Na Agenda, o filtro **Mostrar retornos** liga/desliga.

Ligações e almoços comuns (botão Atividade) continuam fora da Agenda. Não precisa de migration nem de recompilar o tema.

### Card do lead: layout e data de criação

- O painel da direita (funil + abas) encolhe com a tela: sem rolagem lateral. A barra de etapas **quebra em duas linhas**
  quando o funil não cabe em uma.
- Abaixo do título do negócio aparece **"Criado em dd/mm/aaaa às HH:MM"** (fuso `APP_TIMEZONE`). É a coluna `leads.created_at`,
  o início do ciclo de fechamento; o fim é `leads.closed_at` (preenchida pelo Krayin ao marcar Ganho/Perdido).
  Ciclo = `closed_at − created_at`.
- Recompilar o tema (`cd packages/Webkul/Admin && npm run build`) ao mexer em classes de estilo; o build vai versionado.

### Dashboard: ciclo de vendas

Card **Ciclo de vendas** no Início, abaixo do gráfico de negócios, com botão no canto: **Até o fechamento** / **Até o agendamento**
(a escolha fica lembrada no navegador). Respeita o filtro de datas do dashboard e as permissões (só leads visíveis ao usuário).

- **Fechamento:** negócios **ganhos** com `closed_at` no período; ciclo = `closed_at − created_at`.
- **Agendamento:** negócios cuja **primeira atividade do tipo Reunião** foi criada no período; ciclo = criação dessa reunião
  − `created_at` do lead. Retornos ("Retomar contato") e ligações não contam.
- Mostra **média**, **mediana** e quantidade, e barras por dia (≤ 14 dias), semana (≤ 120) ou mês, pelo dia em que o ciclo terminou.
- Código: `Admin/Helpers/Reporting/SalesCycle.php` (`type=sales-cycle&mode=closing|scheduling` em `admin.dashboard.stats`).
- Leads importados têm `created_at` = data da importação e distorcem o ciclo; ainda não há data de corte.
- Não precisa de migration; o tema foi recompilado.

### Erros do servidor em português

`lang/pt_BR/` (raiz do projeto: `validation.php`, `auth.php`, `passwords.php`, `pagination.php`) traduz as mensagens de validação
do Laravel ("O campo título é obrigatório."). Os nomes dos campos ficam em `attributes` de `validation.php`: um campo novo que
apareça em inglês ou com o código cru ganha o nome ali. Não precisa de migration nem de recompilar o tema.

### API REST e webhooks

Chaves de API, endpoints (`/api/v1`) e webhooks de saída: ver [API.md](API.md). Código em `src/Api/`; tela em
Configurações → Integração (API). Roda `php artisan migrate --force` (tabelas `api_keys` e `api_webhooks`). Sem rebuild do tema.
O agendamento por API usa o mesmo serviço da Agenda (`Support/AppointmentBooking`).

### Anúncios (Meta Ads x leads)

Item **Anúncios** no menu (permissão `ads`): investimento do Meta por campanha, conjunto ou anúncio, cruzado com os leads
do CRM pelos UTMs. Os campos de UTM são detectados pelo nome ou código ("UTM Campaign", `utm_medium`...). O gasto fica em
`ad_insights_daily` e chega de duas formas: o próprio CRM busca na Meta (abaixo) ou uma automação envia por
`POST /api/v1/ads/insights` (ver [API.md](API.md)). Rodar `php artisan migrate --force`. Sem rebuild do tema.

#### Conta de anúncios (o CRM busca direto na Meta)

**Anúncios → Conta de anúncios** (permissão "Gerenciar a conta de anúncios (Meta)"). O botão **Conectar com Facebook**
abre a janela da Meta, onde a pessoa escolhe o portfólio de negócios e as contas de anúncios; de volta ao CRM, marca quais
acompanhar. O token é obtido pelo servidor, fica cifrado com o `APP_KEY` e não passa pelo navegador.

Para o botão aparecer, a instalação precisa de:

| Variável | Para quê |
| --- | --- |
| `META_ADS_CONFIG_ID` | ID da configuração do Login do Facebook para Empresas criada para anúncios |
| `META_APP_ID` e `WHATSAPP_CLOUD_APP_SECRET` | quando os anúncios usam o mesmo app do WhatsApp |
| `META_ADS_APP_ID` e `META_ADS_APP_SECRET` | quando os anúncios usam outro app; as duas vão juntas |

Se o WhatsApp oficial da instalação é de outro app, **não troque** o `WHATSAPP_CLOUD_APP_SECRET`: ele valida os webhooks
das mensagens. Use o par `META_ADS_*`.

No painel da Meta: adicionar ao app o caso de uso de desempenho de anúncios (API de Marketing); em **Login do Facebook
para Empresas → Configurações**, criar uma configuração com token do tipo "System-user access token" (sem expiração),
ativo **contas de anúncios** e permissão `ads_read`; e liberar o domínio HTTPS da instalação no login com o SDK do
JavaScript. Depois de trocar variáveis, reimplante.

Sem essas variáveis, a tela oferece a conexão manual: número da conta e um token com `ads_read`, conferido antes de salvar.

- `ads:sync-meta` roda pelo agendador a cada minuto, em segundo plano (fora da fila do WhatsApp). Cada conta ativa é
  sincronizada a cada 2 horas (3 dias para trás); "Sincronizar agora" e "Carregar 180 dias" são atendidos em até 1 minuto.
  A leitura é feita em fatias de 7 dias. No console: `php artisan ads:sync-meta --days=30`.
- **Funil:** "pelo objetivo do conjunto" usa a conversão personalizada, senão compra no pixel, lead no pixel ou formulário
  nativo; "só por conversão personalizada" deixa os demais sem funil.
- **Conviver com o n8n:** os dois gravam as mesmas linhas (conta, dia, anúncio, plataforma), então não somam em dobro.
  Com regras de funil diferentes, o último a gravar vence; desligue o fluxo depois de conferir os números.
- **Limites da Meta:** com o acesso padrão de `ads_read`, só quem tem função no app conclui o login. Para contas de
  clientes é preciso acesso avançado (Análise do app).

### Importação de outros sistemas (Trello etc.)

A API tem o necessário para migrar dados: `POST /pipelines`, `/tags`, `/sources`, `/attributes` (cria funil, etiquetas, origens
e campos personalizados, sem duplicar) e, em `POST /leads`, `external`, datas originais, `lost_reason`, `person.organization`
e `silent`. Ver [API.md](API.md). O script do Trello fica fora do repositório (pasta `trello-import/` do projeto).
