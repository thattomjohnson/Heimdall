@extends('layouts.app')

{{-- heimdall-gusgato 0.10.0: who gets which app and tag. Admin only. --}}
@section('content')
<section class="module-container library">
    <header>
        <div class="section-title">Applications</div>
        <div class="module-actions">
            <a href="{{ route('items.create') }}" class="button"><i class="fas fa-plus"></i><span>Add app</span></a>
            <a href="{{ route('tags.create') }}" class="button"><i class="fas fa-tag"></i><span>Add tag</span></a>
            <a href="{{ route('items.index') }}" class="button"><i class="fas fa-list"></i><span>All apps</span></a>
            <a href="{{ route('settings.index') }}" class="button"><i class="fas fa-gear"></i><span>Settings</span></a>
        </div>
    </header>
    <p class="library-help">Tick who sees each app and tag. <strong>Everyone</strong> also gives it to users added later. Users choose their own order, what's pinned and which widgets they show.</p>

    <form method="POST" action="{{ route('settings.applications') }}">
        @csrf
        <div class="library-scroll">
        <table class="table table-hover library-grid">
            <thead>
                <tr>
                    <th>App</th>
                    <th class="text-center">Everyone</th>
                    @foreach($users as $user)
                    <th class="text-center">{{ $user->username }}@if($user->isAdmin()) <span class="library-admin" title="Admin">★</span>@endif</th>
                    @endforeach
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @foreach(['Tags' => $tags, 'Apps' => $apps] as $heading => $entries)
                <tr class="library-heading"><th colspan="{{ $users->count() + 3 }}">{{ $heading }}</th></tr>
                @forelse($entries as $entry)
                <?php $given = $assigned[$entry->id] ?? []; ?>
                <tr data-entry="{{ $entry->id }}">
                    <td>{{ $entry->title }}</td>
                    <td class="text-center">
                        <input type="checkbox" class="library-everyone" name="everyone[{{ $entry->id }}]" value="1" aria-label="{{ $entry->title }}: everyone" @checked($entry->for_everyone)>
                    </td>
                    @foreach($users as $user)
                    <td class="text-center">
                        <input type="checkbox" class="library-user" name="assign[{{ $entry->id }}][]" value="{{ $user->id }}" aria-label="{{ $entry->title }}: {{ $user->username }}" @checked($entry->for_everyone || in_array($user->id, $given, true)) @disabled($entry->for_everyone)>
                    </td>
                    @endforeach
                    <td class="text-center">
                        <a href="{{ route($entry->type == 1 ? 'tags.edit' : 'items.edit', [$entry->id]) }}" title="Edit {{ $entry->title }}"><i class="fas fa-edit"></i></a>
                    </td>
                </tr>
                @empty
                <tr><td colspan="{{ $users->count() + 3 }}" class="form-error text-center">None yet</td></tr>
                @endforelse
                @endforeach
            </tbody>
        </table>
        </div>
        <div class="module-actions library-save">
            <button type="submit" class="button"><i class="fa fa-save"></i><span>{{ __('app.buttons.save') }}</span></button>
        </div>
    </form>
</section>
<script>
    // Everyone ticks (and locks) the row's user boxes; unticking it unlocks them as they were.
    document.querySelectorAll('.library-everyone').forEach(function (box) {
        box.addEventListener('change', function () {
            box.closest('tr').querySelectorAll('.library-user').forEach(function (user) {
                if (box.checked) {
                    user.dataset.was = user.checked ? '1' : '';
                    user.checked = true;
                } else if (user.dataset.was !== undefined) {
                    user.checked = user.dataset.was === '1';
                }
                user.disabled = box.checked;
            });
        });
    });
</script>
@endsection
