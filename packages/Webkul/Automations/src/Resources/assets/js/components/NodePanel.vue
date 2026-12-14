<template>
    <div class="afl-panel-body">
        <div class="afl-panel-kind" :class="'is-' + node.data.kind">{{ e.labels.flow.blocks[node.data.kind] }}</div>

        <div class="afl-problems" v-if="problems.length">
            <div v-for="(problem, i) in problems" :key="i">{{ problem }}</div>
        </div>

        <label class="afl-field">{{ ui.block_label }}
            <input type="text" v-model="node.data.label" maxlength="60" :disabled="readOnly">
        </label>

        <!-- Gatilho -->
        <template v-if="node.data.kind === 'trigger'">
            <label class="afl-field">{{ ui.trigger_type }}
                <select :value="c.trigger_type" @change="setTrigger($event.target.value)" :disabled="readOnly">
                    <option v-for="type in TRIGGERS" :key="type" :value="type">{{ e.labels.triggers[type] }}</option>
                </select>
            </label>

            <template v-if="c.trigger_type === 'stage_entered'">
                <label class="afl-field">{{ old.pipeline }}
                    <select v-model.number="c.pipeline_id" @change="c.stage_id = null" :disabled="readOnly">
                        <option :value="null">{{ old.choose }}</option>
                        <option v-for="p in o.pipelines" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select>
                </label>
                <label class="afl-field">{{ old.stage }}
                    <select v-model.number="c.stage_id" :disabled="readOnly">
                        <option :value="null">{{ old.choose }}</option>
                        <option v-for="s in e.stagesOf(c.pipeline_id)" :key="s.id" :value="s.id">{{ s.name }}</option>
                    </select>
                </label>
                <label class="afl-field">{{ old.from_stage }}
                    <select v-model.number="c.from_stage_id" :disabled="readOnly">
                        <option :value="null">{{ old.any }}</option>
                        <optgroup v-for="p in o.pipelines" :key="p.id" :label="p.name">
                            <option v-for="s in p.stages" :key="s.id" :value="s.id">{{ s.name }}</option>
                        </optgroup>
                    </select>
                </label>
            </template>

            <template v-if="c.trigger_type === 'lead_created'">
                <label class="afl-field">{{ old.source }}
                    <select v-model.number="c.source_id" :disabled="readOnly">
                        <option :value="null">{{ old.any }}</option>
                        <option v-for="s in o.sources" :key="s.id" :value="s.id">{{ s.name }}</option>
                    </select>
                </label>
                <label class="afl-field">{{ old.channel }}
                    <select v-model.number="c.type_id" :disabled="readOnly">
                        <option :value="null">{{ old.any }}</option>
                        <option v-for="t in o.types" :key="t.id" :value="t.id">{{ t.name }}</option>
                    </select>
                </label>
            </template>

            <label class="afl-field" v-if="c.trigger_type === 'tag_added'">{{ old.tag }}
                <select v-model.number="c.tag_id" :disabled="readOnly">
                    <option :value="null">{{ old.choose }}</option>
                    <option v-for="t in o.tags" :key="t.id" :value="t.id">{{ t.name }}</option>
                </select>
            </label>

            <label class="afl-field" v-if="c.trigger_type === 'activity_created'">{{ old.activity_type }}
                <select v-model="c.activity_type" :disabled="readOnly">
                    <option :value="null">{{ old.any }}</option>
                    <option v-for="t in o.activity_types" :key="t.value" :value="t.value">{{ t.label }}</option>
                </select>
            </label>

            <!-- Mensagem do lead no WhatsApp -->
            <template v-if="c.trigger_type === 'lead_message'">
                <label class="afl-field">{{ ui.msg_keywords }}
                    <input type="text" v-model="c.keywords" maxlength="500" :placeholder="ui.msg_keywords_placeholder" :disabled="readOnly">
                </label>
                <p class="afl-muted">{{ ui.msg_keywords_hint }}</p>
                <label class="afl-field">{{ ui.msg_window }}
                    <input type="number" min="1" max="1440" step="1" v-model.number="c.window_minutes" :disabled="readOnly">
                </label>
                <p class="afl-muted">{{ ui.msg_window_hint }}</p>
            </template>

            <!-- Gatilhos de tempo (Fase 2) -->
            <template v-if="TIME_TRIGGERS.includes(c.trigger_type)">
                <div class="afl-inline">
                    <label class="afl-field">{{ ui.time_amount }}
                        <input type="number" min="1" step="1" v-model.number="c.amount" :disabled="readOnly">
                    </label>
                    <label class="afl-field">{{ ui.wait_unit }}
                        <select v-model="c.unit" :disabled="readOnly">
                            <option v-for="unit in units" :key="unit" :value="unit">{{ ui.unit_labels[unit] }}</option>
                        </select>
                    </label>
                </div>
                <label class="afl-field">{{ ui.time_pipeline }}
                    <select v-model.number="c.pipeline_id" @change="c.stage_id = null" :disabled="readOnly">
                        <option :value="null">{{ old.any }}</option>
                        <option v-for="p in o.pipelines" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select>
                </label>
                <label class="afl-field">{{ ui.time_stage }}
                    <select v-model.number="c.stage_id" :disabled="readOnly || ! c.pipeline_id">
                        <option :value="null">{{ old.any }}</option>
                        <option v-for="s in e.stagesOf(c.pipeline_id).filter(s => ! ['won', 'lost'].includes(s.code))" :key="s.id" :value="s.id">{{ s.name }}</option>
                    </select>
                </label>
                <p class="afl-muted">{{ ui['time_hint_' + c.trigger_type] }}</p>
                <p class="afl-muted">{{ ui.time_run_once_hint }}</p>
            </template>
        </template>

        <!-- Esperar (Fase 2) -->
        <template v-if="node.data.kind === 'wait'">
            <div class="afl-inline">
                <label class="afl-field">{{ ui.wait_amount }}
                    <input type="number" min="1" step="1" v-model.number="c.amount" :disabled="readOnly">
                </label>
                <label class="afl-field">{{ ui.wait_unit }}
                    <select v-model="c.unit" :disabled="readOnly">
                        <option v-for="unit in units" :key="unit" :value="unit">{{ ui.unit_labels[unit] }}</option>
                    </select>
                </label>
            </div>
            <p class="afl-muted">{{ ui.wait_max.replace(':days', e.maxWaitDays) }}</p>
            <label class="afl-check">
                <input type="checkbox" v-model="c.cancel_on_stage_change" :disabled="readOnly"> {{ ui.wait_cancel_on_stage }}
            </label>
            <p class="afl-muted">{{ ui.wait_cancel_hint }}</p>
            <!-- Only stored when on (an old flow keeps its hash and its pending waits). -->
            <label class="afl-check">
                <input type="checkbox" :checked="!! c.cancel_on_reply" @change="setCancelOnReply($event.target.checked)" :disabled="readOnly"> {{ ui.wait_cancel_on_reply }}
            </label>
            <p class="afl-muted">{{ ui.wait_cancel_reply_hint }}</p>
            <div class="afl-info">{{ ui.wait_hint.replace(':days', e.maxWaitDays) }}</div>
        </template>

        <!-- Condição -->
        <template v-if="node.data.kind === 'condition'">
            <label class="afl-field">{{ ui.match }}
                <select v-model="c.match" :disabled="readOnly">
                    <option value="all">{{ ui.match_all }}</option>
                    <option value="any">{{ ui.match_any }}</option>
                </select>
            </label>

            <div class="afl-rule" v-for="(rule, index) in c.rules" :key="index">
                <div class="afl-rule-head">
                    <select :value="rule.type" @change="c.rules.splice(index, 1, conditionRule($event.target.value))" :disabled="readOnly">
                        <option v-for="type in CONDITIONS" :key="type" :value="type">{{ e.labels.conditions[type] }}</option>
                    </select>
                    <button type="button" class="afl-btn is-small" v-if="! readOnly" @click="c.rules.splice(index, 1)">{{ old.remove }}</button>
                </div>

                <select v-if="rule.type === 'pipeline'" v-model.number="rule.pipeline_id" :disabled="readOnly">
                    <option :value="null">{{ old.choose }}</option>
                    <option v-for="p in o.pipelines" :key="p.id" :value="p.id">{{ p.name }}</option>
                </select>

                <select v-if="rule.type === 'stage'" v-model.number="rule.stage_id" :disabled="readOnly">
                    <option :value="null">{{ old.choose }}</option>
                    <optgroup v-for="p in o.pipelines" :key="p.id" :label="p.name">
                        <option v-for="s in p.stages" :key="s.id" :value="s.id">{{ s.name }}</option>
                    </optgroup>
                </select>

                <select v-if="rule.type === 'source'" v-model.number="rule.source_id" :disabled="readOnly">
                    <option :value="null">{{ old.choose }}</option>
                    <option v-for="s in o.sources" :key="s.id" :value="s.id">{{ s.name }}</option>
                </select>

                <select v-if="rule.type === 'tag'" v-model.number="rule.tag_id" :disabled="readOnly">
                    <option :value="null">{{ old.choose }}</option>
                    <option v-for="t in o.tags" :key="t.id" :value="t.id">{{ t.name }}</option>
                </select>

                <select v-if="rule.type === 'owner'" v-model.number="rule.user_id" :disabled="readOnly">
                    <option :value="null">{{ old.choose }}</option>
                    <option v-for="u in o.users" :key="u.id" :value="u.id">{{ u.name }}</option>
                </select>

                <div class="afl-inline" v-if="rule.type === 'lead_value'">
                    <select v-model="rule.operator" :disabled="readOnly">
                        <option v-for="op in ['gt', 'gte', 'lt', 'lte', 'eq']" :key="op" :value="op">{{ ui.operators[op] }}</option>
                    </select>
                    <input type="number" step="0.01" v-model.number="rule.value" :placeholder="ui.amount" :disabled="readOnly">
                </div>

                <template v-if="rule.type === 'field'">
                    <select v-model="rule.attribute_code" :disabled="readOnly">
                        <option value="">{{ old.choose }}</option>
                        <option v-for="f in o.fields" :key="f.code" :value="f.code">{{ f.name }}</option>
                    </select>
                    <div class="afl-inline">
                        <select v-model="rule.operator" :disabled="readOnly">
                            <option value="equals">{{ ui.operators.equals }}</option>
                            <option value="contains">{{ ui.operators.contains }}</option>
                        </select>
                        <input type="text" v-model="rule.value" maxlength="255" :placeholder="old.value" :disabled="readOnly">
                    </div>
                    <p class="afl-muted">{{ ui.utm_hint }}</p>
                </template>
            </div>

            <button type="button" class="afl-btn is-small" v-if="! readOnly && c.rules.length < 10" @click="c.rules.push(conditionRule('tag'))">{{ ui.add_rule }}</button>

            <label class="afl-check" v-for="branch in ['yes', 'no']" :key="branch">
                <input type="checkbox" :checked="(node.data.end || []).includes(branch)" @change="toggleEnd(branch, $event.target.checked)" :disabled="readOnly || e.hasBranch(node.id, branch)">
                {{ ui.end_branch.replace(':branch', ui[branch]) }}
            </label>
        </template>

        <!-- Ação -->
        <template v-if="node.data.kind === 'action'">
            <label class="afl-field">{{ ui.action_type }}
                <select :value="c.type" @change="setAction($event.target.value)" :disabled="readOnly">
                    <option v-for="type in ACTIONS" :key="type" :value="type">{{ e.labels.actions[type] }}</option>
                </select>
            </label>

            <label class="afl-field" v-if="c.type === 'move_stage'">{{ old.stage }}
                <select v-model.number="c.stage_id" :disabled="readOnly">
                    <option :value="null">{{ old.choose }}</option>
                    <optgroup v-for="p in o.pipelines" :key="p.id" :label="p.name">
                        <option v-for="s in p.stages.filter(s => s.code !== 'lost')" :key="s.id" :value="s.id">{{ s.name }}</option>
                    </optgroup>
                </select>
            </label>

            <template v-if="c.type === 'transfer_pipeline'">
                <label class="afl-field">{{ old.pipeline }}
                    <select v-model.number="c.pipeline_id" @change="c.stage_id = (e.stagesOf(c.pipeline_id).find(s => ! ['won', 'lost'].includes(s.code)) || {}).id || null" :disabled="readOnly">
                        <option :value="null">{{ old.choose }}</option>
                        <option v-for="p in o.pipelines" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select>
                </label>
                <label class="afl-field">{{ old.stage }}
                    <select v-model.number="c.stage_id" :disabled="readOnly">
                        <option :value="null">{{ old.choose }}</option>
                        <option v-for="s in e.stagesOf(c.pipeline_id)" :key="s.id" :value="s.id">{{ s.name }}</option>
                    </select>
                </label>
            </template>

            <label class="afl-field" v-if="c.type === 'assign_owner'">{{ old.user }}
                <select v-model.number="c.user_id" :disabled="readOnly">
                    <option :value="null">{{ old.choose }}</option>
                    <option v-for="u in o.users" :key="u.id" :value="u.id">{{ u.name }}</option>
                </select>
            </label>

            <label class="afl-field" v-if="c.type === 'add_tag'">{{ old.tag }}
                <select v-model.number="c.tag_id" :disabled="readOnly">
                    <option :value="null">{{ old.choose }}</option>
                    <option v-for="t in o.tags" :key="t.id" :value="t.id">{{ t.name }}</option>
                </select>
            </label>

            <template v-if="c.type === 'create_task'">
                <label class="afl-field">{{ old.task_title }}<input type="text" v-model="c.title" maxlength="200" :disabled="readOnly"></label>
                <label class="afl-field">{{ old.due_in_days }}<input type="number" min="0" max="365" v-model.number="c.due_in_days" :disabled="readOnly"></label>
                <label class="afl-field">{{ old.assignee }}
                    <select v-model="c.assignee" :disabled="readOnly">
                        <option value="owner">{{ old.assignee_owner }}</option>
                        <option value="fixed">{{ old.assignee_fixed }}</option>
                    </select>
                </label>
                <label class="afl-field" v-if="c.assignee === 'fixed'">{{ old.user }}
                    <select v-model.number="c.user_id" :disabled="readOnly">
                        <option :value="null">{{ old.choose }}</option>
                        <option v-for="u in o.users" :key="u.id" :value="u.id">{{ u.name }}</option>
                    </select>
                </label>
                <p class="afl-muted">{{ old.placeholders }}</p>
            </template>

            <template v-if="c.type === 'notify_whatsapp'">
                <div class="afl-warn" v-if="! e.whatsapp">{{ old.whatsapp_off }}</div>
                <label class="afl-field">{{ old.whatsapp_to }}<input type="text" v-model="c.to" maxlength="300" :disabled="readOnly"></label>
                <label class="afl-field">{{ old.message }}<textarea v-model="c.message" maxlength="1000" :disabled="readOnly"></textarea></label>
                <p class="afl-muted">{{ old.placeholders }}</p>
            </template>

            <template v-if="c.type === 'webhook'">
                <label class="afl-field">{{ old.url }}<input type="url" v-model="c.url" maxlength="500" placeholder="https://" :disabled="readOnly"></label>
                <label class="afl-field">{{ old.secret }}<input type="password" v-model="c.secret" maxlength="200" autocomplete="new-password" :disabled="readOnly"></label>
                <p class="afl-muted" v-if="c.secret === '__keep__'">{{ old.secret_kept }}</p>
            </template>

            <label class="afl-field" v-if="c.type === 'mark_lost'">{{ old.reason }}
                <select v-model.number="c.reason_id" :disabled="readOnly">
                    <option :value="null">—</option>
                    <option v-for="r in o.lost_reasons" :key="r.id" :value="r.id">{{ r.name }} ({{ e.pipelineName(r.lead_pipeline_id) }})</option>
                </select>
            </label>
        </template>

        <!-- Modelo aprovado ao lead (API oficial do WhatsApp) -->
        <template v-if="node.data.kind === 'action' && c.type === 'send_whatsapp_template'">
            <p class="afl-muted" v-if="e.whatsAppLoad.value === 'loading'">{{ ui.wa_loading }}</p>
            <div class="afl-warn" v-else-if="e.whatsAppLoad.value === 'failed'">{{ ui.wa_load_failed }}</div>
            <div class="afl-warn" v-else-if="e.whatsAppLoad.value === 'ready' && ! numbers.length">{{ ui.wa_no_numbers }}</div>
            <label class="afl-field">{{ ui.wa_number }}
                <select :value="c.session_id ?? ''" @change="setNumber($event.target.value)" :disabled="readOnly">
                    <option value="">{{ ui.wa_first_number }}</option>
                    <option v-for="n in numbers" :key="n.id" :value="n.id">{{ n.name }}</option>
                    <option v-if="c.session_id && ! numbers.some(n => n.id === c.session_id)" :value="c.session_id">#{{ c.session_id }}</option>
                </select>
            </label>
            <div class="afl-warn" v-if="number && number.error">{{ ui.wa_list_error.replace(':error', number.error) }}<template v-if="c.template"> {{ ui.wa_list_error_saved }}</template></div>
            <label class="afl-field">{{ ui.wa_template }}
                <select :value="templateKey" @change="setTemplate($event.target.value)" :disabled="readOnly">
                    <option value="">{{ old.choose }}</option>
                    <option v-for="t in templates" :key="t.name + '|' + t.language" :value="t.name + '|' + t.language">{{ t.name }} ({{ t.language }})</option>
                    <option v-if="templateKey && ! template" :value="templateKey">{{ ui.wa_saved_template.replace(':template', c.template + ' (' + c.language + ')') }}</option>
                </select>
            </label>
            <div class="afl-info" v-if="template">{{ template.body }}</div>
            <div class="afl-warn" v-if="template && ! template.mapped">{{ ui.wa_variables_missing }}</div>
            <p class="afl-muted">{{ o.whatsapp_daily_per_lead > 0 ? ui.wa_hint.replace(':max', o.whatsapp_daily_per_lead) : ui.wa_hint_unlimited }}</p>
        </template>

        <button type="button" class="afl-btn is-danger" v-if="! readOnly" @click="e.removeNode(node.id)">{{ ui.delete_block }}</button>
    </div>
</template>

<script setup>
import { computed, inject, watch } from "vue";
import { ACTIONS, CONDITIONS, TIME_TRIGGERS, TRIGGERS, UNITS, actionConfig, conditionRule, triggerConfig } from "../graph.js";

const props = defineProps({
    node: { type: Object, required: true },
    readOnly: { type: Boolean, default: false },
});

const e = inject("automationEditor");
const ui = e.labels.flow.ui;
const old = e.labels.ui;
const o = e.options;

const c = computed(() => props.node.data.config);
const units = Object.keys(UNITS);
const problems = computed(() => e.problemsOf(props.node.id));

function setTrigger(type) {
    props.node.data.config = triggerConfig(type);
}

function setAction(type) {
    if (type === "send_whatsapp_template") e.templateAdded();

    props.node.data.config = actionConfig(type);
}

function setCancelOnReply(on) {
    if (on) {
        props.node.data.config.cancel_on_reply = true;
    } else {
        delete props.node.data.config.cancel_on_reply;
    }
}

// "Enviar modelo de WhatsApp ao lead": an empty number means the first official number.
const numbers = computed(() => e.whatsAppNumbers.value);

watch(
    () => props.node.data.kind === "action" && c.value.type === "send_whatsapp_template",
    (open) => open && e.loadWhatsAppNumbers(),
    { immediate: true },
);
const number = computed(() => (c.value.session_id ? numbers.value.find((n) => n.id === c.value.session_id) : numbers.value[0]) || null);
const templates = computed(() => number.value?.templates || []);
const templateKey = computed(() => (c.value.template ? c.value.template + "|" + c.value.language : ""));
const template = computed(() => templates.value.find((t) => t.name === c.value.template && t.language === c.value.language) || null);

function setNumber(value) {
    props.node.data.config.session_id = value === "" ? null : Number(value);
}

function setTemplate(value) {
    const cut = value.lastIndexOf("|");

    props.node.data.config.template = cut > 0 ? value.slice(0, cut) : "";
    props.node.data.config.language = cut > 0 ? value.slice(cut + 1) : "";
}

function toggleEnd(branch, on) {
    const end = new Set(props.node.data.end || []);

    on ? end.add(branch) : end.delete(branch);
    props.node.data.end = [...end];
}
</script>
