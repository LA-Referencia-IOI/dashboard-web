@extends('adminlte::master')

@section('adminlte_css')
    <link href="{{ asset('assets/css/auth-page.css') }}" rel="stylesheet">
    @stack('css')
    @yield('css')
@stop

@section('body')
    <main class="d-flex align-items-center min-vh-100 py-3 py-md-0">
        <div class="container">
            <div class="card login-card">
                <div class="row no-gutters">
                    @yield('auth_body')
                </div>
            </div>
        </div>
    </main>
@stop

@section('adminlte_js')
    @stack('js')
    @yield('js')
@stop
