{{-- heimdall-gusgato: choose a new password from an emailed link. --}}
@extends('layouts.app')

@section('content')
<form method="POST" action="{{ route('password.update') }}">
    {{ csrf_field() }}
    <input type="hidden" name="token" value="{{ $token }}">
    <div class="userlist">
        <div class="user reset-box">
            <h2 class="reset-title">Choose a new password</h2>
            <label for="email" class="sr-only">Email address</label>
            <input id="email" type="email" class="form-control" name="email" value="{{ old('email', $email) }}" placeholder="Email address" autocomplete="email" required>
            <label for="new-password" class="sr-only">New password</label>
            <input id="new-password" type="password" class="form-control" name="password" placeholder="New password (8 characters or more)" autocomplete="new-password" required autofocus>
            <label for="password-confirm" class="sr-only">New password again</label>
            <input id="password-confirm" type="password" class="form-control" name="password_confirmation" placeholder="New password again" autocomplete="new-password" required>
            @foreach ($errors->all() as $error)
            <p class="reset-error">{{ $error }}</p>
            @endforeach
            <button type="submit" class="btn btn-primary">Set password</button>
        </div>
    </div>
</form>
@endsection
