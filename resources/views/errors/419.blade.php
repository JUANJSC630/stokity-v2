@extends('errors.layout')

@section('code', '419')
@section('title', 'Tu sesión venció')
@section('message', 'Pasó mucho tiempo sin actividad o entraste desde otra pestaña. No se guardó lo último que enviaste: vuelve a cargar la página e inténtalo de nuevo.')
@section('actions')
    <a href="{{ parse_url(url()->previous(), PHP_URL_HOST) === request()->getHost() ? url()->previous() : url('/') }}" target="_top" class="primary">Volver a cargar</a>
@endsection
