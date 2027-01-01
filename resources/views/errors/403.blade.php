@extends('errors.layout')

@section('code', '403')
@section('title', 'No tienes permiso para entrar aquí')
@section('message', in_array($exception->getMessage(), ['', 'This action is unauthorized.', 'No tienes permiso para hacer esto.', 'Forbidden'], true) ? 'Si necesitas esta sección, pídele al administrador de tu negocio que te dé el permiso.' : $exception->getMessage())
@section('actions')
    @include('errors.back')
    <a href="{{ route('dashboard') }}" target="_top" class="primary">Ir a Inicio</a>
@endsection
