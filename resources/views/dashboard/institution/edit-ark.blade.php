@extends('adminlte::page')

@section('title', 'Edition')

@section('content')
    <div class="col-md-6 col-sm-12 col-lg-10">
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
        {{ Form::model($institution, ['route' => ['institutions.update-ark', $institution->id], 'method' => 'PUT']) }}
            <div class="card-body">
                <h6 class="heading-small text-muted mb-4">
                    <strong>Attention!</strong>
                    <br>
                    All fields are required.
                </h6>
                @include('dashboard.institution.partials.form')
            </div>
            <div class="card-footer">
                {{ Form::submit('Save changes', ['class' => 'btn btn-custom']) }}
            </div>
        {{ Form::close() }}  
    </div>
@endsection