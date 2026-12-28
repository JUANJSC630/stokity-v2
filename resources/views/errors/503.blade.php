@extends('errors.layout')

@section('code', '503')
@section('title', 'Estamos en mantenimiento')
@section('message', 'El sistema vuelve en unos minutos. No pierdes lo que ya estaba guardado.')
@section('actions')
    @if (request()->isMethod('GET'))
        <a href="{{ request()->fullUrl() }}" target="_top">Recargar</a>
    @endif
    <a href="{{ url('/') }}" target="_top" class="primary">Volver al inicio</a>
@endsection
