<x-admin::layouts>
    <x-slot:title>
        @lang('whatsapp::app.ads_connections.title')
    </x-slot>

    <v-ad-connections
        :urls="{{ Illuminate\Support\Js::from($urls) }}"
        :labels="{{ Illuminate\Support\Js::from(trans('whatsapp::app.ads_connections')) }}"
        :initial="{{ Illuminate\Support\Js::from($connections) }}"
        :login="{{ Illuminate\Support\Js::from($login) }}"
    >
        <div class="p-6 text-sm text-gray-500">@lang('whatsapp::app.agenda.loading')</div>
    </v-ad-connections>

    @pushOnce('scripts')
        <style>
            .adc{--d-bg:#fff;--d-fg:#111827;--d-muted:#6b7280;--d-border:#e5e7eb;--d-soft:#f3f4f6;--d-accent:#0e90d9;--d-bad:#dc2626;--d-good:#059669;display:flex;flex-direction:column;gap:16px;max-width:880px;color:var(--d-fg);font-size:14px}
            .dark .adc{--d-bg:#111827;--d-fg:#e5e7eb;--d-muted:#9ca3af;--d-border:#1f2937;--d-soft:#1f2937}
            .adc *{box-sizing:border-box}
            .adc h1{margin:0;font-size:20px;font-weight:700}
            .adc h2{margin:0 0 4px;font-size:15px;font-weight:600}
            .adc-head{display:flex;gap:12px;flex-wrap:wrap;align-items:center;justify-content:space-between}
            .adc-sub{margin:2px 0 0;font-size:12px;color:var(--d-muted)}
            .adc-box{padding:16px 18px;border:1px solid var(--d-border);border-radius:10px;background:var(--d-bg)}
            .adc-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(240px,100%),1fr));gap:12px;margin-top:12px}
            .adc-field{display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;color:var(--d-muted)}
            .adc-field input,.adc-field select,.adc select{padding:8px 10px;border:1px solid var(--d-border);border-radius:6px;background:var(--d-bg);color:var(--d-fg);font:inherit;font-weight:400}
            .adc-wide{grid-column:1/-1}
            .adc select,.adc input{max-width:100%;min-width:0}
            .adc-actions{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:12px}
            .adc-btn{padding:7px 12px;border:1px solid var(--d-border);border-radius:6px;background:var(--d-bg);color:inherit;font:inherit;font-size:13px;cursor:pointer}
            .adc-btn.is-primary{border-color:var(--d-accent);background:var(--d-accent);color:#fff}
            .adc-btn.is-danger{color:var(--d-bad)}
            .adc-btn:disabled{opacity:.5;cursor:default}
            .adc-status{display:inline-block;padding:2px 8px;border-radius:99px;background:var(--d-soft);font-size:12px;font-weight:600}
            .adc-status.is-ok{color:var(--d-good)}
            .adc-status.is-error{color:var(--d-bad)}
            .adc-problem{margin:10px 0 0;font-size:13px;color:var(--d-bad);overflow-wrap:anywhere}
            .adc ol{margin:8px 0 0;padding-left:18px;font-size:13px;color:var(--d-muted);list-style:decimal}
            .adc ol li{margin-bottom:3px}
            .adc-choice{display:flex;gap:10px;align-items:center;padding:8px 0;border-bottom:1px solid var(--d-border);font-size:13px;cursor:pointer}
            .adc-choice input{width:16px;height:16px;flex:none;accent-color:var(--d-accent)}
        </style>

        <script type="text/x-template" id="v-ad-connections-template">
            <div class="adc">
                <div class="adc-head">
                    <div>
                        <h1>@{{ labels.title }}</h1>
                        <p class="adc-sub">@{{ labels.subtitle }}</p>
                    </div>

                    <a class="adc-btn" :href="urls.back">@{{ labels.back }}</a>
                </div>

                <p class="adc-problem" v-if="problem">@{{ problem }}</p>

                <section class="adc-box" v-for="item in connections" :key="item.id">
                    <div class="adc-head">
                        <div>
                            <h2>@{{ item.name || ('act_' + item.account_id) }}</h2>
                            <p class="adc-sub">act_@{{ item.account_id }}</p>
                        </div>

                        <span class="adc-status" :class="{ 'is-ok': state(item) === 'ok', 'is-error': state(item) === 'error' }">@{{ labels.states[state(item)] }}</span>
                    </div>

                    <p class="adc-sub" style="margin-top:8px">
                        <template v-if="item.last_synced_at">@{{ labels.last_sync }} @{{ item.last_synced_at }} · @{{ item.last_rows }} @{{ labels.rows }}</template>
                        <template v-else>@{{ state(item) === 'waiting' || state(item) === 'running' ? labels.first_round : labels.never }}</template>
                    </p>

                    <p class="adc-problem" v-if="item.last_error">@{{ item.last_error }}</p>

                    <div class="adc-actions">
                        <button type="button" class="adc-btn" :disabled="busy || ! item.is_active" @click="sync(item, 3)">@{{ labels.sync_now }}</button>
                        <button type="button" class="adc-btn" :disabled="busy || ! item.is_active" @click="sync(item, 180)">@{{ labels.history }}</button>
                        <button type="button" class="adc-btn" :disabled="busy" @click="change(item, { is_active: ! item.is_active })">@{{ item.is_active ? labels.pause : labels.resume }}</button>
                        <button type="button" class="adc-btn is-danger" :disabled="busy" @click="remove(item)">@{{ labels.remove }}</button>

                        <select :value="item.funnel_rule" :disabled="busy" :aria-label="labels.funnel_rule" @change="change(item, { funnel_rule: $event.target.value })">
                            <option v-for="(name, rule) in labels.rules" :key="rule" :value="rule">@{{ name }}</option>
                        </select>
                    </div>
                </section>

                <section class="adc-box" v-if="login.ready">
                    <h2>@{{ labels.connect }}</h2>
                    <p class="adc-sub">@{{ offered ? labels.fb_choose : labels.fb_hint }}</p>

                    <div class="adc-actions" v-if="! offered">
                        <button type="button" class="adc-btn is-primary" :disabled="busy" @click="startLogin">@{{ busy ? labels.fb_waiting : labels.fb_button }}</button>
                    </div>

                    <form v-else @submit.prevent="choose">
                        <label class="adc-choice" v-for="account in offered" :key="account.account_id">
                            <input type="checkbox" :value="account.account_id" v-model="chosen">

                            <span>
                                <strong>@{{ account.name || ('act_' + account.account_id) }}</strong>
                                <span class="adc-sub" style="display:block">act_@{{ account.account_id }}<template v-if="account.currency"> · @{{ account.currency }}</template><template v-if="account.connected"> · @{{ labels.fb_connected }}</template></span>
                            </span>
                        </label>

                        <div class="adc-grid">
                            <label class="adc-field adc-wide">
                                @{{ labels.funnel_rule }}
                                <select v-model="rule">
                                    <option v-for="(name, key) in labels.rules" :key="key" :value="key">@{{ name }}</option>
                                </select>
                            </label>
                        </div>

                        <div class="adc-actions">
                            <button type="submit" class="adc-btn is-primary" :disabled="busy || ! chosen.length">@{{ labels.fb_confirm }}</button>
                            <button type="button" class="adc-btn" :disabled="busy" @click="offered = null">@{{ labels.fb_cancel }}</button>
                        </div>
                    </form>

                    <p class="adc-problem" v-if="refusal">@{{ refusal }}</p>
                </section>

                <!-- Without the Facebook login configured in this installation, the account can still be connected by hand. -->
                <section class="adc-box" v-else>
                    <h2>@{{ labels.connect }}</h2>
                    <p class="adc-sub">@{{ labels.fb_unavailable }}</p>
                    <p class="adc-sub">@{{ labels.connect_hint }}</p>

                    <ol>
                        <li v-for="step in labels.steps" :key="step">@{{ step }}</li>
                    </ol>

                    <form @submit.prevent="connect" autocomplete="off">
                        <div class="adc-grid">
                            <label class="adc-field">
                                @{{ labels.account_id }}
                                <input type="text" v-model.trim="form.account_id" placeholder="act_1234567890" required>
                            </label>

                            <label class="adc-field">
                                @{{ labels.token }}
                                <input type="password" v-model.trim="form.access_token" autocomplete="new-password" required>
                            </label>

                            <label class="adc-field adc-wide">
                                @{{ labels.funnel_rule }}
                                <select v-model="form.funnel_rule">
                                    <option v-for="(name, rule) in labels.rules" :key="rule" :value="rule">@{{ name }}</option>
                                </select>
                            </label>
                        </div>

                        <p class="adc-problem" v-if="refusal">@{{ refusal }}</p>

                        <div class="adc-actions">
                            <button type="submit" class="adc-btn is-primary" :disabled="busy">@{{ busy ? labels.checking : labels.save }}</button>
                        </div>
                    </form>
                </section>
            </div>
        </script>

        <script type="module">
            app.component('v-ad-connections', {
                template: '#v-ad-connections-template',

                props: {
                    urls: { type: Object, required: true },
                    labels: { type: Object, required: true },
                    initial: { type: Array, required: true },
                    login: { type: Object, required: true },
                },

                data() {
                    return { connections: this.initial, form: { account_id: '', access_token: '', funnel_rule: 'objective' }, busy: false, problem: '', refusal: '', timer: null, offered: null, chosen: [], rule: 'objective' };
                },

                mounted() {
                    // Loaded ahead so the click opens Meta's window right away (a late one is blocked as a pop-up).
                    if (this.login.ready) {
                        this.loadFacebookSdk().catch(() => {});
                    }

                    // While a round is waiting or running, the cards follow it.
                    this.timer = setInterval(() => {
                        if (this.connections.some(item => ['waiting', 'running'].includes(this.state(item)))) {
                            this.refresh();
                        }
                    }, 5000);
                },

                beforeUnmount() {
                    clearInterval(this.timer);
                },

                methods: {
                    state(item) {
                        if (! item.is_active) {
                            return 'paused';
                        }

                        if (item.status === 'running') {
                            return 'running';
                        }

                        return item.requested_days ? 'waiting' : item.status;
                    },

                    url(template, item) {
                        return template.replace('__ID__', item.id);
                    },

                    async refresh() {
                        try {
                            const { data } = await this.$axios.get(this.urls.list);

                            this.connections = data.connections;
                        } catch (error) {
                            this.problem = this.labels.error;
                        }
                    },

                    async run(request) {
                        this.busy = true;
                        this.problem = '';

                        try {
                            const { data } = await request();

                            this.connections = data.connections;
                        } catch (error) {
                            this.problem = error.response?.data?.message || this.labels.error;
                        } finally {
                            this.busy = false;
                        }
                    },

                    async connect() {
                        this.busy = true;
                        this.refusal = '';

                        try {
                            const { data } = await this.$axios.post(this.urls.store, this.form);

                            this.connections = data.connections;
                            this.form = { account_id: '', access_token: '', funnel_rule: 'objective' };
                        } catch (error) {
                            this.refusal = error.response?.data?.message || this.labels.error;
                        } finally {
                            this.busy = false;
                        }
                    },

                    loadFacebookSdk() {
                        if (window.FB) {
                            return Promise.resolve(window.FB);
                        }

                        this.sdk ??= new Promise((resolve, reject) => {
                            window.fbAsyncInit = () => {
                                window.FB.init({ appId: this.login.appId, autoLogAppEvents: true, xfbml: false, version: this.login.version });

                                resolve(window.FB);
                            };

                            const script = document.createElement('script');

                            script.src = 'https://connect.facebook.net/en_US/sdk.js';
                            script.async = true;
                            script.crossOrigin = 'anonymous';
                            script.onerror = () => {
                                this.sdk = null;
                                script.remove();
                                reject(new Error('sdk'));
                            };

                            document.head.appendChild(script);
                        });

                        return this.sdk;
                    },

                    async startLogin() {
                        this.refusal = '';
                        this.busy = true;

                        let FB;

                        try {
                            FB = await this.loadFacebookSdk();
                        } catch (error) {
                            this.busy = false;
                            this.refusal = this.labels.fb_sdk_failed;

                            return;
                        }

                        // The SDK refuses an async callback, hence the plain function.
                        FB.login((response) => {
                            const code = response?.authResponse?.code;

                            if (! code) {
                                this.busy = false;
                                this.refusal = this.labels.fb_cancelled;

                                return;
                            }

                            this.offerAccounts(code);
                        }, {
                            config_id: this.login.configId,
                            response_type: 'code',
                            override_default_response_type: true,
                        });
                    },

                    async offerAccounts(code) {
                        try {
                            const { data } = await this.$axios.post(this.urls.facebook, { code });

                            this.offered = data.accounts;
                            this.chosen = data.accounts.length === 1 ? [data.accounts[0].account_id] : [];
                        } catch (error) {
                            this.refusal = error.response?.data?.message || this.labels.error;
                        } finally {
                            this.busy = false;
                        }
                    },

                    async choose() {
                        this.busy = true;
                        this.refusal = '';

                        try {
                            const { data } = await this.$axios.post(this.urls.choose, { account_ids: this.chosen, funnel_rule: this.rule });

                            this.connections = data.connections;
                            this.offered = null;
                        } catch (error) {
                            this.refusal = error.response?.data?.message || this.labels.error;
                        } finally {
                            this.busy = false;
                        }
                    },

                    sync(item, days) {
                        this.run(() => this.$axios.post(this.url(this.urls.sync, item), { days }));
                    },

                    change(item, changes) {
                        this.run(() => this.$axios.put(this.url(this.urls.item, item), changes));
                    },

                    remove(item) {
                        this.$emitter.emit('open-confirm-modal', {
                            message: this.labels.remove_confirm,
                            agree: () => this.run(() => this.$axios.delete(this.url(this.urls.item, item))),
                        });
                    },
                },
            });
        </script>
    @endPushOnce
</x-admin::layouts>
