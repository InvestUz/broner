@extends('layouts.app', ['scripts' => ['resources/js/platform.js']])

@section('title', __('Platform'))

@section('nav')
    <a href="{{ route('staff.password') }}" class="btn btn-small" aria-label="{{ __('Password') }}"><x-icon name="lock" /><span class="max-sm:hidden">{{ __('Password') }}</span></a>
    <form method="POST" action="{{ route('staff.logout') }}">
        @csrf
        <button class="btn btn-small" aria-label="{{ __('Sign out') }}"><x-icon name="log-out" /><span class="max-sm:hidden">{{ __('Sign out') }}</span></button>
    </form>
@endsection

@section('content')
    <div id="platform" class="grid grid-cols-1 gap-6 py-4">
        <div class="grid gap-1 pt-4">
            <h1 class="text-3xl font-medium tracking-tight">{{ __('Platform') }}</h1>
            <span class="text-muted">{{ __('Businesses and Telegram bots across the whole service') }}</span>
        </div>

        <div id="notice" class="notice" role="status" hidden></div>
        <div id="view" class="grid grid-cols-1 gap-6"><p class="text-muted">{{ __('Loading…') }}</p></div>
    </div>
@endsection
