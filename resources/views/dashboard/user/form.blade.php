@extends('adminlte::page')

@section('content')
    <div class="row">
        <div class="col-md-6 col-sm-12 col-lg-6">
            @if (session('message'))
                <div class="alert alert-{{ session('code') }} alert-dismissible">
                    <button type="button" class="close" data-dismiss="alert" aria-hidden="true">×</button>
                    {{ session('message') }}
                </div>
            @endif
            @if ($errors->any())
                <div class="alert alert-danger">
                    <strong>Attention!</strong>
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @if ($user->exists)
                {{ Form::model($user, ['route' => ['users.update', $user], 'method' => 'PUT', 'class' => 'areyousure']) }}
            @else
                {{ Form::open(['route' => 'users.store', 'class' => 'areyousure']) }}
            @endif
                <div class="box box-solid">
                    <div class="box-header with-border">
                        <h3 class="box-title">{{ $user->exists ? 'Edit user' : 'New user' }}</h3>
                    </div>
                    <div class="box-body">
                        <p class="text-muted">
                            {{ $user->exists ? 'Name and email are required.' : 'Enter a name, email and password, then confirm the password.' }}
                        </p>
                        @include('dashboard.user.partials.form', ['manageProfile' => true])
                    </div>
                    <div class="box-footer">
                        {{ Form::submit('Save changes', ['class' => 'btn btn-custom']) }}
                    </div>
                </div>
            {{ Form::close() }}
        </div>
    </div>
@stop
