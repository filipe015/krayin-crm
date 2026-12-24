<x-admin::layouts>
    <x-slot:title>
        @lang('whatsapp::app.campaigns.optouts.title')
    </x-slot>

    <x-whatsapp::hub>
    <v-whatsapp-optouts
        :urls="{{ Illuminate\Support\Js::from($urls) }}"
        :labels="{{ Illuminate\Support\Js::from(trans('whatsapp::app.campaigns')) }}"
    >
        <div class="p-6 text-sm text-gray-500">@lang('whatsapp::app.campaigns.loading')</div>
    </v-whatsapp-optouts>
    </x-whatsapp::hub>

    @pushOnce('scripts')
        {{-- Here, not in the page body: the Vue app root drops <style> tags. --}}
        @include('whatsapp::campaigns.styles')

        <script type="text/x-template" id="v-whatsapp-optouts-template">
            <div class="cp">
                <div class="cp-head">
                    <h1>@{{ labels.optouts.title }}</h1>
                    <a class="cp-btn" :href="urls.campaigns">@{{ labels.actions.back }}</a>
                </div>

                <p class="cp-muted">@{{ labels.optouts.intro }}</p>

                <form class="cp-card" @submit.prevent="add">
                    <div class="cp-row">
                        <label class="cp-field">@{{ labels.optouts.phone }}<input type="text" v-model="phone" maxlength="40"></label>
                        <div class="cp-actions" style="align-self:flex-end;flex:0">
                            <button type="submit" class="cp-btn is-primary" :disabled="busy || ! phone.trim()">@{{ labels.optouts.add }}</button>
                        </div>
                    </div>
                </form>

                <div class="cp-alert" v-if="problem">@{{ problem }}</div>

                <div class="cp-card">
                    <label class="cp-field"><input type="search" v-model="search" :placeholder="labels.actions.search" @input="searchLater"></label>

                    <p class="cp-muted" v-if="! items.length">@{{ labels.optouts.empty }}</p>

                    <table class="cp-table" v-else>
                        <thead>
                            <tr>
                                <th>@{{ labels.optouts.phone }}</th>
                                <th>@{{ labels.optouts.source }}</th>
                                <th>@{{ labels.optouts.campaign }}</th>
                                <th>@{{ labels.optouts.user }}</th>
                                <th>@{{ labels.optouts.date }}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in items" :key="item.id">
                                <td>@{{ item.phone }}</td>
                                <td>@{{ item.source }}</td>
                                <td>@{{ item.campaign || '—' }}</td>
                                <td>@{{ item.user || '—' }}</td>
                                <td>@{{ item.created_at }}</td>
                                <td><button type="button" class="cp-btn is-small is-danger" :disabled="busy" @click="remove(item)">@{{ labels.optouts.remove }}</button></td>
                            </tr>
                        </tbody>
                    </table>

                    <div class="cp-actions" v-if="lastPage > 1">
                        <button type="button" class="cp-btn is-small" :disabled="page <= 1" @click="load(page - 1)">@{{ labels.actions.previous }}</button>
                        <span class="cp-muted">@{{ page }} / @{{ lastPage }}</span>
                        <button type="button" class="cp-btn is-small" :disabled="page >= lastPage" @click="load(page + 1)">@{{ labels.actions.next }}</button>
                    </div>
                </div>
            </div>
        </script>

        <script type="module">
            app.component('v-whatsapp-optouts', {
                template: '#v-whatsapp-optouts-template',

                props: {
                    urls: { type: Object, required: true },
                    labels: { type: Object, required: true },
                },

                data() {
                    return { items: [], page: 1, lastPage: 1, search: '', phone: '', searchTimer: null, busy: false, problem: '' };
                },

                mounted() {
                    this.load(1);
                },

                methods: {
                    message(error) {
                        const body = error.response && error.response.data;

                        return (body && (body.message || Object.values(body.errors || {}).flat()[0])) || this.labels.error;
                    },

                    async load(page) {
                        try {
                            const response = await this.$axios.get(this.urls.list, { params: { page, search: this.search } });

                            this.items = response.data.data;
                            this.page = response.data.meta.page;
                            this.lastPage = response.data.meta.last_page;
                        } catch (error) {
                            this.problem = this.message(error);
                        }
                    },

                    searchLater() {
                        clearTimeout(this.searchTimer);
                        this.searchTimer = setTimeout(() => this.load(1), 400);
                    },

                    async add() {
                        this.busy = true;
                        this.problem = '';

                        try {
                            await this.$axios.post(this.urls.store, { phone: this.phone });

                            this.phone = '';
                            await this.load(1);
                        } catch (error) {
                            this.problem = this.message(error);
                        } finally {
                            this.busy = false;
                        }
                    },

                    async remove(item) {
                        if (! window.confirm(this.labels.optouts.confirm_remove)) {
                            return;
                        }

                        this.busy = true;

                        try {
                            await this.$axios.delete(this.urls.delete.replace('__ID__', item.id));

                            this.items = this.items.filter(other => other.id !== item.id);
                        } catch (error) {
                            this.problem = this.message(error);
                        } finally {
                            this.busy = false;
                        }
                    },
                },
            });
        </script>
    @endPushOnce
</x-admin::layouts>
