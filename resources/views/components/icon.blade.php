@props(['name'])

{{-- Lucide icons (ISC licence), drawn inline. The paths live in resources/icons.json, shared with the page scripts. --}}
@php
    static $icons = null;
    $icons ??= json_decode(file_get_contents(resource_path('icons.json')), true);
@endphp
<svg {{ $attributes->class('icon') }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $icons[$name] ?? '' !!}</svg>
