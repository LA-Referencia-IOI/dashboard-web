@extends('adminlte::auth.auth-page', ['auth_type' => 'login'])

@section('auth_body')
<div class="col-md-7">
    <img src="{{ asset('assets/images/login.png') }}" alt="" class="login-card-img">
</div>
<div class="col-md-5 card-body">
    <h1 class="login-card-description">Change your temporary password</h1>
    <form method="post" action="{{ route('initial-password.update') }}">
        @csrf
        <p>Choose a new password with at least 6 characters to open the Dashboard.</p>
        @foreach (['current_password' => 'Temporary password', 'password' => 'New password', 'password_confirmation' => 'Confirm new password'] as $field => $label)
            <div class="form-group">
                <label for="{{ $field }}">{{ $label }}</label>
                <input type="password" id="{{ $field }}" name="{{ $field }}" required
                       autocomplete="{{ $field === 'current_password' ? 'current-password' : 'new-password' }}"
                       class="form-control @error($field) is-invalid @enderror">
                @error($field)
                    <span class="invalid-feedback">{{ $message }}</span>
                @enderror
            </div>
        @endforeach
        <button type="submit" class="btn btn-primary btn-block">Change password</button>
    </form>
    <form method="post" action="{{ route('logout') }}" class="mt-2">
        @csrf
        <button type="submit" class="btn btn-link btn-block">Sign out</button>
    </form>
</div>
@stop
