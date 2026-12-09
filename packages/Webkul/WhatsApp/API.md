# API REST do CRM (v1) e webhooks

Base: `https://<seu-crm>/api/v1`. Autenticação por **chave de API** (Configurações → Outras configurações →
**Integração (API)**): cabeçalho `Authorization: Bearer kcrm_…` (ou `X-Api-Key`). Chaves **somente leitura** só fazem `GET`;
as de **leitura e escrita** também criam e alteram. Limite: 120 requisições por minuto. Respostas em JSON
(`{"data": …, "meta": …}`); erros em `{"error": "codigo", "message": "texto"}` (401 sem chave, 403 sem permissão,
404, 409 conflito de horário, 422 dados inválidos).

## Leitura
| Endpoint | O que devolve |
| --- | --- |
| `GET /ping` | confere a chave; nome, versão e fuso da instalação |
| `GET /pipelines` | funis com etapas (`id`, `name`, `code`: `won`/`lost` marcam fechamento) |
| `GET /attributes?entity=leads\|persons` | campos (inclusive os do sistema) com `code`, `name`, `type`: os códigos aceitos em `custom` |
| `GET /users` · `/sources` · `/tags` | responsáveis ativos, origens e etiquetas |
| `GET /leads` | lista paginada. Filtros: `q`, `pipeline_id`, `stage_id`, `status` (open/won/lost), `source_id`, `user_id`, `email`, `phone`, `created_from/to`, `closed_from/to`, `updated_since`, `per_page` (≤100), `page` |
| `GET /leads/{id}` | negócio completo + últimas atividades |
| `GET /appointments?start=&end=` | compromissos e retornos (`kind=appointment\|followup\|all`, `user_id`, `lead_id`, `include_done`; até 93 dias) |
| `GET /reports/sales-cycle?mode=closing\|scheduling&start=&end=` | média, mediana, total e série do ciclo de vendas (mesmos números do dashboard) |
| `GET /reports/leads-summary?start=&end=&pipeline_id=` | criados, ganhos (com valor), perdidos, abertos, por etapa e por origem |

## Escrita (chave com permissão de escrita)
| Endpoint | Corpo |
| --- | --- |
| `POST /leads` | `title` (obrig.), `value`, `description`, `pipeline_id`/`stage_id`, `source_id`, `type_id`, `user_id`, `expected_close_date`, `custom` (campos personalizados por código), e a pessoa: `person_id` **ou** `person: {name, email, phone, organization}` (`organization` cria ou reaproveita a empresa). A pessoa é **reaproveitada** se o e-mail ou telefone já existir (`person_existed`). `on_duplicate: "return"` devolve o negócio aberto da pessoa em vez de criar outro (`created: false`). `tags`: lista de ids de etiquetas (`GET /tags`), ex. `[2]`; também são **adicionadas** ao negócio devolvido por `on_duplicate` (sem remover as que ele já tem). Id inexistente = 422 `invalid_tags`, nada é criado. |
| `POST /pipelines` | `name`, `stages` (lista de `{name, type?: open\|won\|lost, probability?}`). Cria um funil com as etapas, na ordem; acrescenta "Ganho" e "Perdido" se a lista não tiver. Idempotente pelo nome (devolve o existente, `created: false`). |
| `POST /attributes` | `entity` (`leads` ou `persons`), `name`, `type` (`text`, `textarea`, `date`, `datetime`, `price`, `email`, `phone`, `boolean`), `code?`. Cria um campo personalizado; se já existir um com o mesmo código ou nome (sem diferenciar maiúsculas e acentos), devolve o existente (`created: false`). |
| `POST /sources` | `name`. Cria a origem de lead; idempotente pelo nome. |
| `POST /tags` | `name`, `color?` (`#RRGGBB`). Cria a etiqueta; idempotente pelo nome. |
| `POST /leads/{id}/tags` | `tags` (ids, obrig.). Adiciona sem remover as existentes e sem duplicar (repetir a chamada não muda nada); devolve o negócio no formato de `GET /leads/{id}`. 404 se o negócio não existe, 422 `invalid_tags` se algum id não existe. |
| `PATCH /leads/{id}` | Atualiza **só o que for enviado**: `title`, `description`, `value`, `source_id`, `type_id`, `user_id`, `expected_close_date`, `lost_reason`, `custom` (por código), `tags` (soma), datas (`created_at`, `updated_at`, `closed_at`, `stage_entered_at`) e `person: {email, phone, organization}`, que só **completa** o que falta na pessoa. Códigos de `custom` inexistentes vêm em `skipped`. A etapa continua em `PATCH /leads/{id}/stage`. |
| `PATCH /leads/{id}/stage` | `stage_id` (do funil do negócio), `lost_reason`, `value` (ao ganhar) |
| `POST /leads/{id}/notes` | `comment` |
| `POST /leads/{id}/appointments` | `start` (ISO 8601; sem fuso = horário da instalação), `user_id` (número ou `"auto"` = rodízio/menos ocupado da Agenda), `duration` (15–120), `title`, `location`, `comment`, `ignore_conflict`; `kind: "followup"` cria um **retomar contato** (só data, sem conflito nem lembrete) |
| `POST /appointments/{id}/done` | marca como concluído |

Regras iguais às da tela: agendamento com conflito devolve 409 com os horários; o ciclo de vendas usa a primeira Reunião criada.

## Conversas do WhatsApp (follow-up automático)
Por padrão, só conversas do número **oficial (API da Meta)** com lead vinculado; `channel=waha` (ou `all`) inclui o WhatsApp
não oficial (WAHA) e `include_unlinked=1` as conversas sem lead. Grupos e listas de transmissão nunca entram. Tudo o que é
enviado passa pela Inbox (a equipe vê lá, com remetente "Follow-up automático"). Chave de **leitura** para os `GET`, de **escrita** para os `POST`.

| Endpoint | Para quê |
| --- | --- |
| `GET /conversations` | lista conversas. Filtros: `stage_ids` (ids separados por vírgula), `idle_hours` (sem mensagem há pelo menos N h), `window=open\|closed` (janela de 24 h), `last_direction=inbound\|outbound` (quem falou por último), `followup_allowed=1`, `channel=cloud\|waha\|all` (padrão `cloud`), `include_unlinked=1`, `per_page`. Cada item traz o `channel`, o lead e a etapa, `window` (`open`, `expires_at`) e `followup` (`sent`, `last_at`, `allowed`, `reason`) |
| `GET /conversations/{id}/messages?limit=30` | últimas mensagens (mais antiga primeiro), com `followup: true` nas enviadas como follow-up |
| `GET /quick-replies` | respostas rápidas (`shortcut`, `title`, `body`) |
| `GET /whatsapp-templates` | modelos aprovados e suportados, com `variables` e `sources` (o significado de cada `{{n}}`) |
| `POST /conversations/{id}/send-text` | `text`, `followup?`. No oficial, só com a janela aberta (senão 409 `window_closed`); no WAHA não há janela. Conversa só com LID também é aceita no WAHA |
| `POST /conversations/{id}/send-template` | `name`, `language`, `variables?` (se omitidas, usa o significado salvo do modelo com os dados do lead), `followup?`. Só no oficial (no WAHA, 422 `not_cloud`) |
| `POST /leads/{id}/send-template` | **Primeiro contato** com um lead que ainda não tem conversa: abre (ou reaproveita) a conversa do telefone do lead no número oficial e envia o modelo. Corpo: `name`, `language`, `variables?`, `followup?` e `only_if_no_inbound?` (se o lead já mandou mensagem, 409 `already_replied`, nada é enviado), `session_id?` (padrão: o primeiro número oficial). Erros: 404 `no_number` (sem número oficial), 409 `session_offline`, 422 `no_phone` (lead sem telefone), 422 `template_unavailable`. O envio aparece na Inbox como os demais |

**Trava de follow-up** (vale quando `followup: true`; 409 com o código em `error`), por canal, configurável em
`config/whatsapp.php` (`api_followup`) ou nas variáveis de ambiente:

| | Oficial | WAHA |
| --- | --- | --- |
| máximo por conversa (`followup_limit`) | 2 (`WHATSAPP_FOLLOWUP_CLOUD_MAX`) | 3 (`WHATSAPP_FOLLOWUP_WAHA_MAX`) |
| intervalo mínimo (`followup_gap`) | 24 h (`..._CLOUD_GAP_HOURS`) | 48 h (`..._WAHA_GAP_HOURS`) |
| teto diário por número (`daily_limit`) | sem teto | 30 por 24 h (`WHATSAPP_FOLLOWUP_WAHA_DAILY_CAP`, 0 = sem teto) |

E nunca se o lead já tem agendamento futuro (`has_appointment`). As regras ficam no CRM, não na automação: uma automação
errada não consegue passar delas. No WAHA o teto diário protege o número contra bloqueio por envio em massa.

**Opt-out** (`opted_out`): quem está na lista de opt-out (WhatsApp → Campanhas → Lista de opt-out; entra quem responde o
texto de saída de uma campanha ou quem a equipe adiciona) não recebe follow-up automático: com `followup: true` a resposta é
409 `opted_out` ("O contato pediu para não receber mensagens automáticas"), e `GET /conversations` traz
`followup.allowed: false` com `reason: "opted_out"`. Sem `followup`, o envio segue normal (atendimento manual continua
liberado). As mensagens de campanha não contam na trava de follow-up acima.

## Exclusões
Exigem uma chave com a permissão **Exclusão** ("Leitura, escrita e exclusão" ao criar a chave). O que está em uso é
**recusado** (409), nunca apagado junto com o que depende dele.

| Endpoint | O que faz |
| --- | --- |
| `DELETE /leads/{id}` | exclui um negócio (com suas notas e atividades) |
| `GET /imports/{origem}` | quantos negócios foram importados da origem (ex.: `trello`) |
| `DELETE /imports/{origem}` | **sem** `?confirm=yes` só conta (simulação). Com `confirm=yes` exclui todos os negócios importados da origem e as pessoas/empresas que a importação criou (`persons=0` mantém as pessoas) |
| `DELETE /contacts/orphans?since=AAAA-MM-DD` | pessoas sem negócio/cotação e empresas sem pessoas, criadas a partir de `since`. **Sem** `confirm=yes` só lista (simulação, com amostra de nomes); com `confirm=yes` exclui |
| `DELETE /pipelines/{id}` | exclui o funil. 409 se ainda tem negócios; 422 se é o padrão |
| `DELETE /attributes/{code}?entity=leads\|persons` | exclui um campo personalizado. 409 se algum registro tem valor (`force=1` exclui mesmo assim); campos do sistema, 422 |
| `DELETE /tags/{id}` · `DELETE /sources/{id}` | exclui se não estiver em uso (409 se estiver) |

`GET /attributes` informa `values_count` e `created_at` de cada campo, para decidir o que é seguro apagar.

## Importação (de outro sistema)
Em `POST /leads` e `POST /leads/{id}/notes`, parâmetros opcionais para migrar dados sem distorcer relatórios nem disparar avisos:

| Parâmetro | Efeito |
| --- | --- |
| `external: {source, id}` (lead) | guarda a origem (ex.: `trello` + id do cartão). Repetir a chamada **não duplica**: devolve o negócio já importado (`created: false`, `external_existed: true`). |
| `created_at`, `updated_at`, `closed_at`, `stage_entered_at` (lead) | datas originais; o ciclo de vendas e os dias na etapa usam estas datas. |
| `created_at` (nota) | data original do comentário. |
| `lost_reason` (lead em etapa de perda) | motivo da perda gravado no negócio. |
| `on_existing: "update"` (com `external`) | se o registro já foi importado, atualiza os campos enviados (como `PATCH /leads/{id}`) em vez de só devolvê-lo (`updated: true`). |
| `silent: true` | nenhum webhook de saída é disparado por esta chamada. |

Pessoa sem e-mail e sem telefone é criada normalmente (uma por chamada, sem juntar por nome).

## Anúncios (Meta Ads)
| Endpoint | O que faz |
| --- | --- |
| `POST /ads/insights` | (escrita) recebe `rows` (até 1000) com `account_id`, `date`, `ad_id` e, opcionais, `ad_name`, `adset_id/name`, `campaign_id/name`, `spend`, `impressions`, `clicks`, `results` (`{"lead": 12, "Lead - Online": 9}`). Idempotente: regravar o mesmo anúncio e dia atualiza. |
| `GET /ads/performance?start=&end=&level=campaign\|adset\|ad&account_id=` | (leitura) investimento por dia gasto, resultados do Meta e, cruzando UTM (campaign = campanha, medium = conjunto, content = anúncio, sem diferenciar maiúsculas), leads do CRM, agendados, ganhos, CPL, custo por agendamento, custo por venda e ROAS. Traz também os leads do período sem UTM ou com UTM que não bate com nenhum anúncio. |

Leads contam pelo dia de criação e são acompanhados até o estado atual. A tela **Anúncios** usa o mesmo relatório.

## Webhooks de saída
Cadastrados em **Integração (API) → Webhooks**. Eventos: `lead.created`, `lead.stage_changed`, `lead.won`, `lead.lost`,
`appointment.created`, `appointment.done`, `followup.created`, `message.received` (ou todos). Corpo (`POST`, JSON):

```json
{"id": "uuid", "event": "lead.stage_changed", "occurred_at": "2026-10-13T15:52:55-03:00", "source": "Krayin CRM",
 "data": {"lead": { … mesmo formato de GET /leads/{id} … }, "from_stage": {"id": 1, "name": "…", "code": "…"}}}
```

Cabeçalhos: `X-CRM-Event`, `X-CRM-Delivery` (id único), `X-CRM-Timestamp`, `X-CRM-Signature` = `sha256=` + HMAC-SHA256 de
`"{timestamp}.{corpo bruto}"` com o segredo do webhook. Valide a assinatura e recuse timestamps antigos (> 5 min).
Resposta 2xx = entregue; o painel mostra o último status. Os envios saem **depois** da resposta ao usuário, sem repetição
automática (use `GET /leads?updated_since=` para reconciliar).

Atenção: uma automação que **cria** leads pela API também dispara `lead.created`; filtre pela origem para não entrar em ciclo.

**`message.received`** — uma entrega por mensagem nova recebida de um contato em conversa individual (WhatsApp oficial e
WAHA; grupos, listas de transmissão e mensagens da própria equipe não geram evento; mensagem repetida não gera de novo).
`data` traz `conversation` (`id`, `session_id`, `channel`, `contact_name`, `contact_phone`, `last_inbound_at`),
`message` (`id`, `direction`, `type`, `content`, `created_at`) e, quando há lead, `lead` (mesmo formato de `GET /leads/{id}`).
Use o `conversation.id` com `GET /conversations/{id}/messages` e `POST /conversations/{id}/send-text`.
