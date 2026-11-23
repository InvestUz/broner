@extends('layouts.app', ['scripts' => ['resources/js/staff.js']])

@section('title', $organization->name)

@section('nav')
    <a href="{{ route('staff.password') }}" class="btn btn-small" aria-label="{{ __('Password') }}"><x-icon name="lock" /><span class="max-sm:hidden">{{ __('Password') }}</span></a>
    <form method="POST" action="{{ route('staff.logout') }}">
        @csrf
        <button class="btn btn-small" aria-label="{{ __('Sign out') }}"><x-icon name="log-out" /><span class="max-sm:hidden">{{ __('Sign out') }}</span></button>
    </form>
@endsection

@section('content')
    <div id="workspace" class="grid grid-cols-1 gap-6 py-4">
        <div class="grid gap-4 pt-4">
            <div class="flex items-center gap-3">
                <span class="avatar" aria-hidden="true">{{ Str::upper(Str::substr($organization->name, 0, 1)) }}</span>
                <div class="grid">
                    <h1 class="text-2xl font-medium tracking-tight">{{ $organization->name }}</h1>
                    <span class="text-muted">{{ $workspace['userName'] }} · {{ __(ucfirst($workspace['role'])) }}</span>
                </div>
            </div>
            <div id="tabs" role="tablist" class="tabs"></div>
        </div>

        <div id="notice" class="notice" role="status" hidden></div>
        <div id="view" class="grid grid-cols-1 gap-6"></div>
    </div>

    <script type="application/json" id="workspace-data">@json($workspace)</script>
@endsection
