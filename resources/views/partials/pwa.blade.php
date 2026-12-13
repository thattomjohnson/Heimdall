{{-- heimdall-gusgato (0.8.0): install to the home screen. One icon for everyone; the bar tint
     follows the shown user's accent. Glass draws under the iPhone status bar (it pads for the
     safe area); Classic and the sign-in pages keep a plain dark bar. --}}
<?php
    $pwa_accent = $pwa_accent ?? \App\Appearance::forUser(\App\User::currentUser())->accentColour();
    $pwa_status_bar = $pwa_status_bar ?? 'black';
?>
<link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
<link rel="apple-touch-icon" sizes="180x180" href="{{ asset('img/pwa/icon-180.png') }}">
<meta name="theme-color" content="{{ $pwa_accent }}">
<meta name="application-name" content="Heimdall">
<meta name="apple-mobile-web-app-title" content="Heimdall">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="{{ $pwa_status_bar }}">
<script>
    // The service worker only shows an offline page; browsers allow it on HTTPS (or localhost) only.
    if ('serviceWorker' in navigator && window.isSecureContext) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register(@json(asset('sw.js'))).catch(function () {});
        });
    }
</script>
