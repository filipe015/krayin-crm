<x-admin::layouts>
    <x-slot:title>
        @lang('whatsapp::app.ai_agent.title')
    </x-slot>

    {{-- Everything typed by people reaches the page only as JSON props, never as template text. --}}
    <x-whatsapp::hub>
    <v-ai-agent
        :sessions="{{ Illuminate\Support\Js::from($sessions) }}"
        :initial="{{ Illuminate\Support\Js::from($state) }}"
        :urls="{{ Illuminate\Support\Js::from($urls) }}"
        :labels="{{ Illuminate\Support\Js::from(trans('whatsapp::app.ai_agent')) }}"
        :can-edit="{{ Illuminate\Support\Js::from($canEdit) }}"
        :session-id="{{ Illuminate\Support\Js::from($sessionId) }}"
        :recommended="{{ Illuminate\Support\Js::from($recommended) }}"
    >
        <div class="p-6 text-sm text-gray-500">@lang('whatsapp::app.ai_agent.loading')</div>
    </v-ai-agent>
    </x-whatsapp::hub>

    @pushOnce('scripts')
        <style>
            .aia{--d-bg:#fff;--d-fg:#111827;--d-muted:#6b7280;--d-border:#e5e7eb;--d-soft:#f3f4f6;--d-accent:#0e90d9;--d-accent-soft:#e0f2fe;--d-bad:#dc2626;--d-good:#059669;--d-good-soft:#dcfce7;--d-warn-soft:#fef3c7;--d-warn:#92400e;display:flex;flex-direction:column;gap:16px;color:var(--d-fg);font-size:14px}
            .dark .aia{--d-bg:#111827;--d-fg:#e5e7eb;--d-muted:#9ca3af;--d-border:#1f2937;--d-soft:#1f2937;--d-accent-soft:#0c4a6e;--d-good-soft:#064e3b;--d-warn-soft:#451a03;--d-warn:#fcd34d}
            .aia *{box-sizing:border-box}
            .aia h1{margin:0;font-size:20px;font-weight:700}
            .aia h2{margin:0 0 4px;font-size:15px;font-weight:600}
            .aia-head{display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;justify-content:space-between}
            .aia-sub{margin:2px 0 0;font-size:12px;color:var(--d-muted)}
            .aia-box{padding:16px 18px;border:1px solid var(--d-border);border-radius:10px;background:var(--d-bg)}
            .aia-row{display:flex;gap:16px;flex-wrap:wrap;align-items:flex-start}
            .aia-main{flex:999 1 480px;min-width:0}
            .aia-side{flex:1 1 280px;min-width:0}
            .aia-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(220px,100%),1fr));gap:12px}
            .aia-field{display:flex;flex-direction:column;gap:4px;margin-top:12px;font-size:12px;font-weight:600;color:var(--d-muted)}
            .aia input:not([type=checkbox]),.aia select,.aia textarea{width:100%;max-width:100%;min-width:0;padding:8px 10px;border:1px solid var(--d-border);border-radius:6px;background:var(--d-bg);color:var(--d-fg);font:inherit;font-weight:400}
            .aia textarea{resize:vertical}
            .aia-check{display:flex;gap:8px;align-items:center;margin-top:12px;font-size:13px;cursor:pointer}
            .aia-check input{width:16px;height:16px;accent-color:var(--d-accent)}
            .aia-actions{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:12px}
            .aia-btn{padding:7px 12px;border:1px solid var(--d-border);border-radius:6px;background:var(--d-bg);color:inherit;font:inherit;font-size:13px;cursor:pointer}
            .aia-btn.is-primary{border-color:var(--d-accent);background:var(--d-accent);color:#fff}
            .aia-btn.is-danger{color:var(--d-bad)}
            .aia-btn:disabled{opacity:.5;cursor:default}
            .aia-tabs{display:flex;flex-wrap:wrap;gap:4px;padding:6px;border:1px solid var(--d-border);border-radius:10px;background:var(--d-bg)}
            .aia-tab{padding:8px 14px;border:0;border-radius:6px;background:transparent;color:inherit;font:inherit;font-weight:500;cursor:pointer}
            .aia-tab.is-on{background:var(--d-accent);color:#fff}
            .aia-chip{padding:6px 14px;border:1px solid var(--d-border);border-radius:99px;background:var(--d-bg);color:inherit;font:inherit;font-size:13px;cursor:pointer}
            .aia-chip.is-on{border-color:var(--d-accent);background:var(--d-accent);color:#fff}
            .aia-chip:disabled{cursor:default}
            .aia-pill{display:inline-block;padding:3px 10px;border-radius:99px;background:var(--d-accent-soft);font-size:12px;font-weight:600}
            .aia-pill.is-good{background:var(--d-good-soft);color:var(--d-good)}
            .aia-pill.is-warn{background:var(--d-warn-soft);color:var(--d-warn)}
            .aia-mode{font:inherit;color:inherit;background:var(--d-bg);cursor:pointer;display:flex;flex-direction:column;gap:6px;padding:14px;border:2px solid var(--d-border);border-radius:8px;text-align:left}
            .aia-mode.is-on{border-color:var(--d-accent)}
            .aia-mode.is-soon{opacity:.6}
            .aia-note{margin-top:12px;padding:10px 14px;border-radius:6px;background:var(--d-soft);font-size:13px}
            .aia-step{display:flex;gap:12px;align-items:center;padding:10px 0;border-top:1px solid var(--d-border)}
            .aia-dot{display:flex;flex:none;align-items:center;justify-content:center;width:28px;height:28px;border-radius:99px;background:var(--d-warn-soft);color:var(--d-warn);font-weight:600}
            .aia-dot.is-done{background:var(--d-good-soft);color:var(--d-good)}
            .aia-problem{margin:10px 0 0;font-size:13px;color:var(--d-bad);overflow-wrap:anywhere}
            .aia-ok{margin:10px 0 0;font-size:13px;color:var(--d-good)}
            .aia-table{width:100%;min-width:560px;border-collapse:collapse;text-align:left;font-size:13px}
            .aia-table th{padding:8px;color:var(--d-muted);font-weight:600}
            .aia-table td{padding:10px 8px;border-top:1px solid var(--d-border);vertical-align:top;overflow-wrap:anywhere}
            .aia-scroll{overflow-x:auto;margin-top:12px}
            .aia-chat{display:flex;flex-direction:column;gap:10px;min-height:220px;margin-top:12px;padding:16px;border-radius:8px;background:var(--d-soft)}
            .aia-bubble{max-width:80%;padding:10px 14px;border-radius:10px;white-space:pre-wrap;overflow-wrap:anywhere}
            .aia-bubble.is-in{align-self:flex-start;background:var(--d-bg)}
            .aia-bubble.is-out{align-self:flex-end;background:var(--d-good-soft)}
            .aia-label{margin-top:10px;font-size:12px;color:var(--d-muted)}
            .aia-pre{white-space:pre-wrap;overflow-wrap:anywhere}
        </style>

        <script type="text/x-template" id="v-ai-agent-template">
            <div class="aia">
                <div class="aia-head">
                    <div>
                        <h1>@{{ labels.title }}</h1>
                        <p class="aia-sub">@{{ labels.subtitle }}</p>
                    </div>

                    <div class="aia-actions" style="margin-top:0" v-if="sessions.length">
                        <label class="aia-check" style="margin-top:0">
                            @{{ labels.number }}
                            <select :value="sessionId" @change="pickSession($event.target.value)" style="width:260px">
                                <option :value="0" v-if="! sessionId" disabled>@{{ labels.number_choose }}</option>
                                <option v-for="item in sessions" :key="item.id" :value="item.id">@{{ item.name }} · @{{ labels.channels[item.channel] || item.channel }}</option>
                            </select>
                        </label>

                        <span class="aia-pill" v-if="state">@{{ labels.mode }}: @{{ labels.modes[state.agent.mode].name }}</span>
                    </div>
                </div>

                <section class="aia-box" v-if="! sessions.length || ! state">
                    <p>@{{ sessions.length ? labels.number_choose_hint : labels.no_numbers }}</p>
                </section>

                <template v-else>
                    <p class="aia-note" v-if="! canEdit" style="margin-top:0">@{{ labels.read_only }}</p>

                    <nav class="aia-tabs">
                        <button type="button" class="aia-tab" v-for="(name, key) in labels.tabs" :key="key" :class="{ 'is-on': tab === key }" :aria-pressed="tab === key" @click="open(key)">@{{ name }}</button>
                    </nav>

                    <p class="aia-problem" v-if="problem">@{{ problem }}</p>
                    <p class="aia-ok" v-if="notice">@{{ notice }}</p>

                    <!-- Visão geral -->
                    <template v-if="tab === 'overview'">
                        <section class="aia-box">
                            <h2>@{{ labels.overview.how }}</h2>

                            <div class="aia-grid" style="margin-top:12px">
                                <button type="button" class="aia-mode" v-for="(mode, key) in labels.modes" :key="key" :class="{ 'is-on': state.agent.mode === key }" :aria-pressed="state.agent.mode === key" :disabled="! canEdit || busy" @click="setMode(key)">
                                    <strong>@{{ mode.name }}</strong>
                                    <span class="aia-sub">@{{ mode.desc }}</span>
                                </button>
                            </div>

                            <p class="aia-note">@{{ state.agent.mode === 'automatico' ? (state.agent.only_numbers ? labels.overview.on_list_note : labels.overview.on_note) : labels.overview.off_note }}</p>

                            <form @submit.prevent="saveLimits">
                                <label class="aia-field">
                                    @{{ labels.overview.only_numbers }}
                                    <textarea rows="2" v-model="limits.only_numbers" maxlength="1000" placeholder="5561999998888" :disabled="! canEdit"></textarea>
                                </label>
                                <p class="aia-sub">@{{ labels.overview.only_numbers_hint }}</p>

                                <label class="aia-field" style="max-width:220px">
                                    @{{ labels.overview.max_replies }}
                                    <input type="number" v-model.number="limits.max_replies" min="1" max="50" :disabled="! canEdit" required>
                                </label>

                                <div class="aia-actions" v-if="canEdit">
                                    <button type="submit" class="aia-btn is-primary" :disabled="busy">@{{ busy ? labels.saving : labels.save }}</button>
                                </div>
                            </form>
                        </section>

                        <section class="aia-box">
                            <h2>@{{ labels.overview.checklist }}</h2>

                            <div class="aia-step" v-for="(step, index) in steps" :key="step.tab">
                                <span class="aia-dot" :class="{ 'is-done': step.done }">@{{ step.done ? '✓' : index + 1 }}</span>

                                <div style="flex:1;min-width:0">
                                    <strong>@{{ step.title }}</strong>
                                    <div class="aia-sub">@{{ step.status }}</div>
                                </div>

                                <button type="button" class="aia-btn" @click="open(step.tab)">@{{ labels.overview.open }}</button>
                            </div>

                        </section>
                    </template>

                    <!-- Personalidade -->
                    <div class="aia-row" v-if="tab === 'personality'">
                        <form class="aia-box aia-main" @submit.prevent="saveSettings">
                            <label class="aia-field">
                                @{{ labels.personality.name }}
                                <input type="text" v-model="settings.name" maxlength="60" :placeholder="labels.personality.name_placeholder" :disabled="! canEdit">
                            </label>

                            <div class="aia-field">
                                @{{ labels.personality.tone }}
                                <div class="aia-actions" style="margin-top:0">
                                    <button type="button" class="aia-chip" v-for="(name, key) in labels.personality.tones" :key="key" :class="{ 'is-on': settings.tone === key }" :aria-pressed="settings.tone === key" :disabled="! canEdit" @click="settings.tone = key">@{{ name }}</button>
                                </div>
                            </div>

                            <label class="aia-field">
                                @{{ labels.personality.sells }}
                                <textarea rows="3" v-model="settings.sells" maxlength="2000" :disabled="! canEdit"></textarea>
                            </label>

                            <label class="aia-field">
                                @{{ labels.personality.goal }}
                                <textarea rows="3" v-model="settings.goal" maxlength="2000" :disabled="! canEdit"></textarea>
                            </label>

                            <label class="aia-field">
                                @{{ labels.personality.never_do }}
                                <textarea rows="4" v-model="settings.never_do" maxlength="2000" :placeholder="labels.personality.never_do_hint" :disabled="! canEdit"></textarea>
                            </label>

                            <label class="aia-check">
                                <input type="checkbox" v-model="settings.disclose_ai" :disabled="! canEdit">
                                @{{ labels.personality.disclose }}
                            </label>

                            <div class="aia-actions" v-if="canEdit">
                                <button type="submit" class="aia-btn is-primary" :disabled="busy">@{{ busy ? labels.saving : labels.save }}</button>
                            </div>
                        </form>

                        <section class="aia-box aia-side">
                            <h2>@{{ labels.personality.preview }}</h2>

                            <div class="aia-chat" style="min-height:0">
                                <div class="aia-bubble is-in">@{{ labels.personality.preview_question }}</div>
                                <div class="aia-bubble is-out">@{{ labels.personality.previews[settings.tone] }}</div>
                            </div>
                        </section>
                    </div>

                    <!-- Conhecimento -->
                    <section class="aia-box" v-if="tab === 'knowledge'">
                        <h2>@{{ labels.knowledge.title }}</h2>
                        <p class="aia-sub">@{{ labels.knowledge.hint }}</p>

                        <form class="aia-note" v-if="canEdit" @submit.prevent="saveSource">
                            <div class="aia-actions" style="margin-top:0">
                                <button type="button" class="aia-chip" v-for="(name, key) in labels.knowledge.types" :key="key" :class="{ 'is-on': source.type === key }" :aria-pressed="source.type === key" @click="source.type = key">@{{ editing ? '' : '+ ' }}@{{ name }}</button>
                            </div>

                            <p class="aia-sub" style="margin-top:8px">@{{ labels.knowledge.help[source.type] }}</p>

                            <label class="aia-field">
                                @{{ labels.knowledge.title_labels[source.type] }}
                                <input type="text" v-model="source.title" maxlength="150" required>
                            </label>

                            <label class="aia-field">
                                @{{ labels.knowledge.content_labels[source.type] }}
                                <textarea rows="5" v-model="source.content" maxlength="10000" :placeholder="labels.knowledge.placeholders[source.type]" required></textarea>
                            </label>

                            <div class="aia-actions">
                                <button type="submit" class="aia-btn is-primary" :disabled="busy">@{{ busy ? labels.saving : (editing ? labels.save : labels.knowledge.save) }}</button>
                                <button type="button" class="aia-btn" v-if="editing" :disabled="busy" @click="resetSource">@{{ labels.cancel }}</button>
                            </div>
                        </form>

                        <p class="aia-sub" style="margin-top:12px">
                            @{{ format(labels.knowledge.usage, { used: state.knowledge.used, limit: state.knowledge.limit }) }}
                            <template v-if="state.knowledge.left"> @{{ format(labels.knowledge.left, { count: state.knowledge.left }) }}</template>
                        </p>

                        <div class="aia-scroll">
                            <table class="aia-table">
                                <thead>
                                    <tr>
                                        <th>@{{ labels.knowledge.source }}</th>
                                        <th>@{{ labels.knowledge.type }}</th>
                                        <th>@{{ labels.knowledge.in_use }}</th>
                                        <th v-if="canEdit"></th>
                                    </tr>
                                </thead>

                                <tbody>
                                    <tr v-for="item in state.sources" :key="item.id">
                                        <td>
                                            <strong>@{{ item.title }}</strong>
                                            <div class="aia-sub aia-pre">@{{ preview(item.content) }}</div>
                                        </td>
                                        <td>@{{ labels.knowledge.types[item.type] }}</td>
                                        <td>
                                            <button type="button" class="aia-btn" :aria-pressed="item.is_active" :disabled="busy || ! canEdit" @click="toggleSource(item)">@{{ item.is_active ? labels.knowledge.yes : labels.knowledge.no }}</button>
                                        </td>
                                        <td v-if="canEdit" style="white-space:nowrap">
                                            <button type="button" class="aia-btn" :disabled="busy" @click="editSource(item)">@{{ labels.edit }}</button>
                                            <button type="button" class="aia-btn is-danger" :disabled="busy" @click="removeSource(item)" style="margin-left:6px">@{{ labels.delete }}</button>
                                        </td>
                                    </tr>

                                    <tr v-if="! state.sources.length">
                                        <td colspan="4" class="aia-sub">@{{ labels.knowledge.empty }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <!-- Conexão de IA -->
                    <form class="aia-box" style="max-width:640px" v-if="tab === 'connection'" @submit.prevent="saveConnection" autocomplete="off">
                        <h2>@{{ labels.connection.title }}</h2>

                        <label class="aia-field">
                            @{{ labels.connection.provider }}
                            <select v-model="connection.provider" @change="providerChanged" :disabled="! canEdit">
                                <option v-for="(name, key) in labels.connection.providers" :key="key" :value="key">@{{ name }}</option>
                            </select>
                        </label>

                        <label class="aia-field">
                            @{{ labels.connection.key }}
                            <input type="password" v-model.trim="connection.api_key" @change="loadModels" autocomplete="new-password" :placeholder="state.agent.has_api_key ? labels.connection.key_saved : labels.connection.key_placeholder" :disabled="! canEdit">
                        </label>

                        <p class="aia-sub">@{{ labels.connection.key_hint }}</p>

                        <label class="aia-field">
                            @{{ labels.connection.model }}
                            <select v-model="connection.model" required :disabled="! canEdit">
                                <option value="" disabled>@{{ labels.connection.model_choose }}</option>
                                <optgroup :label="labels.connection.model_recommended" v-if="recommendedModels.length">
                                    <option v-for="id in recommendedModels" :key="id" :value="id">@{{ id }}</option>
                                </optgroup>
                                <optgroup :label="labels.connection.model_others" v-if="otherModels.length">
                                    <option v-for="id in otherModels" :key="id" :value="id">@{{ id }}</option>
                                </optgroup>
                            </select>
                        </label>

                        <p class="aia-sub">@{{ labels.connection.model_hint }}</p>

                        <template v-if="canEdit">
                            <p class="aia-sub" role="status" v-if="loadingModels">@{{ labels.connection.models_loading }}</p>
                            <p class="aia-sub" v-else-if="! canListModels">@{{ labels.connection.models_need_key }}</p>
                            <p class="aia-problem" role="status" v-else-if="modelsProblem">@{{ format(labels.connection.models_failed, { message: modelsProblem }) }}</p>
                            <div class="aia-actions" v-if="canListModels && ! loadingModels">
                                <button type="button" class="aia-btn" @click="loadModels">@{{ labels.connection.models_refresh }}</button>
                            </div>
                        </template>

                        <div class="aia-actions" v-if="canEdit">
                            <button type="submit" class="aia-btn is-primary" :disabled="busy">@{{ busy ? labels.saving : labels.save }}</button>
                            <button type="button" class="aia-btn" :disabled="busy" @click="ping">@{{ pinging ? labels.connection.testing : labels.connection.test }}</button>
                        </div>

                        <p class="aia-ok" role="status" v-if="pingResult && pingResult.ok">@{{ pingResult.message }}</p>
                        <p class="aia-problem" role="status" v-if="pingResult && ! pingResult.ok">@{{ pingResult.message }}</p>
                    </form>

                    <!-- Testar -->
                    <div class="aia-row" v-if="tab === 'test'">
                        <section class="aia-box aia-main">
                            <h2>@{{ labels.test.title }}</h2>
                            <p class="aia-sub">@{{ labels.test.hint }}</p>

                            <p class="aia-note">@{{ format(labels.playbook.in_use, { name: playbookName }) }}</p>

                            <div class="aia-chat">
                                <p class="aia-sub" v-if="! chat.length">@{{ labels.test.empty }}</p>

                                <template v-for="item in chat" :key="item.id">
                                    <div class="aia-bubble is-in">@{{ item.question }}</div>
                                    <div class="aia-bubble is-out">@{{ item.answer || labels.test.no_answer }}</div>
                                </template>
                            </div>

                            <form class="aia-actions" v-if="canEdit" @submit.prevent="ask">
                                <input type="text" v-model="ddd" inputmode="numeric" maxlength="2" :placeholder="labels.test.ddd" :aria-label="labels.test.ddd" style="width:130px">
                                <input type="text" v-model="message" maxlength="1000" :placeholder="labels.test.placeholder" style="flex:1" required>
                                <button type="submit" class="aia-btn is-primary" :disabled="asking || ! message.trim()">@{{ asking ? labels.test.sending : labels.test.send }}</button>
                                <button type="button" class="aia-btn" v-if="chat.length" :disabled="asking" @click="chat = []; last = null">@{{ labels.test.restart }}</button>
                            </form>

                            <p class="aia-sub" v-if="! state.checklist.connection">@{{ labels.test.not_connected }}</p>
                        </section>

                        <section class="aia-box aia-side" v-if="last">
                            <h2>@{{ labels.test.why }}</h2>

                            <div class="aia-label">@{{ labels.test.decision }}</div>
                            <strong>@{{ labels.actions[last.action] || last.action }}</strong>

                            <div class="aia-label">@{{ labels.test.reason }}</div>
                            <div class="aia-pre">@{{ last.reason || '—' }}</div>

                            <p class="aia-problem" v-if="last.error">@{{ last.error }}</p>

                            <div class="aia-label">@{{ labels.test.sources }}</div>
                            <div>@{{ last.sources_used.length ? last.sources_used.join(', ') : labels.test.none }}</div>

                            <div class="aia-label">@{{ labels.test.tokens }}</div>
                            <div>@{{ last.input_tokens ?? '—' }} / @{{ last.output_tokens ?? '—' }}</div>

                            <div class="aia-actions">
                                <button type="button" class="aia-btn" @click="open('knowledge')">@{{ labels.test.fix }}</button>
                            </div>
                        </section>
                    </div>

                    <!-- Playbooks -->
                    <form class="aia-box" style="max-width:760px" v-if="tab === 'playbook'" @submit.prevent="savePlaybook">
                        <p class="aia-sub">@{{ labels.playbook.hint }}</p>

                        <label class="aia-field" style="max-width:420px">
                            @{{ labels.playbook.choose }}
                            <select v-model="playbook.key" :disabled="! canEdit">
                                <option value="nenhum">@{{ labels.playbook.none }}</option>
                                <option v-for="(model, key) in labels.playbook.models" :key="key" :value="key">@{{ model.name }}</option>
                                <option value="proprio">@{{ labels.playbook.own }}</option>
                            </select>
                        </label>

                        <div class="aia-note" v-if="playbook.key === 'bant'">@{{ labels.playbook.bant_warning }}</div>

                        <template v-if="playbook.key === 'proprio'">
                            <div v-for="(step, index) in playbook.steps" :key="index">
                                <label class="aia-field">
                                    @{{ format(labels.playbook.step, { number: index + 1 }) }}
                                    <input type="text" v-model="step.title" maxlength="80" :disabled="! canEdit" required>
                                </label>
                                <label class="aia-field" style="margin-top:4px">
                                    <textarea rows="2" v-model="step.text" maxlength="500" :aria-label="labels.playbook.instruction" :placeholder="labels.playbook.instruction" :disabled="! canEdit" required></textarea>
                                </label>
                                <button type="button" class="aia-btn is-danger" v-if="canEdit" @click="playbook.steps.splice(index, 1)">@{{ labels.delete }}</button>
                            </div>
                        </template>

                        <ol v-else-if="playbook.key !== 'nenhum'">
                            <li v-for="step in labels.playbook.models[playbook.key].steps" :key="step.title" style="margin-top:8px"><strong>@{{ step.title }}</strong>: @{{ step.text }}</li>
                        </ol>

                        <div class="aia-note">@{{ labels.playbook.rule }}</div>

                        <div class="aia-actions" v-if="canEdit">
                            <button type="submit" class="aia-btn is-primary" :disabled="busy">@{{ busy ? labels.saving : labels.save }}</button>
                            <button type="button" class="aia-btn" v-if="playbook.key === 'proprio' && playbook.steps.length < 12" @click="playbook.steps.push({ title: '', text: '' })">@{{ labels.playbook.add }}</button>
                            <button type="button" class="aia-btn" v-if="playbook.key !== 'proprio' && playbook.key !== 'nenhum'" @click="duplicatePlaybook">@{{ labels.playbook.duplicate }}</button>
                        </div>
                    </form>

                    <!-- Histórico -->
                    <section class="aia-box" v-if="tab === 'history'">
                        <h2>@{{ labels.history.title }}</h2>

                        <div class="aia-scroll">
                            <table class="aia-table" style="min-width:820px">
                                <thead>
                                    <tr>
                                        <th>@{{ labels.history.at }}</th>
                                        <th>@{{ labels.history.question }}</th>
                                        <th>@{{ labels.history.answer }}</th>
                                        <th>@{{ labels.history.decision }}</th>
                                        <th>@{{ labels.history.reason }}</th>
                                        <th>@{{ labels.history.tokens }}</th>
                                    </tr>
                                </thead>

                                <tbody>
                                    <tr v-for="run in runs.data" :key="run.id">
                                        <td style="white-space:nowrap">@{{ run.at }}</td>
                                        <td class="aia-pre">@{{ run.question }}</td>
                                        <td class="aia-pre">@{{ run.answer || '—' }}</td>
                                        <td><strong>@{{ labels.actions[run.action] || run.action }}</strong></td>
                                        <td class="aia-pre">@{{ run.reason || '' }}<span class="aia-problem" style="display:block" v-if="run.error">@{{ run.error }}</span></td>
                                        <td style="white-space:nowrap">@{{ run.input_tokens ?? '—' }} / @{{ run.output_tokens ?? '—' }}</td>
                                    </tr>

                                    <tr v-if="! runs.data.length">
                                        <td colspan="6" class="aia-sub">@{{ labels.history.empty }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div class="aia-actions" v-if="runs.last_page > 1">
                            <button type="button" class="aia-btn" :disabled="busy || runs.current_page <= 1" @click="loadRuns(runs.current_page - 1)">@{{ labels.history.previous }}</button>
                            <span class="aia-sub">@{{ format(labels.history.page, { current: runs.current_page, last: runs.last_page }) }}</span>
                            <button type="button" class="aia-btn" :disabled="busy || runs.current_page >= runs.last_page" @click="loadRuns(runs.current_page + 1)">@{{ labels.history.next }}</button>
                        </div>
                    </section>
                </template>
            </div>
        </script>

        <script type="module">
            app.component('v-ai-agent', {
                template: '#v-ai-agent-template',

                props: {
                    sessions: { type: Array, required: true },
                    initial: { type: Object, default: null },
                    urls: { type: Object, required: true },
                    labels: { type: Object, required: true },
                    canEdit: { type: Boolean, default: false },
                    recommended: { type: Object, required: true },
                    sessionId: { type: Number, required: true },
                },

                data() {
                    return {
                        state: this.initial,
                        tab: 'overview',
                        busy: false,
                        problem: '',
                        notice: '',
                        settings: {},
                        playbook: { key: 'nenhum', steps: [] },
                        limits: { only_numbers: '', max_replies: 10 },
                        connection: {},
                        source: {},
                        editing: null,
                        pinging: false,
                        pingResult: null,
                        models: [],
                        modelsProblem: '',
                        loadingModels: false,
                        modelsRequest: 0,
                        message: '',
                        ddd: '',
                        asking: false,
                        chat: [],
                        last: null,
                        runs: { data: [], current_page: 1, last_page: 1 },
                    };
                },

                created() {
                    if (this.state) {
                        this.fillForms();
                        this.resetSource();
                    }
                },

                computed: {
                    playbookName() {
                        const key = this.state.agent.playbook;

                        return this.labels.playbook.models[key]?.name || (key === 'proprio' ? this.labels.playbook.own : this.labels.playbook.none);
                    },

                    canListModels() {
                        const agent = this.state.agent;

                        return !! this.connection.api_key || (agent.has_api_key && this.connection.provider === agent.provider);
                    },

                    // While the provider's list has not been read, every recommended model is offered.
                    recommendedModels() {
                        const ids = this.recommended[this.connection.provider] || [];

                        return this.models.length ? ids.filter(id => this.models.includes(id)) : ids;
                    },

                    // The chosen model stays selectable even when no list has it.
                    otherModels() {
                        const others = this.models.filter(id => ! this.recommendedModels.includes(id));
                        const current = this.connection.model;

                        return current && ! others.includes(current) && ! this.recommendedModels.includes(current) ? [current, ...others] : others;
                    },

                    steps() {
                        const status = this.labels.overview.status;
                        const check = this.state.checklist;

                        return [
                            { tab: 'connection', done: check.connection, status: check.connection ? status.done : status.connection_missing },
                            { tab: 'personality', done: check.personality, status: check.personality ? status.done : status.personality_missing },
                            { tab: 'knowledge', done: check.knowledge > 0, status: check.knowledge ? this.format(status.knowledge_count, { count: check.knowledge }) : status.knowledge_missing },
                            { tab: 'test', done: check.test, status: check.test ? status.done : status.test_missing },
                        ].map(step => ({ ...step, title: this.labels.overview.steps[step.tab] }));
                    },
                },

                methods: {
                    format(text, params) {
                        return Object.keys(params).reduce((result, key) => result.split(':' + key).join(params[key]), text);
                    },

                    preview(text) {
                        return text.length > 160 ? text.slice(0, 160) + '…' : text;
                    },

                    pickSession(id) {
                        window.location.href = this.urls.page + '?session=' + encodeURIComponent(id);
                    },

                    open(tab) {
                        this.tab = tab;
                        this.problem = '';
                        this.notice = '';

                        if (tab === 'connection' && ! this.models.length) {
                            this.loadModels();
                        }

                        if (tab === 'history') {
                            this.loadRuns(1);
                        }
                    },

                    fillForms() {
                        const agent = this.state.agent;

                        this.settings = { name: agent.name || '', tone: agent.tone, sells: agent.sells || '', goal: agent.goal || '', never_do: agent.never_do || '', disclose_ai: agent.disclose_ai };
                        this.limits = { only_numbers: agent.only_numbers || '', max_replies: agent.max_replies };
                        this.playbook = { key: agent.playbook, steps: agent.playbook_steps.map(step => ({ ...step })) };
                        this.connection = { provider: agent.provider, model: agent.model || '', api_key: '' };
                    },

                    saveLimits() {
                        this.send(() => this.$axios.put(this.urls.settings, this.limits), () => this.fillForms());
                    },

                    // The list on screen goes along, so turning it on never ignores a number just typed.
                    setMode(mode) {
                        if (mode === this.state.agent.mode) {
                            return;
                        }

                        const overview = this.labels.overview;

                        if (mode === 'automatico' && ! confirm(this.limits.only_numbers.trim() ? overview.confirm_list : overview.confirm_all)) {
                            return;
                        }

                        this.send(() => this.$axios.put(this.urls.settings, { mode, ...this.limits }), () => this.fillForms());
                    },

                    savePlaybook() {
                        const data = { playbook: this.playbook.key };

                        if (data.playbook === 'proprio') {
                            data.playbook_steps = this.playbook.steps;
                        }

                        // A test conversation led by the old steps says nothing about the new ones.
                        this.send(() => this.$axios.put(this.urls.settings, data), () => {
                            this.fillForms();
                            this.chat = [];
                            this.last = null;
                        });
                    },

                    duplicatePlaybook() {
                        if (this.playbook.steps.length && ! confirm(this.labels.playbook.replace)) {
                            return;
                        }

                        this.playbook = { key: 'proprio', steps: this.labels.playbook.models[this.playbook.key].steps.map(step => ({ ...step })) };
                    },

                    async send(request, done) {
                        this.busy = true;
                        this.problem = '';
                        this.notice = '';

                        try {
                            const { data } = await request();

                            this.state = data;
                            this.notice = this.labels.saved;

                            if (done) {
                                done();
                            }
                        } catch (error) {
                            this.problem = this.errorOf(error);
                        } finally {
                            this.busy = false;
                        }
                    },

                    errorOf(error) {
                        const errors = error.response?.data?.errors;

                        if (errors) {
                            return Object.values(errors).flat().join(' ');
                        }

                        return error.response?.data?.message || this.labels.error;
                    },

                    saveSettings() {
                        this.send(() => this.$axios.put(this.urls.settings, this.settings), () => this.fillForms());
                    },

                    saveConnection() {
                        this.pingResult = null;
                        this.send(() => this.$axios.put(this.urls.connection, this.connection), () => this.fillForms());
                    },

                    async ping() {
                        this.pinging = true;
                        this.busy = true;
                        this.pingResult = null;

                        try {
                            const { data } = await this.$axios.post(this.urls.ping, this.connection);

                            this.pingResult = { ok: true, message: data.message };
                        } catch (error) {
                            this.pingResult = { ok: false, message: this.errorOf(error) };
                        } finally {
                            this.pinging = false;
                            this.busy = false;
                        }
                    },

                    providerChanged() {
                        const agent = this.state.agent;

                        this.models = [];
                        this.modelsProblem = '';
                        this.pingResult = null;
                        this.connection.api_key = '';
                        this.connection.model = this.connection.provider === agent.provider ? (agent.model || '') : '';
                        this.loadModels();
                    },

                    async loadModels() {
                        // A newer call (other key or provider) makes the answer of an older one useless.
                        const request = ++this.modelsRequest;

                        this.models = [];
                        this.modelsProblem = '';
                        this.loadingModels = false;

                        if (! this.canEdit || ! this.canListModels) {
                            return;
                        }

                        this.loadingModels = true;

                        try {
                            const { data } = await this.$axios.post(this.urls.models, { provider: this.connection.provider, api_key: this.connection.api_key });

                            if (request === this.modelsRequest) {
                                this.models = data.models;
                            }
                        } catch (error) {
                            if (request === this.modelsRequest) {
                                this.modelsProblem = this.errorOf(error);
                            }
                        } finally {
                            if (request === this.modelsRequest) {
                                this.loadingModels = false;
                            }
                        }
                    },

                    resetSource() {
                        this.editing = null;
                        this.source = { type: this.source.type || 'texto', title: '', content: '' };
                    },

                    editSource(item) {
                        this.editing = item.id;
                        this.source = { type: item.type, title: item.title, content: item.content };
                    },

                    sourceUrl(id) {
                        return this.urls.source.replace('__ID__', id);
                    },

                    saveSource() {
                        const request = this.editing
                            ? () => this.$axios.put(this.sourceUrl(this.editing), this.source)
                            : () => this.$axios.post(this.urls.sources, this.source);

                        this.send(request, () => this.resetSource());
                    },

                    toggleSource(item) {
                        this.send(() => this.$axios.put(this.sourceUrl(item.id), { is_active: ! item.is_active }));
                    },

                    removeSource(item) {
                        if (! window.confirm(this.labels.confirm)) {
                            return;
                        }

                        this.send(() => this.$axios.delete(this.sourceUrl(item.id)), () => {
                            if (this.editing === item.id) {
                                this.resetSource();
                            }
                        });
                    },

                    async ask() {
                        const message = this.message.trim();

                        if (! message) {
                            return;
                        }

                        this.asking = true;
                        this.problem = '';

                        try {
                            // A run without an answer still counts as the customer's turn.
                            const history = this.chat.flatMap(run => [
                                { role: 'cliente', text: run.question },
                                ...(run.answer ? [{ role: 'agente', text: run.answer }] : []),
                            ]).slice(-20);

                            const { data } = await this.$axios.post(this.urls.test, { message, history, ddd: /^\d{2}$/.test(this.ddd) ? this.ddd : null });

                            this.chat.push(data.run);
                            this.last = data.run;
                            this.state = data.state;
                            this.message = '';
                        } catch (error) {
                            this.problem = this.errorOf(error);
                        } finally {
                            this.asking = false;
                        }
                    },

                    async loadRuns(page) {
                        this.busy = true;

                        try {
                            const { data } = await this.$axios.get(this.urls.runs, { params: { page } });

                            this.runs = data;
                        } catch (error) {
                            this.problem = this.errorOf(error);
                        } finally {
                            this.busy = false;
                        }
                    },
                },
            });
        </script>
    @endPushOnce
</x-admin::layouts>
