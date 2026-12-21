@extends('adminlte::page')

@section('content')
    <div class="row pt-4">
        <div class="col-md-4 col-sm-12 col-lg-4">
            <div class="card">
                <div class="card-body">
                    <h2 class="h5 text-break">{{ $user->name }}</h2>
                    <p class="text-muted">{{ $user->profile_description }}</p>
                    <dl class="mb-0">
                        <dt>Email</dt>
                        <dd class="text-break">{{ $user->email }}</dd>
                        <dt>Last sign-in</dt>
                        <dd class="mb-0">{{ $user->last_login_at }}</dd>
                    </dl>
                </div>
            </div>
        </div>
        <div class="col-md-8 col-sm-12 col-lg-8">
            @if (session('message'))
                <div class="alert alert-{{ session('code') }} alert-dismissible">
                    <button type="button" class="close" data-dismiss="alert" aria-hidden="true">×</button>
                    {{ session('message') }}
                </div>
            @endif
            @if ($errors->any())
                <div class="alert alert-danger alert-dismissible">
                    <button type="button" class="close" data-dismiss="alert" aria-hidden="true">×</button>
                    <h5><i class="icon fas fa-ban"></i> Attention!</h5>
                    <ul class="mb-0">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <div class="card card-default">
                <div class="card-header">
                    <h3 class="card-title">Profile information</h3>
                </div>
                {{ Form::model($user, ['route' => ['settings.update', $user->id], 'method' => 'PUT', 'role' => 'form']) }}
                <div class="card-body">
                    @include('dashboard.user.partials.form', ['manageProfile' => false])
                </div>
                <div class="card-footer">
                    <button type="submit" class="btn btn-custom">Save changes</button>
                </div>
                {{ Form::close() }}
            </div>
        </div>
    </div>
@stop
