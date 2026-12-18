{{-- heimdall-gusgato: live widgets above the classic tiles. Same widgets (and
     positions) as the Glass dashboard, minus the Apps widgets: the classic
     tiles below already show the apps. glass.js runs this grid too. --}}
<?php
    $appearance = \App\Appearance::forUser($current_user);
    $classic_widgets = \App\Widget::forUser($current_user)
        ->reject(fn ($widget) => $widget->type === 'apps')->values();
    // Same rule as the "allowed" middleware on /widgets/data: a public_front visitor sees the dash, not the feeds.
    $live_data = $current_user->isOpenToVisitor()
        ? ['feeds' => \App\Feed::snapshot(), 'now' => now()->toIso8601String()]
        : null;
    $widgets_style = '--accent: '.$appearance->accentColour().'; --accent-ink: '.$appearance->accentInk()
        .'; --blur: '.$appearance->blur.'px;';
?>
@if($classic_widgets->isNotEmpty() || $enable_auth_admin_controls)
@vite(['resources/assets/glass/classic.scss', 'resources/assets/glass/glass.js'])
<div class="classic-widgets{{ $classic_widgets->isEmpty() ? ' is-empty' : '' }}" style="{{ $widgets_style }}">
    <div class="glass-page" id="glass" data-save-url="{{ route('widgets.update') }}" data-save-scope="classic" data-live-url="{{ $live_data ? route('widgets.data') : '' }}">
        @if($enable_auth_admin_controls)
        <div class="classic-widgets-bar">
            <button type="button" class="glass glass-btn glass-btn-outline" id="glass-edit">{{ $classic_widgets->isEmpty() ? 'Add widgets' : 'Edit widgets' }}</button>
        </div>
        <div class="glass glass-editbar" id="glass-editbar" hidden>
            <p>Drag a widget by its handle; it snaps to the grid. Drag its bottom-right corner to resize. These widgets are on your Glass dashboard too.</p>
            <details class="glass-menu">
                <summary class="glass-btn glass-btn-outline">Add widget</summary>
                <div class="glass glass-menu-list" role="group" aria-label="Widgets you can add">
                    <button type="button" data-add="tpl-clock">Clock</button>
                    <button type="button" data-add="tpl-weather">Weather</button>
                    <button type="button" data-add="tpl-internet">Internet</button>
                    <button type="button" data-add="tpl-calendar">Calendar</button>
                    <button type="button" data-add="tpl-das">DAS 1 space</button>
                    <button type="button" data-add="tpl-attention">Needs attention</button>
                </div>
            </details>
            <button type="button" class="glass-btn glass-btn-outline" id="glass-undo" title="Undo (Ctrl+Z or ⌘Z)" disabled>Undo</button>
            <button type="button" class="glass-btn glass-btn-outline" id="glass-cancel">Cancel</button>
            <button type="button" class="glass-btn glass-btn-accent" id="glass-save">Save widgets</button>
            <p class="glass-save-status" id="glass-status" role="status" aria-live="polite"></p>
        </div>
        @endif

        <div class="grid-stack" id="glass-grid" aria-label="Widgets">
            @foreach($classic_widgets as $widget)
                @include('glass.widget', ['widget' => $widget])
            @endforeach
        </div>
    </div>

    @if($enable_auth_admin_controls)
    <template id="tpl-clock">@include('glass.widget', ['widget' => new \App\Widget(['type' => 'clock', 'w' => 4, 'h' => 3])])</template>
    @foreach(\App\Widget::LIVE as $live)
    <template id="tpl-{{ $live }}">@include('glass.widget', ['widget' => new \App\Widget(['type' => $live, 'w' => \App\Widget::TYPES[$live]['w'], 'h' => \App\Widget::TYPES[$live]['h']])])</template>
    @endforeach
    @endif

    {{-- Live widget data as cached right now, so widgets draw at once; glass.js then polls /widgets/data. --}}
    <script type="application/json" id="live-data">{!! json_encode($live_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
</div>
@endif
