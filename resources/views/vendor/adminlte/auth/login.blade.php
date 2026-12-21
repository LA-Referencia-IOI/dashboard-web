@extends('adminlte::auth.auth-page', ['auth_type' => 'login'])

@section('adminlte_css_pre')
    <link rel="stylesheet" href="{{ asset('vendor/icheck-bootstrap/icheck-bootstrap.min.css') }}">
@stop

@section('auth_header', __('adminlte::adminlte.login_message')) 

@section('css')
    <style>
        body {
            background-color: {{ config('seed.login_background_color') }};
        }

    </style>
@endsection

@section('auth_body')
    <div class="col-md-7">
        <img src="{{ asset('assets/images/login.png') }}" alt="login" class="login-card-img">
    </div>
    <div class="col-md-5">
        <div class="card-body">
            <div class="brand-wrapper">
                <div class="{{ $auth_type ?? 'login' }}-logo">
                    <img src="{{ asset(config('adminlte.logo_img')) }}" class="logo">
                    {!! config('adminlte.logo', '<b>Admin</b>LTE') !!}
                </div>
            </div>
            <p class="login-card-description text-center">Enter your credentials to log in</p>
            <form id="login-form" action="{{ route('login') }}" method="post">
                @csrf
                <div class="form-group">
                    <label for="email">{{ __('adminlte::adminlte.email') }}
                        @error('email')
                            <span class="invalid-feedback d-inline" role="alert">
                                <strong>{{ $message }}</strong>
                            </span>
                        @enderror
                    </label>
                    <input id="email" type="email" required autocomplete="username" name="email"
                        class="form-control @error('email')mb-0 is-invalid @enderror" value="{{ old('email') }}"
                        placeholder="{{ __('adminlte::adminlte.email') }}" autofocus>
                </div>
                <div class="form-group mb-4">
                    <label for="password">
                        {{ __('adminlte::adminlte.password') }}
                        @error('password')
                            <span class="invalid-feedback d-inline" role="alert">
                                <strong>{{ $message }}</strong>
                            </span>
                        @enderror
                    </label>
                    <input id="password" type="password" required autocomplete="current-password" name="password"
                        class="form-control @error('password')mb-0 is-invalid @enderror"
                        placeholder="{{ __('adminlte::adminlte.password') }}">
                </div>
                <button type="submit"
                    class="btn btn-block {{ config('adminlte.classes_auth_btn', 'btn-flat btn-primary') }}">
                    <span class="fas fa-sign-in-alt"></span>
                    {{ __('adminlte::adminlte.sign_in') }}
                </button>
            </form>
            @include('vendor.adminlte.auth.footer-nav')
        </div>
    </div>
@stop

@push('js')
<script>
    // A second POST can reuse the CSRF token invalidated by the first login.
    const loginForm = document.getElementById('login-form');
    const signIn = loginForm.querySelector('button[type="submit"]');
    const originalLabel = signIn.innerHTML;
    loginForm.addEventListener('submit', event => {
        if (signIn.disabled) {
            event.preventDefault();
            return;
        }
        signIn.disabled = true;
        signIn.setAttribute('aria-busy', 'true');
        signIn.textContent = 'Signing in…';
    });

    // A page restored from browser history can retain the disabled button.
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        signIn.disabled = false;
        signIn.removeAttribute('aria-busy');
        signIn.innerHTML = originalLabel;
    });
</script>
@endpush
