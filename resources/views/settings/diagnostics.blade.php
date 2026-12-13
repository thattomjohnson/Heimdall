@extends('layouts.app')

{{-- heimdall-gusgato 0.9.0: is everything in the background working? Admin only. --}}
@section('content')
<?php
    $ago = fn ($time) => $time ? $time->diffForHumans() : 'never';
    $mark = fn (bool $ok) => $ok ? '<span class="diag-ok">OK</span>' : '<span class="diag-bad">Check</span>';
?>
<section class="module-container">
    <header>
        <div class="section-title">Diagnostics</div>
        <div class="module-actions">
            <a href="{{ route('settings.index') }}" class="button"><i class="fas fa-gear"></i><span>Settings</span></a>
        </div>
    </header>
    <table class="table table-hover diag">
        <tbody>
            <tr><td>Version</td><td colspan="2">heimdall-gusgato {{ $version }} · PHP {{ $php }}</td></tr>
            <tr>
                <td>Scheduler</td>
                <td>{!! $mark($scheduler_ok) !!}</td>
                <td>Last tile check {{ $ago($last_status_run) }}.@unless($scheduler_ok) It should run every minute: check that the container's scheduler service is running.@endunless</td>
            </tr>
            <tr>
                <?php $stuck = $oldest_job && $oldest_job < now()->subMinutes(5)->timestamp; ?>
                <td>Queue</td>
                <td>{!! $mark(! $stuck && ! $jobs_failed) !!}</td>
                <td>
                    {{ $jobs_waiting ?? 0 }} waiting, {{ $jobs_failed ?? 0 }} failed.
                    @if($stuck) The oldest has waited since {{ \Illuminate\Support\Carbon::createFromTimestamp($oldest_job)->diffForHumans() }}: check that the queue worker is running.@endif
                </td>
            </tr>
        </tbody>
    </table>
</section>

<section class="module-container">
    <header><div class="section-title">Widget feeds</div></header>
    <table class="table table-hover diag">
        <thead><tr><th>Feed</th><th>State</th><th>Last update</th><th>Last error</th></tr></thead>
        <tbody>
            @foreach($feeds as $key => $feed)
            <tr>
                <td>{{ ucfirst($key) }}</td>
                @if(! $feed['configured'])
                <td><span class="diag-off">Not set up</span></td><td>–</td><td>–</td>
                @else
                <?php $stale = ! $feed['fetched_at'] || $feed['fetched_at']->lt(now()->subSeconds($feed['interval'] * 3)); ?>
                <td>{!! $mark($feed['ok'] && ! $stale) !!}</td>
                <td>{{ $ago($feed['fetched_at']) }} (every {{ intdiv($feed['interval'], 60) ?: 1 }} min, last try {{ $ago($feed['attempted_at']) }})</td>
                <td>{{ $feed['ok'] ? '–' : ($feed['error'] ?? '–') }}</td>
                @endif
            </tr>
            @endforeach
        </tbody>
    </table>
</section>

<section class="module-container">
    <header><div class="section-title">Tile status</div></header>
    <table class="table table-hover diag">
        <tbody>
            <tr><td>Tiles</td><td>{{ $tiles }} in all: {{ $up }} up, {{ $down->count() }} down, {{ $unchecked }} without a web address. {{ $checked }} checked in the last 5 minutes.</td></tr>
            @foreach($down as $row)
            <tr><td>{{ $row['title'] }}</td><td><span class="diag-bad">Down</span> {{ $row['status']->error ?? 'no answer' }} · {{ $ago($row['status']->checked_at) }}</td></tr>
            @endforeach
        </tbody>
    </table>
</section>
@endsection
