@extends('errors.layout')

@section('code', '500')
@section('title', 'Algo salió mal de nuestro lado')
@section('message', 'No pudimos completar lo que pediste. Inténtalo de nuevo en un momento; si sigue pasando, avisa a quien administra tu negocio.')
@section('actions')
    @if (request()->isMethod('GET'))
        <a href="{{ request()->fullUrl() }}" target="_top">Recargar</a>
    @endif
    <a href="{{ url('/') }}" target="_top" class="primary">Volver al inicio</a>
@endsection
