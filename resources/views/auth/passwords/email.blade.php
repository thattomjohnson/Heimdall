{{-- heimdall-gusgato: ask for a password reset link. --}}
@extends('layouts.app')

@section('content')
<form method="POST" action="{{ route('password.email') }}">
    {{ csrf_field() }}
    <div class="userlist">
        <div class="user reset-box">
            <h2 class="reset-title">Forgot your password?</h2>
            @if (session('status'))
            <p class="reset-msg" role="status">{{ session('status') }}</p>
            @else
            <p class="reset-msg">Enter the email address on your account and we'll send you a link to choose a new one.</p>
            @endif
            <label for="email" class="sr-only">Email address</label>
            <input id="email" type="email" class="form-control" name="email" value="{{ old('email') }}" placeholder="Email address" autocomplete="email" required autofocus>
            @if ($errors->has('email'))
            <p class="reset-error">{{ $errors->first('email') }}</p>
            @endif
            <button type="submit" class="btn btn-primary">Send link</button>
            <a class="forgot" href="{{ route('login') }}">Back to sign in</a>
        </div>
    </div>
</form>
@endsection
