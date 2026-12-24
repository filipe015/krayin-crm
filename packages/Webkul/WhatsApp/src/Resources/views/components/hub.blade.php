{{-- WhatsApp area with its own menu (WHATSAPP_HUB). Turned off, the page is rendered as it always was. --}}
@php
    $items = ! config('whatsapp.hub') ? collect() : collect([
        ['whatsapp', 'admin.whatsapp.inbox.index', 'admin.whatsapp.inbox.*', 'conversations', 'M4 5h16v11H9l-5 4z'],
        ['whatsapp.quick-replies', 'admin.whatsapp.quick-replies.index', 'admin.whatsapp.quick-replies.*', 'quick_replies', 'M13 2L5 14h6l-1 8 9-13h-6z'],
        ['whatsapp.templates', 'admin.whatsapp.templates.index', 'admin.whatsapp.templates.*', 'templates', 'M6 3h9l4 4v14H6zM9 11h7M9 15h7'],
        ['whatsapp.campaigns', 'admin.whatsapp.campaigns.index', 'admin.whatsapp.campaigns.*', 'campaigns', 'M4 10v4h4l8 5V5l-8 5zM19 9c1.3 1.8 1.3 4.200 0 6'],
        ['settings.automation.automations', 'admin.automations.index', 'admin.automations.*', 'automations', 'M4 4h6v5H4zM14 15h6v5h-6zM7 9v8.500h7'],
        ['ai-agent', 'admin.ai-agent.index', 'admin.ai-agent.*', 'ai_agent', 'M5 9h14v10H5zM12 9V5M9 13v2M15 13v2M2 13v3M22 13v3'],
        ['whatsapp.connections', 'admin.whatsapp.connections.index', 'admin.whatsapp.connections.*', 'connections', 'M10 14a4 4 0 006 0l3-3a4 4 0 00-6-6l-1 1M14 10a4 4 0 00-6 0l-3 3a4 4 0 006 6l1-1'],
    ])
        // Automations has a switch of its own: off, its screen is a 404.
        ->reject(fn ($item) => $item[3] === 'automations' && ! config('automations.enabled'))
        ->filter(fn ($item) => Route::has($item[1]) && bouncer()->hasPermission($item[0]));
@endphp

@if ($items->isEmpty())
    {{ $slot }}
@else
    {{-- The CRM menu starts collapsed here, to give the columns room. Not saved: the other pages keep the user's choice. --}}
    <script>
        document.currentScript.closest('[ref="appLayout"]')?.classList.add('sidebar-collapsed');
    </script>

    <div class="wa-hub">
        <nav class="wa-hub-nav" aria-label="@lang('whatsapp::app.hub.menu')">
            <strong class="wa-hub-title">@lang('whatsapp::app.menu.inbox')</strong>

            @foreach ($items as [$permission, $route, $pattern, $label, $icon])
                <a
                    href="{{ route($route) }}"
                    class="wa-hub-link {{ request()->routeIs($pattern) ? 'is-active' : '' }}"
                    @if (request()->routeIs($pattern)) aria-current="page" @endif
                >
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $icon }}"></path></svg>
                    <span>@lang('whatsapp::app.hub.'.$label)</span>

                    @if ($label === 'conversations')
                        <span class="wa-hub-badge" data-wa-unread hidden></span>
                    @endif
                </a>
            @endforeach
        </nav>

        <div class="wa-hub-main">
            {{ $slot }}
        </div>
    </div>

    @pushOnce('scripts')
        <style>
            .wa-hub{display:flex;align-items:flex-start;gap:16px}
            .wa-hub-main{flex:1;min-width:0}
            .wa-hub-nav{position:sticky;top:0;display:flex;flex:none;flex-direction:column;gap:2px;width:196px;padding:14px 10px;border:1px solid #e5e7eb;border-radius:8px;background:#fff;color:#374151;font-size:14px}
            .wa-hub-title{padding:0 10px 10px;color:#111827;font-size:18px}
            .wa-hub-link{display:flex;align-items:center;gap:10px;min-height:42px;padding:0 10px;border-radius:8px;font-weight:500;white-space:nowrap}
            .wa-hub-link svg{flex:none}
            .wa-hub-link:hover{background:#f3f4f6}
            .wa-hub-link.is-active{background:#e0f0fa;color:#074e79;font-weight:600}
            .wa-hub-badge{margin-left:auto;padding:1px 7px;border-radius:10px;background:#15803d;color:#fff;font-size:12px;font-weight:600}
            .dark .wa-hub-nav{border-color:#1f2937;background:#111827;color:#d1d5db}
            .dark .wa-hub-title{color:#f9fafb}
            .dark .wa-hub-link:hover{background:#1f2937}
            .dark .wa-hub-link.is-active{background:#0c4a6e;color:#e0f2fe}
            @media (max-width:1023px){.wa-hub{flex-direction:column;align-items:stretch;gap:10px}.wa-hub-nav{position:static;flex-direction:row;width:auto;padding:6px;overflow-x:auto}.wa-hub-title{display:none}.wa-hub-badge{margin-left:0}}
        </style>
    @endPushOnce
@endif
