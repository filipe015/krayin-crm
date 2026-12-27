<x-admin::layouts>
    <x-slot:title>
        @lang('whatsapp::app.inbox.title')
    </x-slot>

    @if (! $hub && (bouncer()->hasPermission('whatsapp.connections') || bouncer()->hasPermission('whatsapp.quick-replies') || bouncer()->hasPermission('whatsapp.templates') || bouncer()->hasPermission('whatsapp.campaigns')))
        <div class="mb-2 flex justify-end gap-4 text-sm">
            @if (bouncer()->hasPermission('whatsapp.campaigns'))
                <a href="{{ route('admin.whatsapp.campaigns.index') }}" class="text-brandColor hover:underline">
                    @lang('whatsapp::app.campaigns.menu')
                </a>
            @endif

            @if (bouncer()->hasPermission('whatsapp.quick-replies'))
                <a href="{{ route('admin.whatsapp.quick-replies.index') }}" class="text-brandColor hover:underline">
                    @lang('whatsapp::app.quick_replies.menu')
                </a>
            @endif

            @if (bouncer()->hasPermission('whatsapp.templates'))
                <a href="{{ route('admin.whatsapp.templates.index') }}" class="text-brandColor hover:underline">
                    @lang('whatsapp::app.templates.menu')
                </a>
            @endif

            @if (bouncer()->hasPermission('whatsapp.connections'))
                <a href="{{ route('admin.whatsapp.connections.index') }}" class="text-brandColor hover:underline">
                    @lang('whatsapp::app.connections.menu')
                </a>
            @endif
        </div>
    @endif

    <x-whatsapp::hub>
    <v-whatsapp-inbox
        :urls="{{ Illuminate\Support\Js::from($urls) }}"
        :labels="{{ Illuminate\Support\Js::from(trans('whatsapp::app.inbox')) }}"
        :sessions="{{ Illuminate\Support\Js::from($sessions) }}"
        :funnel-filters="{{ Illuminate\Support\Js::from($funnelFilters) }}"
        :initial="{{ Illuminate\Support\Js::from($initial) }}"
        :hub="{{ $hub ? 'true' : 'false' }}"
        :cloud-voice="{{ $cloudVoice ? 'true' : 'false' }}"
    >
        <div class="p-6 text-sm text-gray-500">
            @lang('whatsapp::app.inbox.loading')
        </div>
    </v-whatsapp-inbox>
    </x-whatsapp::hub>

    @pushOnce('scripts')
        <style>
            .wa-inbox{position:relative;--wa-bg:#fff;--wa-fg:#111827;--wa-muted:#6b7280;--wa-border:#e5e7eb;--wa-soft:#f3f4f6;--wa-accent:#0e90d9;--wa-in:#f3f4f6;--wa-out:#dcfce7;--wa-out-fg:#14532d;display:flex;height:calc(100vh - 130px);min-height:420px;overflow:hidden;border:1px solid var(--wa-border);border-radius:8px;background:var(--wa-bg);color:var(--wa-fg);font-size:14px}
            .dark .wa-inbox{--wa-bg:#111827;--wa-fg:#e5e7eb;--wa-muted:#9ca3af;--wa-border:#1f2937;--wa-soft:#1f2937;--wa-in:#1f2937;--wa-out:#14532d;--wa-out-fg:#dcfce7}
            .wa-inbox *{box-sizing:border-box}
            .wa-inbox button{cursor:pointer;font:inherit;color:inherit}
            .wa-inbox input[type=text],.wa-inbox select{width:100%;padding:6px 10px;border:1px solid var(--wa-border);border-radius:6px;background:var(--wa-bg);color:var(--wa-fg);font:inherit}
            .wa-col{display:flex;flex-direction:column;min-width:0}
            .wa-list{width:320px;flex:none;border-right:1px solid var(--wa-border)}
            .wa-thread{flex:1}
            .wa-panel{display:none;width:300px;flex:none;overflow-y:auto;padding:16px;border-left:1px solid var(--wa-border);background:var(--wa-bg);gap:14px}
            .wa-panel.is-open{display:flex;position:absolute;top:0;right:0;bottom:0;z-index:5;width:min(320px,100%);box-shadow:-6px 0 16px rgba(0,0,0,.12)}
            @media (min-width:1280px){.wa-panel,.wa-panel.is-open{display:flex;position:static;width:300px;box-shadow:none}.wa-details,.wa-panel-close{display:none!important}}
            @media (max-width:767px){.wa-list{width:100%;border-right:0}.wa-inbox[data-selected="true"] .wa-list{display:none}.wa-inbox[data-selected="false"] .wa-thread{display:none}}
            @media (min-width:768px){.wa-back{display:none!important}}
            .wa-head{display:flex;flex-direction:column;gap:8px;padding:12px;border-bottom:1px solid var(--wa-border)}
            .wa-tabs{display:flex;gap:4px}
            .wa-tab{flex:1;padding:6px 4px;border:0;border-radius:6px;background:var(--wa-soft);font-size:12px;font-weight:500}
            .wa-tab.is-active{background:var(--wa-accent);color:#fff}
            .wa-row{display:flex;align-items:center;gap:8px;font-size:12px}
            .wa-scroll{flex:1;overflow-y:auto}
            .wa-item{display:flex;width:100%;gap:10px;padding:10px 12px;border:0;border-bottom:1px solid var(--wa-border);background:transparent;text-align:left}
            .wa-item:hover{background:var(--wa-soft)}
            .wa-item.is-active{background:var(--wa-soft);box-shadow:inset 3px 0 0 var(--wa-accent)}
            .wa-avatar{display:flex;flex:none;align-items:center;justify-content:center;width:38px;height:38px;border-radius:50%;background:var(--wa-accent);color:#fff;font-size:13px;font-weight:600}
            .wa-item-body{display:flex;flex:1;flex-direction:column;gap:2px;min-width:0}
            .wa-item-line{display:flex;align-items:center;justify-content:space-between;gap:8px}
            .wa-ellipsis{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
            .wa-muted{color:var(--wa-muted);font-size:12px}
            .wa-badge{flex:none;min-width:20px;padding:1px 6px;border-radius:10px;background:#16a34a;color:#fff;font-size:11px;font-weight:600;text-align:center}
            .wa-tag{align-self:flex-start;padding:0 6px;border-radius:4px;background:var(--wa-soft);color:var(--wa-muted);font-size:11px}
            .wa-more{width:100%;padding:10px;border:0;background:transparent;color:var(--wa-accent);font-size:12px}
            .wa-state{padding:24px 16px;color:var(--wa-muted);text-align:center}
            .wa-bar{display:flex;align-items:center;gap:10px;padding:10px 14px;border-bottom:1px solid var(--wa-border)}
            .wa-back{border:0;background:transparent;font-size:13px}
            .wa-title{flex:1;min-width:0}
            .wa-messages{display:flex;flex:1;flex-direction:column;gap:6px;overflow-y:auto;padding:14px}
            .wa-day{align-self:center;margin:6px 0;padding:2px 10px;border-radius:10px;background:var(--wa-soft);color:var(--wa-muted);font-size:11px}
            .wa-msg{display:flex}
            .wa-msg.is-out{justify-content:flex-end}
            .wa-bubble{max-width:78%;padding:7px 10px;border-radius:10px;background:var(--wa-in)}
            .is-out .wa-bubble{background:var(--wa-out);color:var(--wa-out-fg)}
            .wa-bubble p{margin:0;white-space:pre-wrap;word-break:break-word}
            .wa-bubble img,.wa-bubble video{display:block;max-width:100%;max-height:300px;border-radius:6px}
            .wa-bubble audio{max-width:100%}
            .wa-bubble a{text-decoration:underline}
            .wa-meta{display:flex;justify-content:flex-end;gap:6px;margin-top:2px;color:var(--wa-muted);font-size:11px}
            .is-out .wa-meta{color:inherit;opacity:.7}
            .wa-tick.is-read{color:#0ea5e9;opacity:1}
            .wa-tick.is-failed{color:#dc2626}
            .wa-italic{font-style:italic;opacity:.75}
            .wa-composer{display:flex;flex-direction:column;gap:6px;padding:10px 14px;border-top:1px solid var(--wa-border);background:var(--wa-soft)}
            .wa-compose-row{display:flex;align-items:flex-end;gap:8px}
            .wa-composer textarea{flex:1;min-height:38px;max-height:140px;padding:8px 10px;border:1px solid var(--wa-border);border-radius:6px;background:var(--wa-bg);color:var(--wa-fg);font:inherit;resize:none}
            .wa-composer textarea:disabled{opacity:.6}
            .wa-note{color:var(--wa-muted);font-size:12px}
            .wa-attach{display:flex;align-items:center;gap:10px;padding:6px 8px;border:1px solid var(--wa-border);border-radius:6px;background:var(--wa-bg)}
            .wa-attach img{width:44px;height:44px;object-fit:cover;border-radius:4px}
            .wa-attach audio{height:32px;max-width:240px}
            .wa-attach .wa-link{margin-left:auto;align-self:center}
            .wa-recording{display:flex;align-items:center;gap:10px}
            .wa-dot{width:10px;height:10px;border-radius:50%;background:#dc2626;animation:wa-pulse 1s infinite}
            @keyframes wa-pulse{50%{opacity:.3}}
            .wa-icon-btn{padding:6px 9px;font-size:15px;line-height:1}
            .wa-tags{display:flex;flex-wrap:wrap;gap:6px}
            .wa-scheduled .wa-bubble{border:1px dashed var(--wa-accent);background:transparent}
            .wa-sched-meta{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-top:6px;font-size:12px;color:var(--wa-muted)}
            .wa-sched-meta input{width:auto;padding:3px 6px}
            .wa-window{display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:12px;color:var(--wa-muted)}
            .wa-window.is-closed{padding:8px 10px;border:1px solid #fcd34d;border-radius:6px;background:#fffbeb;color:#92400e}
            .wa-channel{padding:0 6px;border-radius:4px;background:#dcfce7;color:#14532d;font-size:11px;font-weight:600}
            .wa-modal-back{position:fixed;inset:0;z-index:50;display:flex;align-items:center;justify-content:center;background:rgba(0,0,0,.4)}
            .wa-modal{display:flex;flex-direction:column;gap:10px;width:min(480px,92vw);max-height:90vh;overflow-y:auto;padding:16px;border-radius:10px;background:var(--wa-bg);color:var(--wa-fg);box-shadow:0 10px 30px rgba(0,0,0,.25)}
            .wa-modal label{display:flex;flex-direction:column;gap:3px;font-size:12px;color:var(--wa-muted)}
            .wa-modal input,.wa-modal select{width:100%;padding:6px 8px;border:1px solid var(--wa-border);border-radius:6px;background:var(--wa-bg);color:var(--wa-fg);font:inherit}
            .wa-template-preview{padding:10px;border-radius:8px;background:var(--wa-out);color:var(--wa-out-fg);white-space:pre-wrap;word-break:break-word;font-size:13px}
            .wa-sched-item{display:flex;flex-direction:column;gap:4px;padding:8px;border:1px dashed var(--wa-border);border-radius:6px}
            .wa-sched-text{display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;font-size:13px;white-space:pre-wrap;word-break:break-word}
            .wa-sched-form{display:flex;flex-direction:column;gap:8px}
            .wa-sched-form label{display:flex;flex-direction:column;gap:3px;font-size:12px;color:var(--wa-muted)}
            .wa-sched-form input[type=text],.wa-sched-form input[type=datetime-local],.wa-sched-form textarea{width:100%;padding:6px 8px;border:1px solid var(--wa-border);border-radius:6px;background:var(--wa-bg);color:var(--wa-fg);font:inherit}
            .wa-sched-count{margin-left:6px;font-size:11px;color:var(--wa-accent)}
            .wa-schedule-pop{position:absolute;right:0;bottom:calc(100% + 6px);z-index:7;display:flex;flex-direction:column;gap:8px;min-width:250px;padding:12px;border:1px solid var(--wa-border);border-radius:8px;background:var(--wa-bg);box-shadow:0 6px 18px rgba(0,0,0,.14)}
            .wa-typing{color:#16a34a;font-size:12px;font-style:italic}
            .wa-chip{display:inline-flex;align-items:center;gap:4px;padding:1px 4px 1px 8px;border:1px solid var(--wa-border);border-radius:10px;font-size:12px}
            .wa-chip button{border:0;background:transparent;padding:0 3px;line-height:1;font-size:14px}
            .wa-stage{align-self:flex-start;padding:0 6px;border-radius:4px;background:var(--wa-soft);color:var(--wa-muted);font-size:11px}
            .wa-compose-wrap{position:relative;flex:1;display:flex}
            .wa-compose-wrap textarea{width:100%}
            .wa-qr-pop{position:absolute;left:0;right:0;bottom:calc(100% + 6px);z-index:6;max-height:320px;overflow-y:auto;border:1px solid var(--wa-border);border-radius:8px;background:var(--wa-bg);box-shadow:0 6px 18px rgba(0,0,0,.14)}
            .wa-qr-item{display:flex;flex-direction:column;gap:2px;width:100%;padding:8px 10px;border:0;border-bottom:1px solid var(--wa-border);background:transparent;text-align:left}
            .wa-qr-item:last-child{border-bottom:0}
            .wa-qr-item.is-active,.wa-qr-item:hover{background:var(--wa-soft)}
            .wa-qr-item small{color:var(--wa-muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
            .wa-link{align-self:flex-end;padding:0;border:0;background:transparent;color:#dc2626;font-size:11px;text-decoration:underline}
            .wa-btn{padding:6px 10px;border:1px solid var(--wa-border);border-radius:6px;background:var(--wa-bg);font-size:12px}
            .wa-btn:hover{background:var(--wa-soft)}
            .wa-btn:disabled{opacity:.5;cursor:default}
            .wa-btn.is-primary{border-color:var(--wa-accent);background:var(--wa-accent);color:#fff}
            .wa-label{color:var(--wa-muted);font-size:11px;text-transform:uppercase;letter-spacing:.04em}
            .wa-block{display:flex;flex-direction:column;gap:6px}
            .wa-result{padding:6px 8px;border:1px solid var(--wa-border);border-radius:6px;background:transparent;text-align:left;font-size:13px}
            .wa-result:hover{background:var(--wa-soft)}
            /* WHATSAPP_HUB: the new look. */
            .wa-inbox.is-hub{--wa-accent:#0a6aa3;--wa-tint:#eaf5fc;--wa-chat:#f6f7f9;--wa-in:#fff;--wa-muted:#4b5563;height:calc(100vh - 100px)}
            .dark .wa-inbox.is-hub{--wa-accent:#38a3dc;--wa-tint:#0c2f44;--wa-chat:#0b1120;--wa-in:#1f2937;--wa-muted:#9ca3af}
            .is-hub .wa-head{gap:10px;padding-bottom:0}
            .is-hub .wa-tabs{order:9;justify-content:space-between}
            .is-hub .wa-tab{flex:none;min-height:40px;padding:0 2px;border-bottom:2px solid transparent;border-radius:0;background:transparent;color:var(--wa-muted);font-size:13px;font-weight:600}
            .is-hub .wa-tab.is-active{border-bottom-color:var(--wa-accent);background:transparent;color:var(--wa-accent)}
            .is-hub .wa-item.is-active{background:var(--wa-tint);box-shadow:none}
            .is-hub .wa-avatar{background:var(--wa-tint);color:var(--wa-accent)}
            .is-hub .wa-badge{background:#15803d}
            .is-hub .wa-messages{background:var(--wa-chat)}
            .is-hub .wa-bubble{border:1px solid var(--wa-border)}
            .is-hub .is-out .wa-bubble{border-color:transparent}
            .is-hub .wa-composer{background:var(--wa-bg)}
            .is-hub .wa-btn{min-height:34px}
            .is-hub .wa-icon-btn{border-color:transparent;color:var(--wa-muted)}
            .is-hub .wa-btn.is-primary{background:#0a6aa3;border-color:#0a6aa3}
            .is-hub .wa-label{color:var(--wa-fg);font-size:13px;font-weight:600;letter-spacing:0;text-transform:none}
            .is-hub .wa-panel{gap:0}
            .is-hub .wa-panel .wa-block{padding:14px 0;border-top:1px solid var(--wa-border)}
            .is-hub .wa-panel .wa-block:first-of-type{padding-top:4px;border-top:0}
            .wa-origin{display:flex;flex-direction:column;gap:6px;margin:0}
            .wa-origin dt{color:var(--wa-muted);font-size:12px}
            .wa-origin dd{margin:0;overflow-wrap:anywhere}
            @media (min-width:1280px){.wa-inbox.is-hub .wa-panel:not(.is-open){display:none}.is-hub .wa-details{display:inline-block!important}}
            @media (max-width:1023px){.wa-inbox.is-hub{height:calc(100vh - 160px)}}
        </style>

        <script type="text/x-template" id="v-whatsapp-inbox-template">
            <div class="wa-inbox" :class="{ 'is-hub': hub }" :data-selected="selectedId ? 'true' : 'false'">
                <aside class="wa-col wa-list">
                    <div class="wa-head">
                        <div class="wa-tabs">
                            <button
                                v-for="name in tabs"
                                :key="name"
                                type="button"
                                class="wa-tab"
                                :class="{ 'is-active': tab === name }"
                                @click="tab = name"
                            >
                                @{{ labels.tabs[name] }} <span v-if="tabCounts" style="font-weight:500">@{{ tabCounts[name] }}</span>
                            </button>
                        </div>

                        <input type="text" v-model="search" :placeholder="labels.search_placeholder">

                        <div class="wa-row">
                            <label class="wa-row">
                                <input type="checkbox" v-model="unreadOnly">
                                @{{ labels.unread_only }}
                            </label>

                            <select v-if="sessions.length > 1" v-model="sessionId" style="margin-left:auto;width:auto">
                                <option value="">@{{ labels.all_sessions }}</option>
                                <option v-for="session in sessions" :key="session.id" :value="session.id">@{{ session.name }}</option>
                            </select>
                        </div>

                        <select v-if="hub" v-model="sort" :title="labels.sort" :aria-label="labels.sort">
                            <option value="recent">@{{ labels.sort_recent }}</option>
                            <option value="waiting">@{{ labels.sort_waiting }}</option>
                        </select>

                        <div v-if="funnelFilters.stages.length || funnelFilters.tags.length" class="wa-row">
                            <select v-model="stageFilter" :title="labels.filter_stage">
                                <option value="">@{{ labels.all_stages }}</option>
                                <option value="none">@{{ labels.no_lead }}</option>
                                <option v-for="stage in funnelFilters.stages" :key="stage.id" :value="String(stage.id)">@{{ stage.name }}</option>
                            </select>

                            <select v-if="funnelFilters.tags.length" v-model="tagFilter" :title="labels.filter_tag">
                                <option value="">@{{ labels.all_tags }}</option>
                                <option v-for="tag in funnelFilters.tags" :key="tag.id" :value="String(tag.id)">@{{ tag.name }}</option>
                            </select>
                        </div>
                    </div>

                    <div class="wa-scroll">
                        <div v-if="loadingList" class="wa-state">@{{ labels.loading }}</div>
                        <div v-else-if="listError" class="wa-state">@{{ labels.error }}</div>
                        <div v-else-if="! conversations.length" class="wa-state">@{{ labels.empty_list }}</div>

                        <template v-else>
                            <button
                                v-for="conversation in conversations"
                                :key="conversation.id"
                                type="button"
                                class="wa-item"
                                :class="{ 'is-active': conversation.id === selectedId }"
                                @click="select(conversation)"
                            >
                                <span class="wa-avatar">@{{ initials(conversation) }}</span>

                                <span class="wa-item-body">
                                    <span class="wa-item-line">
                                        <strong class="wa-ellipsis">@{{ displayName(conversation) }}</strong>
                                        <span class="wa-muted">@{{ listTime(conversation.sort_at) }}</span>
                                    </span>

                                    <span class="wa-item-line">
                                        <span v-if="conversation.presence" class="wa-ellipsis wa-typing">@{{ presenceLabel(conversation.presence) }}</span>
                                        <span v-else class="wa-ellipsis wa-muted">@{{ conversation.preview }}<span v-if="conversation.scheduled" class="wa-sched-count">&#128338; @{{ conversation.scheduled }}</span></span>
                                        <span v-if="conversation.unread" class="wa-badge">@{{ conversation.unread }}</span>
                                    </span>

                                    <span v-if="hub" class="wa-ellipsis wa-muted">@{{ [sessionName(conversation), conversation.lead ? conversation.lead.stage : labels.no_lead].filter(Boolean).join(' · ') }}</span>
                                    <span v-else-if="! conversation.lead" class="wa-tag">@{{ labels.no_lead }}</span>
                                    <span v-else-if="conversation.lead.stage" class="wa-stage">@{{ conversation.lead.stage }}</span>
                                </span>
                            </button>

                            <button v-if="hasMore" type="button" class="wa-more" @click="loadConversations({ more: true })">
                                @{{ labels.load_more }}
                            </button>
                        </template>
                    </div>
                </aside>

                <section class="wa-col wa-thread">
                    <div v-if="! current" class="wa-state" style="margin:auto">@{{ labels.empty_thread }}</div>

                    <template v-else>
                        <div class="wa-bar">
                            <button type="button" class="wa-back" @click="selectedId = null">&larr; @{{ labels.back }}</button>

                            <div class="wa-title">
                                <strong class="wa-ellipsis" style="display:block">@{{ displayName(current) }} <span v-if="current.channel === 'cloud'" class="wa-channel">@{{ labels.channel_official }}</span></strong>
                                <span v-if="presenceNow" class="wa-typing">@{{ presenceLabel(presenceNow) }}</span>
                                <span v-else-if="current.phone" class="wa-muted">+@{{ current.phone }}</span>
                            </div>

                            <a v-if="current.lead" :href="current.lead.url" class="wa-btn">@{{ labels.open_lead }}</a>

                            <button type="button" class="wa-btn wa-details" :aria-pressed="panelOpen" @click="togglePanel">@{{ hub ? labels.contact_panel : labels.details }}</button>
                        </div>

                        <div class="wa-messages" ref="thread">
                            <button v-if="hasMoreMessages" type="button" class="wa-more" @click="loadOlder">
                                @{{ labels.load_older }}
                            </button>

                            <div v-if="loadingMessages" class="wa-state">@{{ labels.loading }}</div>
                            <div v-else-if="threadError" class="wa-state">@{{ labels.error }}</div>

                            <template v-for="item in threadItems" :key="item.key">
                                <div v-if="item.day" class="wa-day">@{{ item.day }}</div>

                                <div v-else class="wa-msg" :class="{ 'is-out': item.message.direction === 'outbound' }">
                                    <div class="wa-bubble">
                                        <template v-if="item.message.media && ! item.message.revoked">
                                            <img v-if="['image', 'sticker'].includes(item.message.type)" :src="item.message.media.url" loading="lazy" alt="">
                                            <audio v-else-if="item.message.type === 'audio'" :src="item.message.media.url" controls preload="none"></audio>
                                            <video v-else-if="item.message.type === 'video'" :src="item.message.media.url" controls preload="none"></video>
                                            <a v-else :href="item.message.media.url" target="_blank" rel="noopener">
                                                <i class="icon-attachment"></i> @{{ item.message.media.filename || labels.attachment }}
                                            </a>
                                        </template>

                                        <p v-if="item.message.revoked" class="wa-italic">@{{ labels.deleted }}</p>
                                        <p v-else-if="item.message.content">@{{ item.message.content }}</p>
                                        <p v-else-if="! item.message.media" class="wa-italic">@{{ typeLabel(item.message) }}</p>

                                        <div class="wa-meta">
                                            <span v-if="item.message.edited && ! item.message.revoked">@{{ labels.edited }}</span>
                                            <span>@{{ clock(item.message.created_at) }}</span>
                                            <span
                                                v-if="item.message.direction === 'outbound'"
                                                class="wa-tick"
                                                :class="{ 'is-read': item.message.status === 'read', 'is-failed': item.message.status === 'failed' }"
                                                :title="item.message.status === 'failed' ? labels.failed : ''"
                                            >@{{ tick(item.message) }}</span>
                                        </div>

                                        <button
                                            v-if="item.message.status === 'failed' && item.message.direction === 'outbound'"
                                            type="button"
                                            class="wa-link"
                                            :title="item.message.error || ''"
                                            @click="retry(item.message)"
                                        >@{{ labels.failed }} — @{{ labels.retry }}</button>
                                    </div>
                                </div>
                            </template>

                            <div v-for="scheduled in scheduledMessages" :key="'s' + scheduled.id" class="wa-msg is-out wa-scheduled">
                                <div class="wa-bubble">
                                    <template v-if="scheduled.media">
                                        <img v-if="scheduled.type === 'image'" :src="scheduled.media.url" loading="lazy" alt="">
                                        <audio v-else-if="scheduled.type === 'audio'" :src="scheduled.media.url" controls preload="none"></audio>
                                        <video v-else-if="scheduled.type === 'video'" :src="scheduled.media.url" controls preload="none"></video>
                                        <a v-else :href="scheduled.media.url" target="_blank" rel="noopener">@{{ scheduled.media.filename || labels.attachment }}</a>
                                    </template>

                                    <strong v-if="scheduled.scheduled_title" style="display:block">@{{ scheduled.scheduled_title }}</strong>
                                    <p v-if="scheduled.content">@{{ scheduled.content }}</p>

                                    <div class="wa-sched-meta">
                                        <span>&#128338; @{{ labels.scheduled_for }} @{{ scheduleLabel(scheduled.scheduled_at) }}</span>

                                        <template v-if="reschedulingId === scheduled.id">
                                            <input type="datetime-local" v-model="rescheduleAt" :min="nowLocal()">
                                            <button type="button" class="wa-btn is-primary" :disabled="! rescheduleAt || busy" @click="saveReschedule(scheduled)">@{{ labels.schedule_confirm }}</button>
                                        </template>

                                        <template v-else>
                                            <button type="button" class="wa-link" style="align-self:auto;color:var(--wa-accent)" @click="startReschedule(scheduled)">@{{ labels.scheduled_change }}</button>
                                            <button type="button" class="wa-link" style="align-self:auto" :disabled="busy" @click="cancelScheduled(scheduled)">@{{ labels.scheduled_cancel }}</button>
                                        </template>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <form class="wa-composer" @submit.prevent="send">
                            <span v-if="sessionOffline" class="wa-note">@{{ labels.session_offline }}</span>

                            <div v-if="current.channel === 'cloud' && current.window" class="wa-window" :class="{ 'is-closed': ! current.window.open }">
                                <template v-if="current.window.open">
                                    <span>&#9201; @{{ labels.window_open_until }} @{{ scheduleLabel(current.window.expires_at) }}</span>
                                </template>

                                <template v-else>
                                    <span>@{{ labels.window_closed }}</span>
                                </template>

                                <button type="button" class="wa-btn" :disabled="sessionOffline" @click="openTemplates">@{{ labels.send_template }}</button>
                            </div>

                            <div v-if="attachment" class="wa-attach">
                                <img v-if="attachmentUrl && attachment.type.startsWith('image/')" :src="attachmentUrl" alt="">
                                <audio v-else-if="attachmentUrl && attachment.type.startsWith('audio/')" :src="attachmentUrl" controls></audio>
                                <span v-else class="wa-ellipsis">@{{ attachment.name }}</span>

                                <button type="button" class="wa-link" @click="clearAttachment">@{{ labels.remove_attachment }}</button>
                            </div>

                            <div v-if="recording" class="wa-recording">
                                <span class="wa-dot"></span>
                                <span>@{{ labels.recording }} @{{ recordClock }}</span>
                                <button type="button" class="wa-btn" @click="cancelRecording">@{{ labels.cancel_recording }}</button>
                                <button type="button" class="wa-btn is-primary" @click="stopRecording">@{{ labels.stop_recording }}</button>
                            </div>

                            <div v-else class="wa-compose-row">
                                <input
                                    ref="file"
                                    type="file"
                                    hidden
                                    accept="image/*,audio/*,video/mp4,video/3gpp,video/quicktime,video/webm,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.zip,.rtf"
                                    @change="pickFile"
                                >

                                <button type="button" class="wa-btn wa-icon-btn" :title="labels.attach" :disabled="sessionOffline || sending" @click="$refs.file.click()"><svg v-if="hub" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 11l-8.500 8.500a5 5 0 01-7-7L13 4a3.400 3.400 0 015 5l-8.500 8.500a1.700 1.700 0 01-2.500-2.500L14.500 7.500"></path></svg><template v-else>&#128206;</template></button>

                                <button type="button" class="wa-btn wa-icon-btn" :title="labels.quick_reply" :disabled="sessionOffline" @click="openQuickReplies"><svg v-if="hub" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13 2L5 14h6l-1 8 9-13h-6z"></path></svg><template v-else>&#9889;</template></button>

                                <div class="wa-compose-wrap">
                                    <div v-if="quickMatches.length" class="wa-qr-pop">
                                        <button
                                            v-for="(reply, index) in quickMatches"
                                            :key="reply.id"
                                            type="button"
                                            class="wa-qr-item"
                                            :class="{ 'is-active': index === quickIndex }"
                                            @mousedown.prevent="insertQuickReply(reply)"
                                        >
                                            <span><strong>/@{{ reply.shortcut }}</strong> &middot; @{{ reply.title }}</span>
                                            <small>@{{ reply.body }}</small>
                                        </button>
                                    </div>

                                    <textarea
                                        ref="composer"
                                        v-model="draft"
                                        rows="1"
                                        maxlength="4096"
                                        :placeholder="attachment ? labels.caption_placeholder : labels.write_message"
                                        :disabled="sessionOffline || windowClosed"
                                        @keydown="composerKey"
                                        @input="autosize"
                                    ></textarea>
                                </div>

                                <button
                                    v-if="! draft.trim() && ! attachment && (current.channel !== 'cloud' || cloudVoice)"
                                    type="button"
                                    class="wa-btn wa-icon-btn"
                                    :title="labels.record_voice"
                                    :disabled="sessionOffline || sending"
                                    @click="startRecording"
                                ><svg v-if="hub" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a3 3 0 00-3 3v6a3 3 0 006 0V6a3 3 0 00-3-3zM5 11a7 7 0 0014 0M12 18v3"></path></svg><template v-else>&#127897;</template></button>
                                <div v-if="draft.trim() || attachment" style="position:relative;display:flex">
                                    <div v-if="scheduleOpen" class="wa-schedule-pop">
                                        <strong>@{{ labels.schedule_title }}</strong>
                                        <input type="text" v-model="scheduleName" maxlength="100" :placeholder="labels.schedule_name_ph">
                                        <input type="datetime-local" v-model="scheduleAt" :min="nowLocal()">

                                        <div class="wa-row">
                                            <button type="button" class="wa-btn" @click="scheduleAt = tomorrowAt9()">@{{ labels.schedule_tomorrow }}</button>
                                            <button type="button" class="wa-btn" @click="scheduleAt = inOneHour()">@{{ labels.schedule_hour }}</button>
                                        </div>

                                        <button type="button" class="wa-btn is-primary" :disabled="! scheduleAt || sending" @click="confirmSchedule">@{{ labels.schedule_confirm }}</button>
                                    </div>

                                    <button type="button" class="wa-btn wa-icon-btn" :title="labels.schedule" :disabled="sessionOffline || sending" @click="toggleSchedule"><svg v-if="hub" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 21a9 9 0 100-18 9 9 0 000 18zM12 7v5l3 2"></path></svg><template v-else>&#128338;</template></button>
                                </div>

                                <button v-if="draft.trim() || attachment" type="submit" class="wa-btn is-primary" :disabled="! canSend">@{{ labels.send }}</button>
                            </div>
                        </form>
                    </template>
                </section>

                <div v-if="templateModal" class="wa-modal-back" @click.self="templateModal = null">
                    <form class="wa-modal" @submit.prevent="sendTemplate">
                        <strong>@{{ labels.send_template }}</strong>

                        <span v-if="templateModal.loading" class="wa-muted">@{{ labels.loading }}</span>
                        <span v-else-if="templateModal.error" class="wa-note">@{{ templateModal.error }}</span>
                        <span v-else-if="! templateModal.items.length" class="wa-muted">@{{ labels.template_none }}</span>

                        <select v-if="templateModal.items.length" v-model="templateModal.pick" @change="onPickTemplate">
                            <option value="">@{{ labels.template_choose }}</option>
                            <option v-for="(item, index) in templateModal.items" :key="index" :value="String(index)" :disabled="! item.supported">
                                @{{ item.name }} (@{{ item.language }}, @{{ item.category }})@{{ item.supported ? '' : ' — ' + labels.template_unsupported }}
                            </option>
                        </select>

                        <template v-if="pickedTemplate">
                            <label v-for="n in pickedTemplate.variables" :key="n">
                                &#123;&#123;@{{ n }}&#125;&#125;<span v-if="pickedTemplate.sources && pickedTemplate.sources[n - 1]" class="wa-muted"> — @{{ pickedTemplate.sources[n - 1] }}</span>
                                <input type="text" v-model="templateModal.values[n - 1]" maxlength="1024" required>
                            </label>

                            <span class="wa-label">@{{ labels.template_preview }}</span>
                            <div class="wa-template-preview">@{{ templatePreview }}</div>

                            <label style="flex-direction:row;align-items:center;gap:6px">
                                <input type="checkbox" v-model="templateModal.schedule" @change="templateModal.at = templateModal.at || tomorrowAt9()">
                                @{{ labels.template_schedule }}
                            </label>

                            <template v-if="templateModal.schedule">
                                <label>
                                    @{{ labels.schedule_name }}
                                    <input type="text" v-model="templateModal.title" maxlength="100" :placeholder="labels.schedule_name_ph">
                                </label>
                                <label>
                                    @{{ labels.schedule_when }}
                                    <input type="datetime-local" v-model="templateModal.at" :min="nowLocal()" required>
                                </label>
                                <div class="wa-row">
                                    <button type="button" class="wa-btn" @click="templateModal.at = tomorrowAt9()">@{{ labels.schedule_tomorrow }}</button>
                                    <button type="button" class="wa-btn" @click="templateModal.at = inOneHour()">@{{ labels.schedule_hour }}</button>
                                </div>
                            </template>
                        </template>

                        <div class="wa-row">
                            <button type="submit" class="wa-btn is-primary" :disabled="! pickedTemplate || busy || (templateModal.schedule && ! templateModal.at)">@{{ templateModal.schedule ? labels.schedule_confirm : labels.send }}</button>
                            <button type="button" class="wa-btn" @click="templateModal = null">@{{ labels.schedule_confirm_cancel }}</button>
                        </div>
                    </form>
                </div>

                <aside v-if="current" class="wa-col wa-panel" :class="{ 'is-open': panelOpen }">
                    <button type="button" class="wa-btn wa-panel-close" @click="panelOpen = false">@{{ labels.close_panel }}</button>

                    <div class="wa-block">
                        <span class="wa-label">@{{ labels.contact }}</span>
                        <strong>@{{ displayName(current) }}</strong>
                        <span v-if="current.phone" class="wa-muted">@{{ labels.phone }}: +@{{ current.phone }}</span>
                    </div>

                    <div class="wa-block">
                        <span class="wa-label">@{{ labels.responsible }}</span>
                        <span>@{{ current.assigned ? current.assigned.name : labels.nobody }}</span>

                        <div class="wa-row">
                            <button
                                v-if="! current.assigned || current.assigned.id !== currentUserId"
                                type="button" class="wa-btn is-primary" :disabled="busy" @click="claim(false)"
                            >@{{ labels.claim }}</button>

                            <button v-else type="button" class="wa-btn" :disabled="busy" @click="claim(true)">@{{ labels.release }}</button>

                            <button
                                type="button" class="wa-btn" :disabled="busy"
                                @click="setStatus(current.status === 'closed' ? 'open' : 'closed')"
                            >@{{ current.status === 'closed' ? labels.reopen : labels.close }}</button>
                        </div>

                        <div class="wa-row" v-if="current.ai" style="margin-top:8px">
                            <span class="wa-ai-state">@{{ current.ai.paused ? labels.ai_paused + (labels.ai_reasons[current.ai.reason] ? ': ' + labels.ai_reasons[current.ai.reason] : '') : labels.ai_on }}</span>
                            <button type="button" class="wa-btn" :disabled="busy" @click="setAi(! current.ai.paused)">@{{ current.ai.paused ? labels.ai_resume : labels.ai_pause }}</button>
                        </div>
                    </div>

                    <div class="wa-block">
                        <span class="wa-label">@{{ labels.lead }}</span>

                        <template v-if="current.lead">
                            <a :href="current.lead.url" style="color:var(--wa-accent)">@{{ current.lead.title }}</a>
                            <div class="wa-row">
                                <a :href="current.lead.url" class="wa-btn">@{{ labels.open_lead }}</a>
                                <button type="button" class="wa-btn" :disabled="busy" @click="linkLead(null)">@{{ labels.unlink }}</button>
                            </div>
                        </template>

                        <template v-else>
                            <span class="wa-muted">@{{ labels.no_lead }}</span>
                            <div v-if="! linkOpen && ! leadForm" class="wa-row">
                                <button type="button" class="wa-btn is-primary" :disabled="busy" @click="openLeadForm">@{{ labels.create_lead }}</button>
                                <button type="button" class="wa-btn" @click="linkOpen = true">@{{ labels.link_lead }}</button>
                            </div>

                            {{-- "Criar lead": nothing is created until the operator confirms the pipeline and stage. --}}
                            <template v-else-if="leadForm">
                                <span v-if="leadForm.loading" class="wa-muted">@{{ labels.loading }}</span>

                                <template v-else>
                                    <span v-if="! leadForm.pipelines.length" class="wa-muted">@{{ labels.create_lead_no_pipelines }}</span>

                                    <template v-else>
                                        <label class="wa-muted">@{{ labels.create_lead_pipeline }}</label>
                                        <select v-model.number="leadForm.pipeline_id" :disabled="busy" @change="leadForm.stage_id = leadFormStages[0]?.id ?? null">
                                            <option v-for="pipeline in leadForm.pipelines" :key="pipeline.id" :value="pipeline.id">@{{ pipeline.name }}</option>
                                        </select>

                                        <label class="wa-muted">@{{ labels.create_lead_stage }}</label>
                                        <select v-model.number="leadForm.stage_id" :disabled="busy">
                                            <option v-for="stage in leadFormStages" :key="stage.id" :value="stage.id">@{{ stage.name }}</option>
                                        </select>
                                    </template>

                                    <div class="wa-row">
                                        <button
                                            type="button" class="wa-btn is-primary"
                                            :disabled="busy || ! leadForm.pipeline_id || ! leadForm.stage_id"
                                            @click="createLead"
                                        >@{{ labels.create_lead_confirm }}</button>
                                        <button type="button" class="wa-btn" :disabled="busy" @click="leadForm = null">@{{ labels.create_lead_cancel }}</button>
                                    </div>
                                </template>
                            </template>

                            <template v-else>
                                <input type="text" v-model="linkQuery" :placeholder="labels.search_lead">
                                <button
                                    v-for="lead in linkResults"
                                    :key="lead.id"
                                    type="button"
                                    class="wa-result"
                                    @click="linkLead(lead)"
                                >
                                    @{{ lead.title }}<span v-if="lead.person" class="wa-muted"> — @{{ lead.person }}</span>
                                </button>
                                <span v-if="linkQuery.trim().length >= 2 && linkSearched && ! linkResults.length" class="wa-muted">@{{ labels.no_results }}</span>
                            </template>
                        </template>
                    </div>

                    <div v-if="hub && (originRows.length || current.ad)" class="wa-block">
                        <span class="wa-label">@{{ labels.lead_origin }}</span>
                        <span class="wa-muted">@{{ current.ad ? labels.origin_ad : labels.origin_page }}</span>

                        <dl class="wa-origin">
                            <div v-for="row in originRows" :key="row.label"><dt>@{{ row.label }}</dt><dd>@{{ row.value }}</dd></div>
                        </dl>

                        <a v-if="current.ad && current.ad.url" :href="current.ad.url" target="_blank" rel="noopener noreferrer" style="color:var(--wa-accent)">@{{ labels.ad_open }}</a>
                    </div>

                    <div v-if="! hub && current.ad" class="wa-block">
                        <span class="wa-label">@{{ labels.ad_origin }}</span>
                        <strong v-if="current.ad.title" style="display:block">@{{ current.ad.title }}</strong>
                        <span v-if="current.ad.body" class="wa-muted" style="display:block;white-space:pre-line">@{{ current.ad.body }}</span>
                        <a v-if="current.ad.url" :href="current.ad.url" target="_blank" rel="noopener noreferrer" style="color:var(--wa-accent);word-break:break-all">@{{ labels.ad_open }}</a>
                        <span v-if="current.ad.source_id" class="wa-muted" style="display:block">@{{ labels.ad_id }}: @{{ current.ad.source_id }}</span>
                    </div>

                    <div v-if="current.lead" class="wa-block">
                        <span class="wa-label">@{{ labels.funnel }}</span>

                        <span v-if="funnelLoading && ! funnel" class="wa-muted">@{{ labels.loading }}</span>

                        <template v-if="funnel">
                            <span v-if="funnel.pipeline" class="wa-muted">@{{ funnel.pipeline }}</span>

                            <select :value="funnel.stage_id" :disabled="busy" @change="changeStage($event.target.value)">
                                <option v-for="stage in funnel.stages" :key="stage.id" :value="stage.id">@{{ stage.name }}</option>
                            </select>

                            <div class="wa-tags">
                                <span v-for="tag in funnel.tags" :key="tag.id" class="wa-chip" :style="tag.color ? { borderColor: tag.color } : {}">
                                    @{{ tag.name }}
                                    <button type="button" :title="labels.remove_tag" :disabled="busy" @click="removeTag(tag)">&times;</button>
                                </span>
                                <span v-if="! funnel.tags.length" class="wa-muted">@{{ labels.no_tags }}</span>
                            </div>

                            <select v-if="funnel.available_tags.length" :disabled="busy" @change="addTag($event)">
                                <option value="">@{{ labels.add_tag }}</option>
                                <option v-for="tag in funnel.available_tags" :key="tag.id" :value="tag.id">@{{ tag.name }}</option>
                            </select>
                        </template>
                    </div>

                    <div class="wa-block">
                        <span class="wa-label">&#128338; @{{ labels.schedules }}</span>

                        <span v-if="! scheduledMessages.length && ! panelSchedule" class="wa-muted">@{{ labels.schedule_none }}</span>

                        <div v-for="item in scheduledMessages" :key="'p' + item.id" class="wa-sched-item">
                            <strong v-if="item.scheduled_title">@{{ item.scheduled_title }}</strong>
                            <span class="wa-muted">&#128338; @{{ scheduleLabel(item.scheduled_at) }}</span>
                            <span class="wa-sched-text">@{{ item.content || (item.media ? (item.media.filename || labels.attachment) : '') }}</span>
                            <span v-if="item.media && item.content" class="wa-muted">&#128206; @{{ labels.schedule_file }}</span>

                            <div class="wa-row">
                                <button type="button" class="wa-btn" :disabled="busy" @click="openPanelSchedule(item)">@{{ labels.schedule_edit }}</button>
                                <button type="button" class="wa-btn" :disabled="busy" @click="cancelScheduled(item)">@{{ labels.scheduled_cancel }}</button>
                            </div>
                        </div>

                        <form v-if="panelSchedule" class="wa-sched-form" @submit.prevent="savePanelSchedule">
                            <label>
                                @{{ labels.schedule_name }}
                                <input type="text" v-model="panelSchedule.title" maxlength="100" :placeholder="labels.schedule_name_ph">
                            </label>

                            <label>
                                @{{ labels.schedule_when }}
                                <input type="datetime-local" v-model="panelSchedule.at" :min="nowLocal()" required>
                            </label>

                            <div class="wa-row">
                                <button type="button" class="wa-btn" @click="panelSchedule.at = tomorrowAt9()">@{{ labels.schedule_tomorrow }}</button>
                                <button type="button" class="wa-btn" @click="panelSchedule.at = inOneHour()">@{{ labels.schedule_hour }}</button>
                            </div>

                            <div v-if="panelSchedule.isTemplate" class="wa-template-preview">@{{ panelSchedule.text }}</div>

                            <label v-else>
                                @{{ labels.schedule_text }}
                                <textarea v-model="panelSchedule.text" rows="4" maxlength="4096" :required="! panelSchedule.hasMedia"></textarea>
                            </label>

                            <select v-if="quickReplies.length && ! panelSchedule.hasMedia && ! panelSchedule.isTemplate" @change="insertIntoPanel($event)">
                                <option value="">@{{ labels.schedule_insert }}</option>
                                <option v-for="reply in quickReplies" :key="reply.id" :value="reply.id">/@{{ reply.shortcut }} · @{{ reply.title }}</option>
                            </select>

                            <div class="wa-row">
                                <button type="submit" class="wa-btn is-primary" :disabled="busy || sessionOffline">@{{ labels.schedule_save }}</button>
                                <button type="button" class="wa-btn" @click="panelSchedule = null">@{{ labels.schedule_confirm_cancel }}</button>
                            </div>
                        </form>

                        <button v-else type="button" class="wa-btn is-primary" :disabled="sessionOffline" @click="openPanelSchedule(null)">&#128338; @{{ labels.schedule_new }}</button>
                    </div>
                </aside>
            </div>
        </script>

        <script type="module">
            app.component('v-whatsapp-inbox', {
                template: '#v-whatsapp-inbox-template',

                props: {
                    urls: { type: Object, required: true },
                    labels: { type: Object, required: true },
                    sessions: { type: Array, default: () => [] },
                    funnelFilters: { type: Object, default: () => ({ stages: [], tags: [] }) },
                    initial: { type: Object, default: null },
                    cloudVoice: { type: Boolean, default: false },
                    hub: { type: Boolean, default: false },
                },

                data() {
                    return {
                        tabs: ['queue', 'mine', 'all', 'closed'],
                        tab: 'queue',
                        search: '',
                        unreadOnly: false,
                        sessionId: '',
                        stageFilter: '',
                        tagFilter: '',
                        sort: 'recent',
                        tabCounts: null,
                        origin: null,

                        conversations: [],
                        hasMore: false,
                        page: 1,
                        loadingList: true,
                        listError: false,
                        listSeq: 0,

                        selectedId: null,
                        selectedConversation: null,
                        messages: [],
                        hasMoreMessages: false,
                        loadingMessages: false,
                        threadError: false,

                        busy: false,
                        draft: '',
                        drafts: {},
                        templateModal: null,
                        scheduledMessages: [],
                        scheduleOpen: false,
                        scheduleAt: '',
                        scheduleName: '',
                        panelSchedule: null,
                        reschedulingId: null,
                        rescheduleAt: '',
                        threadPresence: null,
                        typingActive: false,
                        typingSentAt: 0,
                        typingTimer: null,
                        typingConversation: null,
                        listTick: 0,
                        baseTitle: '',
                        funnel: null,
                        funnelLoading: false,
                        quickReplies: [],
                        quickIndex: 0,
                        quickDismissed: false,
                        attachment: null,
                        attachmentUrl: null,
                        attachmentIsVoice: false,
                        recording: false,
                        recordSeconds: 0,
                        recorder: null,
                        recordTimer: null,
                        sending: false,
                        panelOpen: false,
                        linkOpen: false,
                        linkQuery: '',
                        linkResults: [],
                        linkSearched: false,
                        leadForm: null,

                        listTimer: null,
                        threadTimer: null,
                        searchTimer: null,
                        linkTimer: null,
                    };
                },

                computed: {
                    current() {
                        return this.conversations.find(conversation => conversation.id === this.selectedId) || this.selectedConversation;
                    },

                    leadFormStages() {
                        return this.leadForm?.pipelines.find(pipeline => pipeline.id === this.leadForm.pipeline_id)?.stages ?? [];
                    },

                    // UTMs of the lead, then what is known of the ad that opened the chat.
                    originRows() {
                        const rows = Object.entries(this.origin?.utm || {}).map(([label, value]) => ({ label, value }));
                        const ad = this.current?.ad;

                        if (ad) {
                            const names = this.origin?.ad || {};

                            rows.push(
                                { label: this.labels.origin_campaign, value: names.campaign },
                                { label: this.labels.origin_adset, value: names.adset },
                                { label: this.labels.origin_ad_name, value: names.ad || ad.title },
                                { label: this.labels.ad_id, value: ad.source_id },
                            );
                        }

                        return rows.filter(row => row.value);
                    },

                    currentUserId() {
                        return {{ (int) auth()->guard('user')->id() }};
                    },

                    currentUserName() {
                        return {{ Illuminate\Support\Js::from((string) auth()->guard('user')->user()?->name) }};
                    },

                    sessionOffline() {
                        return !! this.current && this.current.session_status !== 'WORKING';
                    },

                    windowClosed() {
                        return !! this.current && this.current.channel === 'cloud' && !! this.current.window && ! this.current.window.open;
                    },

                    pickedTemplate() {
                        if (! this.templateModal || this.templateModal.pick === '') {
                            return null;
                        }

                        return this.templateModal.items[Number(this.templateModal.pick)] || null;
                    },

                    templatePreview() {
                        const template = this.pickedTemplate;

                        if (! template) {
                            return '';
                        }

                        return template.body.replace(/\{\{(\d+)\}\}/g, (match, n) => (this.templateModal.values[Number(n) - 1] || match));
                    },

                    canSend() {
                        return ! this.sending && ! this.sessionOffline && ! this.windowClosed && (this.draft.trim().length > 0 || this.attachment !== null);
                    },

                    presenceNow() {
                        return this.threadPresence || (this.current && this.current.presence) || null;
                    },

                    quickMatches() {
                        if (this.quickDismissed || ! this.draft.startsWith('/') || /\s/.test(this.draft) || ! this.quickReplies.length) {
                            return [];
                        }

                        const query = this.draft.slice(1).toLowerCase();

                        return this.quickReplies
                            .filter(reply => ! query || reply.shortcut.startsWith(query) || reply.title.toLowerCase().includes(query));
                    },

                    recordClock() {
                        const minutes = Math.floor(this.recordSeconds / 60);

                        return minutes + ':' + String(this.recordSeconds % 60).padStart(2, '0');
                    },

                    threadItems() {
                        const items = [];
                        let day = null;

                        for (const message of this.messages) {
                            const key = new Date(message.created_at).toDateString();

                            if (key !== day) {
                                day = key;
                                items.push({ key: 'd' + key, day: this.dayLabel(message.created_at) });
                            }

                            items.push({ key: 'm' + message.id, message });
                        }

                        return items;
                    },
                },

                watch: {
                    tab() { this.loadConversations(); },
                    unreadOnly() { this.loadConversations(); },
                    sessionId() { this.loadConversations(); },
                    stageFilter() { this.loadConversations(); },
                    tagFilter() { this.loadConversations(); },
                    sort() { this.loadConversations(); },

                    'current.lead.id': {
                        handler() { this.funnel = null; this.loadFunnel(); this.loadOrigin(); },
                        immediate: false,
                    },

                    selectedId() {
                        this.stopTyping();
                        this.funnel = null;
                        this.$nextTick(() => { this.loadFunnel(); this.loadOrigin(); });
                    },

                    draft() {
                        this.quickIndex = 0;


                        if (! this.draft.startsWith('/')) {
                            this.quickDismissed = false;
                        }
                    },

                    search() {
                        clearTimeout(this.searchTimer);
                        this.searchTimer = setTimeout(() => this.loadConversations(), 250);
                    },

                    linkQuery() {
                        clearTimeout(this.linkTimer);
                        this.linkTimer = setTimeout(() => this.searchLeads(), 300);
                    },
                },

                mounted() {
                    if (this.initial) {
                        // Opened from a lead: show the tab that holds the conversation and select it.
                        this.tab = this.initial.status === 'closed' ? 'closed' : 'all';
                    }

                    this.loadConversations().then(() => this.openInitial());
                    this.loadQuickReplies();

                    this.baseTitle = document.title;

                    // In a background tab the list is still refreshed (every 15 s) so the
                    // unread count in the tab title keeps up.
                    this.listTimer = setInterval(() => {
                        this.listTick += 1;

                        if (! document.hidden || this.listTick % 3 === 0) {
                            this.loadConversations({ poll: true });
                        }
                    }, 5000);

                    this.threadTimer = setInterval(() => {
                        if (! document.hidden && this.selectedId) {
                            this.refreshThread();
                        }
                    }, 3000);
                },

                beforeUnmount() {
                    [this.listTimer, this.threadTimer].forEach(clearInterval);
                    [this.searchTimer, this.linkTimer].forEach(clearTimeout);
                    this.cancelRecording();
                    this.clearAttachment();
                    this.stopTyping();

                    if (this.baseTitle) {
                        document.title = this.baseTitle;
                    }
                },

                methods: {
                    isWide() {
                        return window.matchMedia('(min-width:1280px)').matches;
                    },

                    // On a wide screen the contact panel stays as the user left it (per browser).
                    panelPreferred() {
                        try {
                            return localStorage.getItem('krayin.inbox.panel') !== 'closed';
                        } catch (error) {
                            return true;
                        }
                    },

                    togglePanel() {
                        this.panelOpen = ! this.panelOpen;

                        if (this.hub && this.isWide()) {
                            try {
                                localStorage.setItem('krayin.inbox.panel', this.panelOpen ? 'open' : 'closed');
                            } catch (error) {}
                        }
                    },

                    sessionName(conversation) {
                        return this.sessions.find(session => session.id === conversation.session_id)?.name;
                    },

                    async loadOrigin() {
                        const id = this.selectedId;

                        this.origin = null;

                        if (! this.hub || ! id) {
                            return;
                        }

                        try {
                            const { data } = await this.$axios.get(this.url('origin', id));

                            if (id === this.selectedId) {
                                this.origin = data.data;
                            }
                        } catch (error) {}
                    },

                    url(name, id) {
                        return this.urls[name].replace('__ID__', id);
                    },

                    listParams(page) {
                        return {
                            tab: this.tab,
                            search: this.search.trim() || undefined,
                            unread: this.unreadOnly ? 1 : undefined,
                            session_id: this.sessionId || undefined,
                            stage_id: this.stageFilter || undefined,
                            tag_id: this.tagFilter || undefined,
                            sort: this.sort === 'recent' ? undefined : this.sort,
                            page,
                        };
                    },

                    async loadConversations({ poll = false, more = false } = {}) {
                        const seq = ++this.listSeq;
                        const page = more ? this.page + 1 : 1;

                        if (! poll && ! more) {
                            this.loadingList = true;
                        }

                        try {
                            const { data } = await this.$axios.get(this.urls.conversations, { params: this.listParams(page) });

                            if (seq !== this.listSeq) {
                                return;
                            }

                            this.listError = false;

                            if (typeof data.unread_total === 'number' && this.baseTitle) {
                                document.title = (data.unread_total > 0 ? '(' + data.unread_total + ') ' : '') + this.baseTitle;
                            }

                            this.tabCounts = data.tab_counts || null;

                            const unreadBadge = document.querySelector('[data-wa-unread]');

                            if (unreadBadge) {
                                unreadBadge.textContent = data.unread_total;
                                unreadBadge.hidden = ! data.unread_total;
                            }

                            if (more) {
                                this.conversations = [...this.conversations, ...data.data];
                                this.page = page;
                                this.hasMore = data.has_more;
                            } else {
                                // On a refresh, keep the older pages the user has already scrolled through.
                                const oldest = data.data.length ? data.data[data.data.length - 1].sort_at : null;
                                const fresh = new Set(data.data.map(conversation => conversation.id));
                                const older = conversation => this.sort === 'waiting'
                                    ? this.page > 1 && ! fresh.has(conversation.id)
                                    : conversation.sort_at < oldest;
                                const tail = poll && data.has_more && oldest ? this.conversations.filter(older) : [];

                                this.conversations = [...data.data, ...tail];
                                this.hasMore = tail.length ? this.hasMore : data.has_more;

                                if (! tail.length) {
                                    this.page = 1;
                                }
                            }

                            const open = this.conversations.find(conversation => conversation.id === this.selectedId);

                            if (open) {
                                this.selectedConversation = open;
                            }
                        } catch (error) {
                            if (! poll) {
                                this.listError = true;
                            }
                        } finally {
                            if (seq === this.listSeq) {
                                this.loadingList = false;
                            }
                        }
                    },

                    async select(conversation) {
                        if (this.selectedId) {
                            this.drafts[this.selectedId] = this.draft;
                        }

                        this.draft = this.drafts[conversation.id] || '';
                        this.cancelRecording();
                        this.clearAttachment();
                        this.threadPresence = null;
                        this.scheduledMessages = [];
                        this.scheduleOpen = false;
                        this.panelSchedule = null;
                        this.reschedulingId = null;
                        this.selectedId = conversation.id;
                        this.selectedConversation = conversation;
                        this.panelOpen = this.hub && this.isWide() && this.panelPreferred();
                        this.messages = [];
                        this.hasMoreMessages = false;
                        this.linkOpen = false;
                        this.linkQuery = '';
                        this.linkResults = [];
                        this.leadForm = null;

                        await this.refreshThread(true);
                        this.markRead();
                    },

                    mergeMessages(fresh) {
                        const byId = new Map(this.messages.map(message => [message.id, message]));

                        fresh.forEach(message => byId.set(message.id, message));
                        this.messages = [...byId.values()].sort((a, b) => a.id - b.id);
                    },

                    async refreshThread(initial = false) {
                        const id = this.selectedId;

                        if (! id) {
                            return;
                        }

                        const element = this.$refs.thread;
                        const stick = initial || ! element || element.scrollHeight - element.scrollTop - element.clientHeight < 120;
                        const lastId = this.messages.length ? this.messages[this.messages.length - 1].id : 0;

                        if (initial) {
                            this.loadingMessages = true;
                            this.threadError = false;
                        }

                        try {
                            const { data } = await this.$axios.get(this.url('messages', id));

                            if (id !== this.selectedId) {
                                return;
                            }

                            this.mergeMessages(data.data);
                            this.threadPresence = data.presence || null;
                            this.scheduledMessages = data.scheduled || [];

                            if (initial) {
                                this.hasMoreMessages = data.has_more;
                            }

                            const arrived = data.data.some(message => message.id > lastId && message.direction === 'inbound');

                            if (arrived && ! initial && ! document.hidden) {
                                this.markRead();
                            }

                            if (stick) {
                                this.$nextTick(() => this.scrollToBottom());
                            }
                        } catch (error) {
                            if (initial) {
                                this.threadError = true;
                            }
                        } finally {
                            if (initial) {
                                this.loadingMessages = false;
                            }
                        }
                    },

                    async loadOlder() {
                        const first = this.messages[0];
                        const element = this.$refs.thread;

                        if (! first || ! element) {
                            return;
                        }

                        const previousHeight = element.scrollHeight;

                        try {
                            const { data } = await this.$axios.get(this.url('messages', this.selectedId), { params: { before_id: first.id } });

                            this.mergeMessages(data.data);
                            this.hasMoreMessages = data.has_more;

                            await this.$nextTick();
                            element.scrollTop = element.scrollHeight - previousHeight;
                        } catch (error) {
                            this.actionFailed();
                        }
                    },

                    scrollToBottom() {
                        const element = this.$refs.thread;

                        if (element) {
                            element.scrollTop = element.scrollHeight;
                        }
                    },

                    markRead() {
                        const conversation = this.current;

                        if (! conversation) {
                            return;
                        }

                        this.$axios.post(this.url('read', conversation.id))
                            .then(() => this.patch(conversation.id, { unread: 0 }))
                            .catch(() => {});
                    },

                    patch(id, fields) {
                        const item = this.conversations.find(conversation => conversation.id === id);

                        if (item) {
                            Object.assign(item, fields);
                        }

                        if (this.selectedConversation && this.selectedConversation.id === id) {
                            Object.assign(this.selectedConversation, fields);
                        }
                    },

                    async act(request) {
                        this.busy = true;

                        try {
                            return await request();
                        } catch (error) {
                            this.actionFailed();
                        } finally {
                            this.busy = false;
                        }
                    },

                    actionFailed() {
                        this.$emitter.emit('add-flash', { type: 'error', message: this.labels.action_error });
                    },

                    async setAi(paused) {
                        const id = this.current.id;
                        const data = await this.act(() => this.$axios.post(this.url('ai', id), { paused: paused ? 1 : 0 }).then(response => response.data));

                        if (data) {
                            this.patch(id, { ai: data.ai });
                        }
                    },

                    async claim(release) {
                        const id = this.selectedId;
                        const data = await this.act(() => this.$axios.post(this.url('claim', id), { release: release ? 1 : 0 }).then(response => response.data));

                        if (data) {
                            this.patch(id, { assigned: data.assigned });
                            this.loadConversations({ poll: true });
                        }
                    },

                    async setStatus(status) {
                        const id = this.selectedId;
                        const data = await this.act(() => this.$axios.post(this.url('status', id), { status }).then(response => response.data));

                        if (data) {
                            this.patch(id, { status: data.status });
                            this.loadConversations({ poll: true });
                        }
                    },

                    async searchLeads() {
                        const term = this.linkQuery.trim();

                        this.linkSearched = false;

                        if (term.length < 2) {
                            this.linkResults = [];
                            return;
                        }

                        try {
                            const { data } = await this.$axios.get(this.urls.leadSearch, { params: { q: term } });

                            if (term === this.linkQuery.trim()) {
                                this.linkResults = data.data;
                                this.linkSearched = true;
                            }
                        } catch (error) {
                            this.actionFailed();
                        }
                    },

                    async linkLead(lead) {
                        const id = this.selectedId;
                        const data = await this.act(() => this.$axios.post(this.url('link', id), { lead_id: lead ? lead.id : null }).then(response => response.data));

                        if (data) {
                            this.patch(id, { lead: data.lead });
                            this.linkOpen = false;
                            this.linkQuery = '';
                            this.linkResults = [];
                        }
                    },

                    // Pipelines and stages the operator may pick, the default pipeline and its first stage preselected.
                    async openLeadForm() {
                        const id = this.selectedId;

                        this.leadForm = { loading: true, pipelines: [], pipeline_id: null, stage_id: null };

                        try {
                            const { data } = await this.$axios.get(this.url('leadOptions', id));

                            if (! this.leadForm || this.selectedId !== id) {
                                return;
                            }

                            const pipelines = data.pipelines || [];
                            const pipeline = pipelines.find(item => item.id === data.default_pipeline_id) || pipelines[0] || null;

                            this.leadForm = {
                                loading: false,
                                pipelines,
                                pipeline_id: pipeline ? pipeline.id : null,
                                stage_id: pipeline && pipeline.stages.length ? pipeline.stages[0].id : null,
                            };
                        } catch (error) {
                            this.leadForm = null;
                            this.$emitter.emit('add-flash', {
                                type: 'error',
                                message: (error.response && error.response.data && error.response.data.message) || this.labels.action_error,
                            });
                        }
                    },

                    async createLead() {
                        const id = this.selectedId;
                        const form = this.leadForm;

                        this.busy = true;

                        try {
                            const { data } = await this.$axios.post(this.url('createLead', id), form ? { pipeline_id: form.pipeline_id, stage_id: form.stage_id } : {});

                            this.leadForm = null;
                            this.patch(id, { lead: data.lead });
                            this.loadConversations({ poll: true });
                            this.$emitter.emit('add-flash', {
                                type: 'success',
                                message: data.created ? this.labels.lead_created : this.labels.lead_linked,
                            });
                        } catch (error) {
                            this.$emitter.emit('add-flash', {
                                type: 'error',
                                message: (error.response && error.response.data && error.response.data.message) || this.labels.action_error,
                            });
                        } finally {
                            this.busy = false;
                        }
                    },

                    autosize(event) {
                        const element = event.target;

                        // Only what the operator types counts: a restored draft or a quick
                        // reply being inserted must not show "typing" to the customer.
                        if (element.value.trim() && ! element.value.startsWith('/')) {
                            this.touchTyping();
                        } else {
                            this.stopTyping();
                        }

                        element.style.height = 'auto';
                        element.style.height = Math.min(element.scrollHeight, 140) + 'px';
                    },

                    send() {
                        return this.submit(null);
                    },

                    async submit(scheduledAt) {
                        const text = this.draft.trim();
                        const id = this.selectedId;

                        if (! this.canSend || (! text && ! this.attachment)) {
                            return;
                        }

                        this.stopTyping();

                        this.sending = true;

                        try {
                            let payload = scheduledAt ? { text, scheduled_at: scheduledAt, schedule_title: this.scheduleName.trim() || undefined } : { text };

                            if (this.attachment) {
                                payload = new FormData();
                                payload.append('file', this.attachment, this.attachment.name);

                                if (text) {
                                    payload.append('text', text);
                                }

                                if (this.attachmentIsVoice) {
                                    payload.append('voice', '1');
                                }

                                if (scheduledAt) {
                                    payload.append('scheduled_at', scheduledAt);

                                    if (this.scheduleName.trim()) {
                                        payload.append('schedule_title', this.scheduleName.trim());
                                    }
                                }
                            }

                            const { data } = await this.$axios.post(this.url('send', id), payload);

                            this.draft = '';
                            delete this.drafts[id];
                            this.clearAttachment();
                            this.scheduleOpen = false;
                            this.scheduleName = '';

                            if (data.data.status === 'scheduled') {
                                this.scheduledMessages = [...this.scheduledMessages, data.data]
                                    .sort((a, b) => String(a.scheduled_at).localeCompare(String(b.scheduled_at)));
                                this.$emitter.emit('add-flash', { type: 'success', message: this.labels.scheduled_done });
                            } else {
                                this.mergeMessages([data.data]);
                                this.patch(id, { preview: text || this.typeLabel(data.data), status: 'open' });
                            }

                            await this.$nextTick();

                            if (this.$refs.composer) {
                                this.$refs.composer.style.height = 'auto';
                                this.$refs.composer.focus();
                            }

                            this.scrollToBottom();
                            this.loadConversations({ poll: true });
                        } catch (error) {
                            this.$emitter.emit('add-flash', {
                                type: 'error',
                                message: this.errorMessage(error),
                            });
                        } finally {
                            this.sending = false;
                        }
                    },

                    async loadFunnel() {
                        const conversation = this.current;

                        if (! conversation || ! conversation.lead) {
                            this.funnel = null;

                            return;
                        }

                        const id = conversation.id;

                        this.funnelLoading = true;

                        try {
                            const { data } = await this.$axios.get(this.url('funnel', id));

                            if (this.selectedId === id) {
                                this.funnel = data.data;
                            }
                        } catch (error) {
                            this.funnel = null;
                        } finally {
                            this.funnelLoading = false;
                        }
                    },

                    async funnelAction(request) {
                        const data = await this.act(() => request().then(response => response.data));

                        if (data) {
                            this.funnel = data.data;
                            this.loadConversations({ poll: true });
                        }
                    },

                    changeStage(stageId) {
                        const stage = this.funnel.stages.find(item => String(item.id) === String(stageId));
                        let lostReason;
                        let lostReasonId;

                        if (stage && stage.code === 'lost') {
                            const reasons = this.funnel.lost_reasons || [];

                            if (reasons.length) {
                                // The funnel has standard reasons: pick one by its number (Configurações → Motivos de perda).
                                const list = reasons.map((reason, index) => (index + 1) + ' - ' + reason.name).join('\n');
                                const chosen = reasons[parseInt(window.prompt(this.labels.lost_reason_pick + '\n' + list), 10) - 1];

                                if (! chosen) {
                                    this.loadFunnel();

                                    return;
                                }

                                lostReasonId = chosen.id;
                            } else {
                                lostReason = window.prompt(this.labels.lost_reason) || undefined;
                            }
                        } else if (stage && stage.code === 'won' && ! window.confirm(this.labels.won_confirm)) {
                            this.loadFunnel();

                            return;
                        }

                        this.funnelAction(() => this.$axios.post(this.url('funnelStage', this.selectedId), { stage_id: stageId, lost_reason: lostReason, lost_reason_id: lostReasonId }));
                    },

                    addTag(event) {
                        const tagId = event.target.value;

                        event.target.value = '';

                        if (tagId) {
                            this.funnelAction(() => this.$axios.post(this.url('funnelTags', this.selectedId), { tag_id: tagId }));
                        }
                    },

                    removeTag(tag) {
                        const url = this.url('funnelTagOff', this.selectedId).replace('__TAG__', tag.id);

                        this.funnelAction(() => this.$axios.delete(url));
                    },

                    signalTyping(state) {
                        const id = this.typingConversation || this.selectedId;

                        if (! this.urls.typing || ! id) {
                            return;
                        }

                        this.$axios.post(this.url('typing', id), { state }).catch(() => {});
                    },

                    /**
                     * Tells the customer's WhatsApp the operator is writing: once every 5 s
                     * while typing, and "paused" after 4 s of silence, on send or on leaving.
                     */
                    touchTyping(state = 'typing') {
                        const now = Date.now();

                        if (! this.typingActive || now - this.typingSentAt > 5000) {
                            this.typingConversation = this.selectedId;
                            this.signalTyping(state);
                            this.typingActive = true;
                            this.typingSentAt = now;
                        }

                        clearTimeout(this.typingTimer);
                        this.typingTimer = setTimeout(() => this.stopTyping(), 4000);
                    },

                    stopTyping() {
                        clearTimeout(this.typingTimer);

                        if (this.typingActive) {
                            this.signalTyping('paused');
                            this.typingActive = false;
                        }
                    },

                    openInitial() {
                        if (! this.initial) {
                            return;
                        }

                        const found = this.conversations.find(conversation => conversation.id === this.initial.id);

                        if (! found) {
                            this.conversations = [this.initial, ...this.conversations];
                        }

                        this.select(found || this.initial);
                    },

                    pad(value) {
                        return String(value).padStart(2, '0');
                    },

                    toLocalInput(date) {
                        return date.getFullYear() + '-' + this.pad(date.getMonth() + 1) + '-' + this.pad(date.getDate())
                            + 'T' + this.pad(date.getHours()) + ':' + this.pad(date.getMinutes());
                    },

                    nowLocal() {
                        return this.toLocalInput(new Date());
                    },

                    tomorrowAt9() {
                        const date = new Date();

                        date.setDate(date.getDate() + 1);
                        date.setHours(9, 0, 0, 0);

                        return this.toLocalInput(date);
                    },

                    inOneHour() {
                        return this.toLocalInput(new Date(Date.now() + 3600 * 1000));
                    },

                    scheduleLabel(iso) {
                        if (! iso) {
                            return '';
                        }

                        return new Date(iso).toLocaleString([], { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
                    },

                    toggleSchedule() {
                        this.scheduleOpen = ! this.scheduleOpen;

                        if (this.scheduleOpen && ! this.scheduleAt) {
                            this.scheduleAt = this.tomorrowAt9();
                        }
                    },

                    confirmSchedule() {
                        if (this.scheduleAt) {
                            this.submit(this.scheduleAt);
                        }
                    },

                    startReschedule(message) {
                        this.reschedulingId = message.id;
                        this.rescheduleAt = this.toLocalInput(new Date(message.scheduled_at));
                    },

                    async saveReschedule(message) {
                        const data = await this.act(() => this.$axios.put(this.url('schedule', message.id), { scheduled_at: this.rescheduleAt }).then(response => response.data));

                        if (data) {
                            this.scheduledMessages = this.scheduledMessages
                                .map(item => (item.id === message.id ? data.data : item))
                                .sort((a, b) => String(a.scheduled_at).localeCompare(String(b.scheduled_at)));
                            this.reschedulingId = null;
                        }
                    },

                    openPanelSchedule(message) {
                        this.panelSchedule = message
                            ? {
                                id: message.id,
                                title: message.scheduled_title || '',
                                at: this.toLocalInput(new Date(message.scheduled_at)),
                                text: message.content || '',
                                hasMedia: !! message.media,
                                isTemplate: message.type === 'template',
                            }
                            : { id: null, title: '', at: this.tomorrowAt9(), text: '', hasMedia: false, isTemplate: false };
                    },

                    insertIntoPanel(event) {
                        const reply = this.quickReplies.find(item => String(item.id) === String(event.target.value));

                        event.target.value = '';

                        if (reply && this.panelSchedule) {
                            this.panelSchedule.text = this.renderQuickReply(reply.body);
                        }
                    },

                    async savePanelSchedule() {
                        const form = this.panelSchedule;
                        const id = this.selectedId;

                        if (! form || ! form.at) {
                            return;
                        }

                        const text = form.text.trim();

                        if (! text && ! form.hasMedia && ! form.isTemplate) {
                            return;
                        }

                        const data = await this.act(() => (form.id
                            ? this.$axios.put(this.url('schedule', form.id), form.isTemplate
                                ? { scheduled_at: form.at, schedule_title: form.title.trim() }
                                : { scheduled_at: form.at, schedule_title: form.title.trim(), text }).then(response => response.data)
                            : this.$axios.post(this.url('send', id), { text, scheduled_at: form.at, schedule_title: form.title.trim() || undefined }).then(response => response.data)));

                        if (data) {
                            const saved = data.data;
                            const others = this.scheduledMessages.filter(item => item.id !== saved.id);

                            this.scheduledMessages = [...others, saved]
                                .sort((a, b) => String(a.scheduled_at).localeCompare(String(b.scheduled_at)));
                            this.panelSchedule = null;
                            this.$emitter.emit('add-flash', { type: 'success', message: this.labels.scheduled_done });
                        }
                    },

                    async cancelScheduled(message) {
                        if (! window.confirm(this.labels.scheduled_cancel_confirm)) {
                            return;
                        }

                        const done = await this.act(() => this.$axios.delete(this.url('schedule', message.id)).then(response => response.data));

                        if (done) {
                            this.scheduledMessages = this.scheduledMessages.filter(item => item.id !== message.id);
                        }
                    },

                    async openTemplates() {
                        this.templateModal = { loading: true, error: null, items: [], pick: '', values: [], schedule: false, at: '', title: '' };

                        try {
                            const { data } = await this.$axios.get(this.url('templates', this.selectedId));

                            this.templateModal.items = data.data;
                        } catch (error) {
                            this.templateModal.error = (error.response && error.response.data && error.response.data.message) || this.labels.template_load_error;
                        } finally {
                            if (this.templateModal) {
                                this.templateModal.loading = false;
                            }
                        }
                    },

                    onPickTemplate() {
                        // A template with its variables mapped in the CRM arrives pre-filled for this lead.
                        const template = this.pickedTemplate;

                        this.templateModal.values = template && template.suggested ? [...template.suggested] : [];
                    },

                    async sendTemplate() {
                        const template = this.pickedTemplate;
                        const id = this.selectedId;

                        if (! template) {
                            return;
                        }

                        const variables = Array.from({ length: template.variables }, (_, index) => (this.templateModal.values[index] || '').trim());

                        if (variables.some(value => ! value)) {
                            this.flash(this.labels.template_variables);

                            return;
                        }

                        this.busy = true;

                        try {
                            const payload = { name: template.name, language: template.language, variables };

                            if (this.templateModal.schedule && this.templateModal.at) {
                                payload.scheduled_at = this.templateModal.at;
                                payload.schedule_title = this.templateModal.title.trim() || undefined;
                            }

                            const { data } = await this.$axios.post(this.url('sendTemplate', id), payload);

                            this.templateModal = null;

                            if (data.data.status === 'scheduled') {
                                this.scheduledMessages = [...this.scheduledMessages, data.data]
                                    .sort((a, b) => String(a.scheduled_at).localeCompare(String(b.scheduled_at)));
                                this.$emitter.emit('add-flash', { type: 'success', message: this.labels.scheduled_done });
                            } else {
                                this.mergeMessages([data.data]);
                                this.patch(id, { preview: data.data.content, status: 'open' });
                                this.$nextTick(() => this.scrollToBottom());
                                this.loadConversations({ poll: true });
                            }
                        } catch (error) {
                            this.flash(this.errorMessage(error));
                        } finally {
                            this.busy = false;
                        }
                    },

                    async loadQuickReplies() {
                        try {
                            const { data } = await this.$axios.get(this.urls.quickReplies);

                            this.quickReplies = data.data;
                        } catch (error) {
                            // The shortcut just stays unavailable; sending still works.
                        }
                    },

                    openQuickReplies() {
                        this.quickDismissed = false;
                        this.draft = '/';

                        this.$nextTick(() => this.$refs.composer && this.$refs.composer.focus());
                    },

                    renderQuickReply(body) {
                        const conversation = this.current || {};
                        const full = (conversation.name || '').trim();
                        const values = {
                            nome: full.split(/\s+/)[0] || '',
                            nome_completo: full,
                            telefone: conversation.phone ? '+' + conversation.phone : '',
                            atendente: this.currentUserName,
                        };

                        return body
                            .replace(/\{\{\s*(\w+)\s*\}\}/g, (match, key) => (key in values ? values[key] : match))
                            .replace(/[ \t]+([,.!?;:])/g, '$1')
                            .replace(/[ \t]{2,}/g, ' ');
                    },

                    insertQuickReply(reply) {
                        this.draft = this.renderQuickReply(reply.body);
                        this.quickDismissed = true;

                        this.$nextTick(() => {
                            const element = this.$refs.composer;

                            if (element) {
                                element.focus();
                                element.style.height = 'auto';
                                element.style.height = Math.min(element.scrollHeight, 140) + 'px';
                            }
                        });
                    },

                    composerKey(event) {
                        const matches = this.quickMatches;

                        if (matches.length) {
                            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                                event.preventDefault();
                                const step = event.key === 'ArrowDown' ? 1 : -1;

                                this.quickIndex = (this.quickIndex + step + matches.length) % matches.length;

                                // The list shows every reply and scrolls: keep the highlighted one in view.
                                this.$nextTick(() => document.querySelector('.wa-qr-item.is-active')?.scrollIntoView({ block: 'nearest' }));

                                return;
                            }

                            if (event.key === 'Enter' || event.key === 'Tab') {
                                event.preventDefault();
                                this.insertQuickReply(matches[Math.min(this.quickIndex, matches.length - 1)]);

                                return;
                            }

                            if (event.key === 'Escape') {
                                event.preventDefault();
                                this.quickDismissed = true;

                                return;
                            }
                        }

                        if (event.key === 'Enter' && ! event.shiftKey && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
                            event.preventDefault();
                            this.send();
                        }
                    },

                    errorMessage(error) {
                        const response = error.response;

                        if (response && response.status === 413) {
                            return this.labels.file_too_large;
                        }

                        const errors = response && response.data && response.data.errors;

                        if (errors) {
                            return Object.values(errors).flat()[0];
                        }

                        return (response && response.data && response.data.message) || this.labels.action_error;
                    },

                    flash(message) {
                        this.$emitter.emit('add-flash', { type: 'error', message });
                    },

                    setAttachment(file, isVoice = false) {
                        if (file.size > 16 * 1024 * 1024) {
                            this.flash(this.labels.file_too_large);

                            return;
                        }

                        this.clearAttachment();
                        this.attachment = file;
                        this.attachmentIsVoice = isVoice;

                        if (file.type.startsWith('image/') || file.type.startsWith('audio/')) {
                            this.attachmentUrl = URL.createObjectURL(file);
                        }
                    },

                    clearAttachment() {
                        if (this.attachmentUrl) {
                            URL.revokeObjectURL(this.attachmentUrl);
                        }

                        this.attachment = null;
                        this.attachmentUrl = null;
                        this.attachmentIsVoice = false;

                        if (this.$refs.file) {
                            this.$refs.file.value = '';
                        }
                    },

                    pickFile(event) {
                        const file = event.target.files && event.target.files[0];

                        if (file) {
                            this.setAttachment(file);
                        }
                    },

                    async startRecording() {
                        if (this.recording) {
                            return;
                        }

                        if (! navigator.mediaDevices || ! window.MediaRecorder) {
                            this.flash(this.labels.mic_unsupported);

                            return;
                        }

                        let stream;

                        try {
                            stream = await navigator.mediaDevices.getUserMedia({ audio: true });
                        } catch (error) {
                            this.flash(this.labels.mic_denied);

                            return;
                        }

                        const type = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4'].find(candidate => MediaRecorder.isTypeSupported(candidate));
                        const chunks = [];
                        const recorder = new MediaRecorder(stream, type ? { mimeType: type } : undefined);

                        recorder.ondataavailable = event => {
                            if (event.data && event.data.size) {
                                chunks.push(event.data);
                            }
                        };

                        recorder.onstop = () => {
                            stream.getTracks().forEach(track => track.stop());

                            if (recorder.discard || ! chunks.length) {
                                return;
                            }

                            const mime = (recorder.mimeType || type || 'audio/webm').split(';')[0];
                            const extension = mime.includes('mp4') ? 'm4a' : (mime.includes('ogg') ? 'ogg' : 'webm');

                            this.setAttachment(new File(chunks, 'audio-' + Date.now() + '.' + extension, { type: mime }), true);
                        };

                        this.recorder = recorder;
                        this.recordSeconds = 0;
                        this.recording = true;
                        this.touchTyping('recording');
                        this.recordTimer = setInterval(() => { this.recordSeconds += 1; }, 1000);

                        recorder.start();
                    },

                    finishRecording(discard) {
                        clearInterval(this.recordTimer);

                        if (this.recorder) {
                            this.recorder.discard = discard;

                            if (this.recorder.state !== 'inactive') {
                                this.recorder.stop();
                            }
                        }

                        this.recorder = null;
                        this.recording = false;
                        this.stopTyping();
                    },

                    stopRecording() {
                        this.finishRecording(false);
                    },

                    cancelRecording() {
                        if (this.recording) {
                            this.finishRecording(true);
                        }
                    },

                    async retry(message) {
                        const data = await this.act(() => this.$axios.post(this.url('retry', message.id)).then(response => response.data));

                        if (data) {
                            this.mergeMessages([data.data]);
                            this.$nextTick(() => this.scrollToBottom());
                        }
                    },

                    displayName(conversation) {
                        return conversation.name || (conversation.phone ? '+' + conversation.phone : this.labels.unknown);
                    },

                    initials(conversation) {
                        const name = (conversation.name || '').trim();

                        return name ? name.split(/\s+/).slice(0, 2).map(part => part[0]).join('').toUpperCase() : '#';
                    },

                    listTime(iso) {
                        if (! iso) {
                            return '';
                        }

                        const date = new Date(iso);

                        return date.toDateString() === new Date().toDateString()
                            ? this.clock(iso)
                            : date.toLocaleDateString([], { day: '2-digit', month: '2-digit' });
                    },

                    clock(iso) {
                        return new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                    },

                    dayLabel(iso) {
                        const date = new Date(iso);
                        const yesterday = new Date();

                        yesterday.setDate(yesterday.getDate() - 1);

                        if (date.toDateString() === new Date().toDateString()) {
                            return this.labels.today;
                        }

                        return date.toDateString() === yesterday.toDateString()
                            ? this.labels.yesterday
                            : date.toLocaleDateString([], { day: '2-digit', month: 'long', year: 'numeric' });
                    },

                    tick(message) {
                        return { queued: '…', sending: '…', sent: '✓', delivered: '✓✓', read: '✓✓', failed: '!' }[message.status] || '';
                    },

                    presenceLabel(state) {
                        return state === 'recording' ? this.labels.recording_audio : this.labels.typing;
                    },

                    typeLabel(message) {
                        return this.labels.types[message.type] || this.labels.types.text;
                    },
                },
            });
        </script>
    @endPushOnce
</x-admin::layouts>
