<x-admin::layouts>
    <x-slot:title>
        @lang('whatsapp::app.campaigns.title')
    </x-slot>

    <x-whatsapp::hub>
    <v-whatsapp-campaign-detail
        :urls="{{ Illuminate\Support\Js::from($urls) }}"
        :labels="{{ Illuminate\Support\Js::from(trans('whatsapp::app.campaigns')) }}"
        :initial="{{ Illuminate\Support\Js::from($campaign) }}"
        :can="{{ Illuminate\Support\Js::from($can) }}"
    >
        <div class="p-6 text-sm text-gray-500">@lang('whatsapp::app.campaigns.loading')</div>
    </v-whatsapp-campaign-detail>
    </x-whatsapp::hub>

    @pushOnce('scripts')
        {{-- Here, not in the page body: the Vue app root drops <style> tags. --}}
        @include('whatsapp::campaigns.styles')

        <script type="text/x-template" id="v-whatsapp-campaign-detail-template">
            <div class="cp">
                <div class="cp-head">
                    <h1>@{{ campaign.name }} <span class="cp-badge" :class="'is-' + campaign.status">@{{ campaign.status_label }}</span></h1>

                    <div class="cp-actions">
                        <a class="cp-btn" :href="urls.index">@{{ labels.actions.back }}</a>
                        <template v-if="can.manage">
                            <a class="cp-btn" v-if="campaign.status === 'draft'" :href="urls.edit">@{{ labels.actions.edit }}</a>
                            <button type="button" class="cp-btn" v-if="campaign.status === 'running'" :disabled="busy" @click="act('pause')">@{{ labels.actions.pause }}</button>
                            <button type="button" class="cp-btn is-primary" v-if="campaign.status === 'paused'" :disabled="busy" @click="act('resume')">@{{ labels.actions.resume }}</button>
                            <button type="button" class="cp-btn is-danger" v-if="['running', 'paused'].includes(campaign.status)" :disabled="busy" @click="act('cancel')">@{{ labels.actions.cancel }}</button>
                        </template>
                    </div>
                </div>

                <div class="cp-warn" v-if="campaign.pause_reason">@{{ campaign.pause_reason }}</div>
                <div class="cp-alert" v-if="problem">@{{ problem }}</div>

                <div class="cp-card">
                    <p class="cp-muted">
                        @{{ campaign.session }} ·
                        @{{ labels.detail.window.replace(':window', campaign.window) }} ·
                        @{{ labels.detail.today.replace(':sent', campaign.sent_today).replace(':cap', campaign.daily_cap) }}
                        <template v-if="campaign.started_at"> · @{{ labels.detail.started.replace(':date', campaign.started_at) }}</template>
                        <template v-if="campaign.finished_at"> · @{{ labels.detail.finished.replace(':date', campaign.finished_at) }}</template>
                    </p>

                    <p class="cp-muted">@{{ labels.progress.replace(':reached', campaign.reached).replace(':people', campaign.people) }}</p>

                    <div class="cp-stats">
                        <div class="cp-stat" v-for="key in counterKeys" :key="key">
                            <strong>@{{ counters[key] ?? 0 }}</strong>
                            <span class="cp-muted">@{{ labels.detail.counters[key] }}</span>
                        </div>
                    </div>

                    <p class="cp-muted">@{{ labels.detail.counters_hint }}</p>
                </div>

                <div class="cp-card">
                    <div class="cp-row">
                        <label class="cp-field"><input type="search" v-model="search" :placeholder="labels.actions.search" @input="searchLater"></label>
                        <label class="cp-field">
                            <select v-model="status" @change="load(1)">
                                <option value="">@{{ labels.detail.all_statuses }}</option>
                                <option v-for="(label, key) in labels.recipient_statuses" :key="key" :value="key">@{{ label }}</option>
                            </select>
                        </label>
                    </div>

                    <table class="cp-table">
                        <thead>
                            <tr>
                                <th>@{{ labels.columns.person }}</th>
                                <th>@{{ labels.columns.phone }}</th>
                                <th>@{{ labels.columns.status }}</th>
                                <th>@{{ labels.columns.step }}</th>
                                <th>@{{ labels.columns.next }}</th>
                                <th>@{{ labels.columns.error }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="person in people.items" :key="person.id">
                                <td>
                                    <a class="cp-link" v-if="person.lead_id" :href="urls.lead.replace('__ID__', person.lead_id)">@{{ person.name || person.lead_title || person.phone }}</a>
                                    <span v-else>@{{ person.name || '—' }}</span>
                                </td>
                                <td>@{{ person.phone }}</td>
                                <td><span class="cp-badge" :class="'is-' + person.status">@{{ labels.recipient_statuses[person.status] || person.status }}</span></td>
                                <td>@{{ person.step }}</td>
                                <td>@{{ person.next_send_at || '—' }}</td>
                                <td>@{{ person.error || '' }}</td>
                            </tr>
                        </tbody>
                    </table>

                    <div class="cp-actions" v-if="people.last_page > 1">
                        <button type="button" class="cp-btn is-small" :disabled="people.page <= 1" @click="load(people.page - 1)">@{{ labels.actions.previous }}</button>
                        <span class="cp-muted">@{{ people.page }} / @{{ people.last_page }}</span>
                        <button type="button" class="cp-btn is-small" :disabled="people.page >= people.last_page" @click="load(people.page + 1)">@{{ labels.actions.next }}</button>
                    </div>
                </div>
            </div>
        </script>

        <script type="module">
            app.component('v-whatsapp-campaign-detail', {
                template: '#v-whatsapp-campaign-detail-template',

                props: {
                    urls: { type: Object, required: true },
                    labels: { type: Object, required: true },
                    initial: { type: Object, required: true },
                    can: { type: Object, default: () => ({}) },
                },

                data() {
                    return {
                        campaign: { ...this.initial },
                        counters: {},
                        counterKeys: ['sent', 'delivered', 'read', 'replied', 'opted_out', 'failed'],
                        people: { items: [], page: 1, last_page: 1 },
                        search: '',
                        status: '',
                        searchTimer: null,
                        busy: false,
                        problem: '',
                    };
                },

                mounted() {
                    this.refresh();
                    this.load(1);
                },

                methods: {
                    async refresh() {
                        try {
                            const response = await this.$axios.get(this.urls.data);

                            this.campaign = response.data.data.campaign;
                            this.counters = response.data.data.counters;
                        } catch (error) {
                            this.problem = this.labels.error;
                        }
                    },

                    async load(page) {
                        try {
                            const response = await this.$axios.get(this.urls.recipients, { params: { page, search: this.search, status: this.status } });

                            this.people = { items: response.data.data, page: response.data.meta.page, last_page: response.data.meta.last_page };
                        } catch (error) {
                            this.problem = this.labels.error;
                        }
                    },

                    searchLater() {
                        clearTimeout(this.searchTimer);
                        this.searchTimer = setTimeout(() => this.load(1), 400);
                    },

                    async act(action) {
                        if (action === 'cancel' && ! window.confirm(this.labels.confirm_cancel)) {
                            return;
                        }

                        this.busy = true;
                        this.problem = '';

                        try {
                            const response = await this.$axios.post(this.urls[action]);

                            this.campaign = response.data.data;
                        } catch (error) {
                            this.problem = (error.response && error.response.data && error.response.data.message) || this.labels.error;
                        } finally {
                            this.busy = false;
                        }
                    },
                },
            });
        </script>
    @endPushOnce
</x-admin::layouts>
