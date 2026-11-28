@extends('layouts.workspace', ['scripts' => ['resources/js/staff.js']])

@section('title', $organization->name)

@php
    $orgInitials = collect(preg_split('/\s+/u', trim($organization->name)))->take(2)->map(fn ($part) => Str::upper(Str::substr($part, 0, 1)))->join('');
    $userInitials = collect(preg_split('/\s+/u', trim($workspace['userName'])))->take(2)->map(fn ($part) => Str::upper(Str::substr($part, 0, 1)))->join('');
@endphp

@section('rail-top')
    <a href="{{ route('staff.index') }}" class="rail-logo" title="{{ __('Choose a workspace') }}" aria-label="{{ $organization->name }} · {{ __('Choose a workspace') }}">{{ $orgInitials }}</a>
@endsection

@section('topbar')
    <div class="flex min-w-0 items-baseline gap-3">
        <span id="clock" class="clock">--:--</span>
        <span id="clock-day" class="truncate text-muted max-sm:hidden"></span>
    </div>
    <span class="chip max-md:hidden"><span class="status-dot" aria-hidden="true"></span>{{ $organization->name }}</span>

    <div class="ml-auto flex items-center gap-2">
        <x-lang class="max-sm:hidden" />
        <div class="account">
            <span class="account-avatar" aria-hidden="true">{{ $userInitials }}</span>
            <span class="grid min-w-0 leading-tight max-sm:hidden">
                <span class="truncate font-bold">{{ $workspace['userName'] }}</span>
                <span class="label truncate">{{ __(ucfirst($workspace['role'])) }} · {{ $organization->name }}</span>
            </span>
            <a href="{{ route('staff.password') }}" class="icon-btn" aria-label="{{ __('Password') }}" title="{{ __('Password') }}"><x-icon name="lock" /></a>
            <form method="POST" action="{{ route('staff.logout') }}">
                @csrf
                <button class="icon-btn" aria-label="{{ __('Sign out') }}" title="{{ __('Sign out') }}"><x-icon name="log-out" /></button>
            </form>
        </div>
    </div>
@endsection

@section('content')
    <div id="workspace" class="grid grid-cols-1 gap-6">
        <div id="notice" class="notice" role="status" hidden></div>
        <div id="view" class="grid grid-cols-1 gap-6"></div>
    </div>

    <script type="application/json" id="workspace-data">@json($workspace)</script>
@endsection
