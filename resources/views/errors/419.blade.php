@extends('errors::minimal')

@section('title', 'Page expired')
@section('code', '419')
@section('message')
    This form has expired. <a class="underline" href="{{ route('login') }}">Return to sign-in</a>
@endsection
