<x-admin::layouts>
    <x-slot:title>
        @lang('whatsapp::app.campaigns.title')
    </x-slot>

    @pushOnce('scripts')
        @include('whatsapp::campaigns.styles')
    @endPushOnce

    <x-whatsapp::hub>
    <div class="cp">
        <h1>@lang('whatsapp::app.campaigns.title')</h1>

        <div class="cp-warn">
            <strong>@lang('whatsapp::app.campaigns.missing_title')</strong><br>
            @lang('whatsapp::app.campaigns.missing_tables')
        </div>

        <p class="cp-muted">@lang('whatsapp::app.campaigns.missing_hint')</p>
    </div>
    </x-whatsapp::hub>
</x-admin::layouts>
