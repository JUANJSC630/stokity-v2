@extends('errors.layout')

@section('code', '503')
@section('title', 'Estamos en mantenimiento')
@section('message', 'El sistema vuelve en unos minutos. No pierdes lo que ya estaba guardado.')
@section('actions')
    <a href="{{ url()->current() }}" target="_top" class="primary">Volver a intentar</a>
@endsection
