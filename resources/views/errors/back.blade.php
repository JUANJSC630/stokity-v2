@php($previous = url()->previous())
@if (parse_url($previous, PHP_URL_HOST) === request()->getHost())
    <a href="{{ $previous }}" target="_top">Regresar</a>
@endif
