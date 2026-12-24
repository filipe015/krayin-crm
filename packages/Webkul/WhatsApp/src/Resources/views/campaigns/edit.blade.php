<x-admin::layouts>
    <x-slot:title>
        @lang('whatsapp::app.campaigns.title')
    </x-slot>

    <x-whatsapp::hub>
    <v-whatsapp-campaign-editor
        :urls="{{ Illuminate\Support\Js::from($urls) }}"
        :labels="{{ Illuminate\Support\Js::from(trans('whatsapp::app.campaigns')) }}"
        :initial="{{ Illuminate\Support\Js::from($campaign) }}"
        :defaults="{{ Illuminate\Support\Js::from($defaults) }}"
        :options="{{ Illuminate\Support\Js::from($options) }}"
    >
        <div class="p-6 text-sm text-gray-500">@lang('whatsapp::app.campaigns.loading')</div>
    </v-whatsapp-campaign-editor>
    </x-whatsapp::hub>

    @pushOnce('scripts')
        {{-- Here, not in the page body: the Vue app root drops <style> tags. --}}
        @include('whatsapp::campaigns.styles')

        <script type="text/x-template" id="v-whatsapp-campaign-editor-template">
            <div class="cp">
                <div class="cp-head">
                    <h1>@{{ form.id ? labels.editor.title_edit : labels.editor.title_new }}</h1>
                    <a class="cp-btn" :href="urls.index">@{{ labels.actions.back }}</a>
                </div>

                <div class="cp-card">
                    <label class="cp-field">@{{ labels.editor.name }}<input type="text" v-model="form.name" maxlength="120"></label>
                </div>

                {{-- 1. Audience --}}
                <div class="cp-card">
                    <h2>@{{ labels.editor.audience }}</h2>
                    <p class="cp-muted">@{{ labels.editor.audience_hint }}</p>

                    <div class="cp-row">
                        <label class="cp-field">
                            @{{ labels.editor.pipeline }}
                            <select v-model="form.filters.pipeline_id" @change="form.filters.stage_ids = []">
                                <option :value="null">@{{ labels.editor.any }}</option>
                                <option v-for="pipeline in options.pipelines" :key="pipeline.id" :value="pipeline.id">@{{ pipeline.name }}</option>
                            </select>
                        </label>

                        <div class="cp-field">
                            @{{ labels.editor.ddd }}
                            <select v-model="form.filters.ddd_mode">
                                <option :value="null">@{{ labels.editor.ddd_none }}</option>
                                <option value="only">@{{ labels.editor.ddd_only }}</option>
                                <option value="except">@{{ labels.editor.ddd_except }}</option>
                            </select>
                            <input type="text" v-if="form.filters.ddd_mode" v-model="dddText" :placeholder="labels.editor.ddd_placeholder">
                        </div>
                    </div>

                    <div class="cp-field" v-if="stages.length">
                        @{{ labels.editor.stages }}
                        <div class="cp-choices">
                            <label v-for="stage in stages" :key="stage.id"><input type="checkbox" :value="stage.id" v-model="form.filters.stage_ids"> @{{ stage.name }}</label>
                        </div>
                    </div>

                    <div class="cp-row">
                        <div class="cp-field" v-if="options.tags.length">
                            @{{ labels.editor.tags }}
                            <div class="cp-choices">
                                <label v-for="tag in options.tags" :key="tag.id"><input type="checkbox" :value="tag.id" v-model="form.filters.tag_ids"> @{{ tag.name }}</label>
                            </div>
                        </div>

                        <div class="cp-field" v-if="options.sources.length">
                            @{{ labels.editor.sources }}
                            <div class="cp-choices">
                                <label v-for="source in options.sources" :key="source.id"><input type="checkbox" :value="source.id" v-model="form.filters.source_ids"> @{{ source.name }}</label>
                            </div>
                        </div>
                    </div>

                    <div class="cp-field" v-if="options.lost_reasons.length">
                        @{{ labels.editor.lost_reasons }}
                        <div class="cp-choices">
                            <label v-for="reason in options.lost_reasons" :key="reason"><input type="checkbox" :value="reasonKey(reason)" v-model="form.filters.lost_reasons"> @{{ reason }}</label>
                        </div>
                    </div>

                    <div>
                        <label class="cp-check"><input type="checkbox" v-model="form.exclude_active"> @{{ labels.editor.exclude_active }}</label>
                        <p class="cp-muted">@{{ labels.editor.exclude_active_hint }}</p>
                    </div>

                    <div class="cp-actions">
                        <button type="button" class="cp-btn" :disabled="busy || ! form.name.trim()" @click="refreshAudience">@{{ labels.actions.refresh }}</button>
                        <span class="cp-muted" v-if="! form.name.trim()">@{{ labels.editor.save_first }}</span>
                    </div>

                    <p class="cp-muted" v-if="! stats">@{{ labels.editor.audience_empty }}</p>

                    <div class="cp-stats" v-if="stats">
                        <div class="cp-stat" v-for="key in statKeys" :key="key">
                            <strong>@{{ stats[key] || 0 }}</strong>
                            <span class="cp-muted">@{{ labels.editor.stats[key] }}</span>
                        </div>
                    </div>

                    <div v-if="stats && form.id">
                        <div class="cp-row">
                            <label class="cp-field">@{{ labels.editor.people }}<input type="search" v-model="search" :placeholder="labels.actions.search" @input="searchLater"></label>
                        </div>

                        <table class="cp-table">
                            <thead>
                                <tr>
                                    <th>@{{ labels.columns.person }}</th>
                                    <th>@{{ labels.columns.phone }}</th>
                                    <th>@{{ labels.columns.lead }}</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="person in people.items" :key="person.id">
                                    <td>@{{ person.name || '—' }}</td>
                                    <td>@{{ person.phone }}</td>
                                    <td>@{{ person.lead_title || '—' }}</td>
                                    <td>
                                        <button type="button" class="cp-btn is-small" v-if="person.status !== 'removed'" :disabled="busy" @click="toggle(person, true)">@{{ labels.actions.remove }}</button>
                                        <button type="button" class="cp-btn is-small" v-else :disabled="busy" @click="toggle(person, false)">@{{ labels.actions.restore }}</button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>

                        <div class="cp-actions" v-if="people.last_page > 1">
                            <button type="button" class="cp-btn is-small" :disabled="people.page <= 1" @click="loadPeople(people.page - 1)">@{{ labels.actions.previous }}</button>
                            <span class="cp-muted">@{{ people.page }} / @{{ people.last_page }}</span>
                            <button type="button" class="cp-btn is-small" :disabled="people.page >= people.last_page" @click="loadPeople(people.page + 1)">@{{ labels.actions.next }}</button>
                        </div>
                    </div>
                </div>

                {{-- 2. Sequence --}}
                <div class="cp-card">
                    <h2>@{{ labels.editor.sequence }}</h2>
                    <p class="cp-muted">@{{ labels.editor.sequence_hint }}</p>

                    <p class="cp-muted" v-if="! form.session_id">@{{ labels.editor.pick_number_first }}</p>
                    <div class="cp-alert" v-if="templatesProblem">@{{ templatesProblem }}</div>

                    <div class="cp-card" v-for="(step, index) in form.steps" :key="index">
                        <div class="cp-head">
                            <strong>@{{ labels.editor.step.replace(':number', index + 1) }}</strong>
                            <button type="button" class="cp-btn is-small" @click="form.steps.splice(index, 1)">@{{ labels.actions.remove_step }}</button>
                        </div>

                        <div class="cp-row">
                            <label class="cp-field">
                                @{{ labels.editor.template }}
                                <select :value="templateKey(step)" @change="pickTemplate(step, $event.target.value)">
                                    <option value="">@{{ labels.editor.pick_template }}</option>
                                    <option v-if="step.name && ! templateOf(step)" :value="templateKey(step)">@{{ step.name }} (@{{ step.language }})</option>
                                    <option v-for="template in templates" :key="templateKey(template)" :value="templateKey(template)">@{{ template.name }} (@{{ template.language }})</option>
                                </select>
                            </label>

                            <label class="cp-field" v-if="index > 0">
                                @{{ labels.editor.delay }}
                                <input type="number" min="1" max="60" v-model.number="step.delay_days">
                            </label>
                        </div>

                        <template v-if="templateOf(step)">
                            <div class="cp-field">
                                @{{ labels.editor.preview }}
                                <div class="cp-preview">@{{ preview(templateOf(step)) }}</div>
                            </div>
                            <div class="cp-warn" v-if="! templateOf(step).mapped">@{{ labels.editor.unmapped }}</div>
                        </template>
                    </div>

                    <div>
                        <button type="button" class="cp-btn" v-if="form.steps.length < options.max_steps" @click="addStep">@{{ labels.actions.add_step }}</button>
                    </div>
                </div>

                {{-- 3. Pace --}}
                <div class="cp-card">
                    <h2>@{{ labels.editor.pace }}</h2>

                    <div class="cp-row">
                        <label class="cp-field">
                            @{{ labels.editor.number }}
                            <select v-model="form.session_id" @change="loadTemplates">
                                <option :value="null">@{{ labels.editor.pick_number }}</option>
                                <option v-for="session in options.sessions" :key="session.id" :value="session.id">@{{ session.name }} @{{ session.online ? '' : labels.editor.offline }}</option>
                            </select>
                        </label>

                        <label class="cp-field">
                            @{{ labels.editor.daily_cap }}
                            <input type="number" min="1" max="1000" v-model.number="form.daily_cap">
                        </label>
                    </div>
                    <p class="cp-muted">@{{ labels.editor.daily_cap_hint }}</p>

                    <div class="cp-row">
                        <label class="cp-field">@{{ labels.editor.window }} — @{{ labels.editor.window_from }}<input type="time" v-model="form.window_start"></label>
                        <label class="cp-field">@{{ labels.editor.window_to }}<input type="time" v-model="form.window_end"></label>
                    </div>

                    <label class="cp-field">@{{ labels.editor.optout_text }}<input type="text" v-model="form.optout_text" maxlength="60"></label>
                    <p class="cp-muted">@{{ labels.editor.optout_hint }}</p>
                </div>

                <div class="cp-ok" v-if="saved">@{{ labels.editor.saved }}</div>
                <div class="cp-alert" v-if="problem">@{{ problem }}</div>

                <div class="cp-actions">
                    <button type="button" class="cp-btn" :disabled="busy || ! form.name.trim()" @click="save">@{{ labels.actions.save }}</button>
                    <button type="button" class="cp-btn is-primary" :disabled="busy || ! canStart" @click="start">@{{ labels.actions.start }}</button>
                    <button type="button" class="cp-btn is-danger" v-if="form.id" :disabled="busy" @click="destroy">@{{ labels.actions.delete }}</button>
                </div>
            </div>
        </script>

        <script type="module">
            app.component('v-whatsapp-campaign-editor', {
                template: '#v-whatsapp-campaign-editor-template',

                props: {
                    urls: { type: Object, required: true },
                    labels: { type: Object, required: true },
                    initial: { type: Object, default: null },
                    defaults: { type: Object, required: true },
                    options: { type: Object, required: true },
                },

                data() {
                    const source = this.initial || this.defaults;
                    const form = JSON.parse(JSON.stringify({ id: null, ...source }));

                    return {
                        form,
                        dddText: (form.filters.ddds || []).join(', '),
                        stats: this.initial ? this.initial.audience : null,
                        statKeys: ['eligible', 'matched', 'no_phone', 'opted_out', 'other_campaign', 'active_lead', 'removed'],
                        templates: [],
                        templatesProblem: '',
                        people: { items: [], page: 1, last_page: 1 },
                        search: '',
                        searchTimer: null,
                        busy: false,
                        saved: false,
                        problem: '',
                    };
                },

                computed: {
                    stages() {
                        return this.options.pipelines.find(pipeline => pipeline.id === this.form.filters.pipeline_id)?.stages ?? [];
                    },

                    canStart() {
                        return this.form.name.trim() && this.form.session_id && this.form.steps.length && this.form.steps.every(step => step.name);
                    },
                },

                mounted() {
                    if (this.form.session_id) {
                        this.loadTemplates();
                    }

                    if (this.form.id && this.stats) {
                        this.loadPeople(1);
                    }
                },

                methods: {
                    url(name, recipientId = null) {
                        return this.urls[name].replace('__ID__', this.form.id).replace('__RID__', recipientId);
                    },

                    message(error) {
                        const body = error.response && error.response.data;

                        return (body && (body.message || Object.values(body.errors || {}).flat()[0])) || this.labels.error;
                    },

                    reasonKey(reason) {
                        return String(reason).trim().toLowerCase();
                    },

                    payload() {
                        const filters = { ...this.form.filters, ddds: this.dddText.split(/[^0-9]+/).filter(ddd => ddd.length === 2) };

                        return {
                            name: this.form.name,
                            session_id: this.form.session_id,
                            filters,
                            exclude_active: this.form.exclude_active,
                            steps: this.form.steps.filter(step => step.name).map(step => ({ name: step.name, language: step.language, delay_days: step.delay_days || 1 })),
                            daily_cap: this.form.daily_cap,
                            window_start: this.form.window_start,
                            window_end: this.form.window_end,
                            optout_text: this.form.optout_text,
                        };
                    },

                    async save() {
                        this.busy = true;
                        this.saved = false;
                        this.problem = '';

                        try {
                            const response = this.form.id
                                ? await this.$axios.put(this.url('update'), this.payload())
                                : await this.$axios.post(this.urls.store, this.payload());

                            if (! this.form.id) {
                                this.form.id = response.data.data.id;
                                window.history.replaceState({}, '', this.url('edit'));
                            }

                            this.saved = true;

                            return true;
                        } catch (error) {
                            this.problem = this.message(error);

                            return false;
                        } finally {
                            this.busy = false;
                        }
                    },

                    async refreshAudience() {
                        if (! await this.save()) {
                            return;
                        }

                        this.busy = true;

                        try {
                            const response = await this.$axios.post(this.url('audience'), { filters: this.payload().filters, exclude_active: this.form.exclude_active });

                            this.stats = response.data.data;
                            await this.loadPeople(1);
                        } catch (error) {
                            this.problem = this.message(error);
                        } finally {
                            this.busy = false;
                        }
                    },

                    async loadPeople(page) {
                        try {
                            const response = await this.$axios.get(this.url('recipients'), { params: { page, search: this.search } });

                            this.people = { items: response.data.data, page: response.data.meta.page, last_page: response.data.meta.last_page };
                        } catch (error) {
                            this.problem = this.message(error);
                        }
                    },

                    searchLater() {
                        clearTimeout(this.searchTimer);
                        this.searchTimer = setTimeout(() => this.loadPeople(1), 400);
                    },

                    async toggle(person, remove) {
                        this.busy = true;

                        try {
                            await this.$axios.post(this.url(remove ? 'remove' : 'restore', person.id));

                            person.status = remove ? 'removed' : 'pending';
                            this.stats.eligible += remove ? -1 : 1;
                            this.stats.removed = (this.stats.removed || 0) + (remove ? 1 : -1);
                        } catch (error) {
                            this.problem = this.message(error);
                        } finally {
                            this.busy = false;
                        }
                    },

                    async loadTemplates() {
                        this.templates = [];
                        this.templatesProblem = '';

                        if (! this.form.session_id) {
                            return;
                        }

                        try {
                            const response = await this.$axios.get(this.urls.templates, { params: { session_id: this.form.session_id } });

                            this.templates = response.data.data;
                        } catch (error) {
                            this.templatesProblem = this.message(error);
                        }
                    },

                    templateKey(item) {
                        return item.name ? item.name + '|' + item.language : '';
                    },

                    templateOf(step) {
                        return this.templates.find(template => template.name === step.name && template.language === step.language) || null;
                    },

                    pickTemplate(step, key) {
                        const template = this.templates.find(item => this.templateKey(item) === key);

                        step.name = template ? template.name : '';
                        step.language = template ? template.language : '';
                    },

                    preview(template) {
                        return template.body.replace(/\{\{(\d+)\}\}/g, (match, number) => {
                            const source = template.sources[Number(number) - 1];

                            return source ? '[' + source + ']' : match;
                        });
                    },

                    addStep() {
                        this.form.steps.push({ name: '', language: '', delay_days: this.form.steps.length ? 2 : 0 });
                    },

                    async start() {
                        if (! await this.save()) {
                            return;
                        }

                        if (! this.stats) {
                            await this.refreshAudience();
                        }

                        if (! this.stats) {
                            return;
                        }

                        if (! window.confirm(this.labels.confirm_start.replace(':count', this.stats.eligible))) {
                            return;
                        }

                        this.busy = true;
                        this.problem = '';

                        try {
                            await this.$axios.post(this.url('start'), { expected: this.stats.eligible });

                            window.location.href = this.url('show');
                        } catch (error) {
                            if (error.response && error.response.status === 409 && error.response.data.audience) {
                                this.stats = error.response.data.audience;
                                await this.loadPeople(1);
                            }

                            this.problem = this.message(error);
                            this.busy = false;
                        }
                    },

                    async destroy() {
                        if (! window.confirm(this.labels.confirm_delete)) {
                            return;
                        }

                        this.busy = true;

                        try {
                            await this.$axios.delete(this.url('delete'));

                            window.location.href = this.urls.index;
                        } catch (error) {
                            this.problem = this.message(error);
                            this.busy = false;
                        }
                    },
                },
            });
        </script>
    @endPushOnce
</x-admin::layouts>
