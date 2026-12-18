{{-- heimdall-gusgato: the Glass dashboard. Upstream's dashboard stays at /classic. --}}
<?php
    $bg = \App\Setting::fetch('background_image');
    $phone_bg = $appearance->phone_image;
    $body_style = '--accent: '.$appearance->accentColour().'; --accent-ink: '.$appearance->accentInk()
        .'; --dim: '.($appearance->dim / 100).'; --blur: '.$appearance->blur.'px'
        .'; --focus: '.$appearance->focus_x.'% '.$appearance->focus_y.'%;';
    if ($bg) $body_style .= " --bg-image: url('".asset('storage/'.$bg)."');";
    if ($phone_bg) $body_style .= " --bg-image-phone: url('".asset('storage/'.$phone_bg)."');";
    $search_on = (bool) \App\Setting::fetch('homepage_search');
    $provider = $search_on ? \App\Setting::fetch('search_provider') : null;
    $provider = ($provider && $provider !== 'none') ? $provider : null;
    $multi_user = ! ($allusers->count() <= 1 || config('app.auth_roles_enable'));
    $hour = (int) now()->format('G');
    $greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
    // Same rule as the "allowed" middleware on /widgets/data: a public_front visitor sees the dash, not the feeds.
    $live_data = $current_user->isOpenToVisitor()
        ? ['feeds' => \App\Feed::snapshot(), 'now' => now()->toIso8601String()]
        : null;
?>
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name') }}</title>
    <link rel="icon" type="image/png" sizes="192x192" href="{{ asset('android-icon-192x192.png') }}">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('favicon-32x32.png') }}">
    @include('partials.pwa', ['pwa_accent' => $appearance->accentColour(), 'pwa_status_bar' => 'black-translucent'])
    @if(config('app.url') !== 'http://localhost')
    <base href="{{ config('app.url') }}">
    @else
    <base href="{{ url('') }}">
    @endif
    @vite(['resources/assets/glass/glass.scss', 'resources/assets/glass/glass.js'])
    <style id="custom_css">
    /* editable using the 'Settings > Advanced > Custom CSS' option */
    {!! \App\Setting::fetch('custom_css') !!}
    </style>
</head>
<body class="glass-body{{ $bg ? ' has-bg' : '' }}{{ $phone_bg ? ' has-phone-bg' : '' }}" style="{{ $body_style }}">
<div class="glass-bg" aria-hidden="true"></div>
<div class="glass-page" id="glass" data-save-url="{{ route('widgets.update') }}" data-live-url="{{ $live_data ? route('widgets.data') : '' }}">

    <header class="glass-header">
        <form class="glass glass-search" role="search" @if($provider) action="{{ url('search') }}" method="get"{!! getLinkTargetAttribute() !!} @endif>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <label for="glass-q" class="sr-only">{{ $provider ? 'Search apps or the web' : 'Search apps' }}</label>
            @if($provider)<input type="hidden" name="provider" value="{{ $provider }}">@endif
            <input id="glass-q" name="q" type="search" autocomplete="off" placeholder="{{ $provider ? 'Search apps, or the web' : 'Search apps' }}">
        </form>
        <div class="glass-header-actions">
            @if($enable_auth_admin_controls)
            <button type="button" class="glass glass-btn edit-only-hide" id="glass-edit">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                <span>Edit layout</span>
            </button>
            <details class="glass-menu">
                <summary class="glass glass-btn glass-icon-btn" aria-label="Menu">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
                </summary>
                <nav class="glass glass-menu-list" aria-label="Manage">
                    <button type="button" id="glass-appearance-open">Appearance</button>
                    @if(\App\User::currentIsAdmin())
                    <a href="{{ route('settings.applications') }}">Applications</a>
                    <a href="{{ route('items.index') }}">Apps</a>
                    <a href="{{ route('tags.index') }}">Tags</a>
                    @endif
                    @if($current_user->isAdmin() && ! config('app.auth_roles_enable'))
                    <a href="{{ route('users.index') }}">Users</a>
                    @endif
                    <a href="{{ route('settings.index') }}">Settings</a>
                    <a href="{{ route('dash.classic') }}">Classic dashboard</a>
                </nav>
            </details>
            @endif
            @if($multi_user)
            <a class="glass glass-btn glass-user" href="{{ route('user.select') }}" aria-label="Switch user (signed in as {{ $current_user->username }})">
                @if($current_user->avatar)
                <img src="{{ asset('/storage/'.$current_user->avatar) }}" alt="">
                @else
                <span>{{ mb_strtoupper(mb_substr($current_user->username, 0, 1)) }}</span>
                @endif
            </a>
            @endif
        </div>
    </header>

    @if ($message = Session::get('success'))
    <p class="glass glass-flash" role="status">{{ $message }}</p>
    @endif
    @if ($errors->has('apps'))
    <p class="glass glass-flash" role="status">{{ $errors->first('apps') }}</p>
    @endif

    @if($enable_auth_admin_controls)
    <div class="glass glass-editbar" id="glass-editbar" hidden>
        <p>Drag a widget by its handle; it snaps to the grid. Drag its bottom-right corner to resize.</p>
        <details class="glass-menu">
            <summary class="glass-btn glass-btn-outline">Add widget</summary>
            <div class="glass glass-menu-list" role="group" aria-label="Widgets you can add">
                <button type="button" data-add="tpl-clock">Clock</button>
                <button type="button" data-add="tpl-weather">Weather</button>
                <button type="button" data-add="tpl-internet">Internet</button>
                <button type="button" data-add="tpl-calendar">Calendar</button>
                <button type="button" data-add="tpl-das">DAS 1 space</button>
                <button type="button" data-add="tpl-attention">Needs attention</button>
                <button type="button" data-add="tpl-apps-all">Apps: all</button>
                @foreach($tags as $tag)
                <button type="button" data-add="tpl-apps-{{ $tag->id }}">Apps: {{ $tag->title }}</button>
                @endforeach
            </div>
        </details>
        <button type="button" class="glass-btn glass-btn-outline" id="glass-undo" title="Undo (Ctrl+Z or ⌘Z)" disabled>Undo</button>
        <button type="button" class="glass-btn glass-btn-outline" id="glass-cancel">Cancel</button>
        <button type="button" class="glass-btn glass-btn-accent" id="glass-save">Save layout</button>
        <p class="glass-save-status" id="glass-status" role="status" aria-live="polite"></p>
    </div>
    @endif

    @if($enable_auth_admin_controls)
    @include('glass.appearance')
    @endif

    <main class="grid-stack" id="glass-grid" aria-label="Dashboard">
        @foreach($widgets as $widget)
            @include('glass.widget', ['widget' => $widget])
        @endforeach
    </main>

    @if($apps->isEmpty())
    @if(\App\User::currentIsAdmin())
    <p class="glass glass-empty">No apps pinned yet. <a href="{{ route('items.create') }}">Add an app</a>, give it out in <a href="{{ route('settings.applications') }}">Applications</a>, or pin one on the <a href="{{ route('dash.classic') }}">Classic dashboard</a>.</p>
    @else
    <p class="glass glass-empty">No apps pinned yet. Pin the apps you've been given on the <a href="{{ route('dash.classic') }}">Classic dashboard</a>, or ask an admin for more.</p>
    @endif
    @endif
</div>

@if($enable_auth_admin_controls)
<template id="tpl-clock">@include('glass.widget', ['widget' => new \App\Widget(['type' => 'clock', 'w' => 4, 'h' => 3])])</template>
@foreach(\App\Widget::LIVE as $live)
<template id="tpl-{{ $live }}">@include('glass.widget', ['widget' => new \App\Widget(['type' => $live, 'w' => \App\Widget::TYPES[$live]['w'], 'h' => \App\Widget::TYPES[$live]['h']])])</template>
@endforeach
<template id="tpl-apps-all">@include('glass.widget', ['widget' => new \App\Widget(['type' => 'apps', 'w' => 12, 'h' => 4, 'config' => ['tag' => 'all']])])</template>
@foreach($tags as $tag)
<template id="tpl-apps-{{ $tag->id }}">@include('glass.widget', ['widget' => new \App\Widget(['type' => 'apps', 'w' => 6, 'h' => 4, 'config' => ['tag' => (string) $tag->id]])])</template>
@endforeach
@endif

{{-- Live widget data as cached right now, so widgets draw at once; glass.js then polls /widgets/data. --}}
<script type="application/json" id="live-data">{!! json_encode($live_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>

<script id="custom_js">
/* editable using the 'Settings > Advanced > Custom JavaScript' option */
{!! \App\Setting::fetch('custom_js') !!}
</script>
</body>
</html>
