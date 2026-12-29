@extends('errors.layout')

@section('code', '404')
@section('title', 'No encontramos lo que buscas')
@section('message', 'El registro no existe, fue eliminado o pertenece a otro negocio. Revisa el enlace o vuelve al inicio.')
@section('actions')
    <a href="{{ url()->previous() }}" target="_top">Regresar</a>
    <a href="{{ route('dashboard') }}" target="_top" class="primary">Ir a Inicio</a>
@endsection
