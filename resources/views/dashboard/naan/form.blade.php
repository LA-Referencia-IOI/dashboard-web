@extends('adminlte::page')

@php($title = $naan->exists ? 'Edit NAAN' : 'New NAAN')
@section('title', $title)

@section('css')
    @include('dashboard.partials.registry-design')
@stop

@section('content')
<div class="authority-page">
    <nav class="authority-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('naans.index') }}">NAANs</a> <span class="mx-2">/</span> {{ $title }}</nav>
    <header class="authority-page-heading">
        <h1>{{ $title }}</h1>
        <p>{{ $naan->exists ? 'Update namespace details and contact information.' : 'Register a namespace and its organization contact.' }}</p>
    </header>
    <div class="row">
        <div class="col-lg-9">
            <div class="authority-panel">
                <div class="authority-panel-heading">
                    <span class="authority-section-icon" aria-hidden="true"><i class="fas fa-hashtag"></i></span>
                    <div><h2>Namespace details</h2><p>Organization, contact and registration information.</p></div>
                </div>
                <form action="{{ $naan->exists ? route('naans.update', $naan) : route('naans.store') }}" method="POST">
                    @csrf
                    @if($naan->exists)
                        @method('PUT')
                    @endif
                    @include('dashboard.naan.partials.form')
                </form>
            </div>
        </div>
    </div>
</div>
@stop
