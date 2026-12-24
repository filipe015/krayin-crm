<x-admin::layouts>
    <x-slot:title>
        @lang('whatsapp::app.campaigns.title')
    </x-slot>

    <x-whatsapp::hub>
    <v-whatsapp-campaigns
        :urls="{{ Illuminate\Support\Js::from($urls) }}"
        :labels="{{ Illuminate\Support\Js::from(trans('whatsapp::app.campaigns')) }}"
        :can="{{ Illuminate\Support\Js::from($can) }}"
    >
        <div class="p-6 text-sm text-gray-500">@lang('whatsapp::app.campaigns.loading')</div>
    </v-whatsapp-campaigns>
    </x-whatsapp::hub>

    @pushOnce('scripts')
        {{-- Here, not in the page body: the Vue app root drops <style> tags. --}}
        @include('whatsapp::campaigns.styles')

        <script type="text/x-template" id="v-whatsapp-campaigns-template">
            <div class="cp">
                <div class="cp-head">
                    <h1>@{{ labels.title }}</h1>

                    <div class="cp-actions">
                        <a v-if="can.optouts" class="cp-btn" :href="urls.optouts">@{{ labels.optouts_link }}</a>
                        <a v-if="can.manage" class="cp-btn is-primary" :href="urls.create">@{{ labels.new }}</a>
                    </div>
                </div>

                <p class="cp-muted">@{{ labels.intro }}</p>

                <div class="cp-alert" v-if="problem">@{{ problem }}</div>

                <div class="cp-card">
                    <p class="cp-muted" v-if="loading">@{{ labels.loading }}</p>
                    <p class="cp-muted" v-else-if="! campaigns.length">@{{ labels.none }}</p>

                    <table class="cp-table" v-else>
                        <thead>
                            <tr>
                                <th>@{{ labels.columns.name }}</th>
                                <th>@{{ labels.columns.status }}</th>
                                <th>@{{ labels.columns.number }}</th>
                                <th>@{{ labels.columns.progress }}</th>
                                <th>@{{ labels.columns.actions }}</th>
                            </tr>
                        </thead>

                        <tbody>
                            <tr v-for="campaign in campaigns" :key="campaign.id">
                                <td>
                                    <a class="cp-link" :href="link(campaign)">@{{ campaign.name }}</a>
                                    <p class="cp-muted" v-if="campaign.pause_reason">@{{ campaign.pause_reason }}</p>
                                </td>
                                <td><span class="cp-badge" :class="'is-' + campaign.status">@{{ campaign.status_label }}</span></td>
                                <td>@{{ campaign.session || '—' }}</td>
                                <td>
                                    <div class="cp-bar"><span :style="{ width: percent(campaign) + '%' }"></span></div>
                                    <p class="cp-muted">@{{ progress(campaign) }}</p>
                                </td>
                                <td>
                                    <div class="cp-actions">
                                        <a class="cp-btn is-small" :href="link(campaign)">@{{ campaign.status === 'draft' ? labels.actions.edit : labels.actions.open }}</a>
                                        <template v-if="can.manage">
                                            <button type="button" class="cp-btn is-small" v-if="campaign.status === 'running'" :disabled="busy" @click="act(campaign, 'pause')">@{{ labels.actions.pause }}</button>
                                            <button type="button" class="cp-btn is-small" v-if="campaign.status === 'paused'" :disabled="busy" @click="act(campaign, 'resume')">@{{ labels.actions.resume }}</button>
                                            <button type="button" class="cp-btn is-small is-danger" v-if="['running', 'paused'].includes(campaign.status)" :disabled="busy" @click="act(campaign, 'cancel')">@{{ labels.actions.cancel }}</button>
                                        </template>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </script>

        <script type="module">
            app.component('v-whatsapp-campaigns', {
                template: '#v-whatsapp-campaigns-template',

                props: {
                    urls: { type: Object, required: true },
                    labels: { type: Object, required: true },
                    can: { type: Object, default: () => ({}) },
                },

                data() {
                    return { campaigns: [], loading: true, busy: false, problem: '' };
                },

                mounted() {
                    this.load();
                },

                methods: {
                    async load() {
                        try {
                            const response = await this.$axios.get(this.urls.list);

                            this.campaigns = response.data.data;
                        } catch (error) {
                            this.problem = this.labels.error;
                        } finally {
                            this.loading = false;
                        }
                    },

                    link(campaign) {
                        const url = campaign.status === 'draft' && this.can.manage ? this.urls.edit : this.urls.show;

                        return url.replace('__ID__', campaign.id);
                    },

                    percent(campaign) {
                        return campaign.people ? Math.round(campaign.reached * 100 / campaign.people) : 0;
                    },

                    progress(campaign) {
                        return this.labels.progress.replace(':reached', campaign.reached).replace(':people', campaign.people);
                    },

                    async act(campaign, action) {
                        if (action === 'cancel' && ! window.confirm(this.labels.confirm_cancel)) {
                            return;
                        }

                        this.busy = true;
                        this.problem = '';

                        try {
                            const response = await this.$axios.post(this.urls[action].replace('__ID__', campaign.id));

                            Object.assign(campaign, response.data.data);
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
