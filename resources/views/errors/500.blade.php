@extends('errors.layout')

@section('code', '500')
@section('title', 'Algo salió mal de nuestro lado')
@section('message', 'No pudimos completar lo que pediste. Inténtalo de nuevo en un momento; si sigue pasando, avisa a quien administra tu negocio.')
@section('actions')
    <a href="{{ url()->current() }}" target="_top" class="primary">Intentar de nuevo</a>
    <a href="{{ url('/') }}" target="_top">Ir a Inicio</a>
@endsection
