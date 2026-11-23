@extends('layouts.app')

@section('title', __('Page not found'))

@section('content')
    <div class="mx-auto grid max-w-md gap-4 py-16">
        <span class="label">404</span>
        <h1 class="text-3xl font-medium tracking-tight">{{ __('There is nothing at this address.') }}</h1>
        <p class="text-muted">
            {{ __('If you were looking for a business, check its short name: the address is /b/ followed by that name, for example /b/demo.') }}
        </p>
        <a href="{{ route('home') }}" class="btn btn-primary w-fit">{{ __('Go to the start page') }}</a>
    </div>
@endsection
