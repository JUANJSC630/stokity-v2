@extends('errors.layout')

@section('code', '404')
@section('title', 'No encontramos esta página')
@section('message', 'La dirección no existe o el registro que buscas ya no está. Revisa que esté bien escrita o vuelve al inicio.')
@section('actions')
    @include('errors.back')
    <a href="{{ route('dashboard') }}" target="_top" class="primary">Ir a Inicio</a>
@endsection
