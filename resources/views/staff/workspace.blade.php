@extends('layouts.workspace', ['scripts' => ['resources/js/staff.js']])

@section('title', $organization->name)

@section('account-actions')
    <a href="{{ route('staff.password') }}" class="btn btn-small" aria-label="{{ __('Password') }}"><x-icon name="lock" /></a>
    <form method="POST" action="{{ route('staff.logout') }}">
        @csrf
        <button class="btn btn-small" aria-label="{{ __('Sign out') }}"><x-icon name="log-out" /></button>
    </form>
@endsection

@section('sidebar')
    <a href="{{ route('staff.index') }}" class="org-switch" title="{{ __('Choose a workspace') }}">
        <span class="avatar avatar-brand size-9 text-base" aria-hidden="true">{{ Str::upper(Str::substr($organization->name, 0, 1)) }}</span>
        <span class="grid min-w-0 leading-tight">
            <span class="truncate font-semibold">{{ $organization->name }}</span>
            <span class="label truncate">{{ __(ucfirst($workspace['role'])) }}</span>
        </span>
    </a>
    <nav id="tabs" role="tablist" class="side-nav" aria-label="{{ __('Sections') }}"></nav>
@endsection

@section('account')
    <div class="flex items-center gap-3">
        <span class="person" aria-hidden="true">{{ collect(explode(' ', $workspace['userName']))->take(2)->map(fn ($part) => Str::upper(Str::substr($part, 0, 1)))->join('') }}</span>
        <span class="grid min-w-0 leading-tight">
            <span class="truncate font-semibold">{{ $workspace['userName'] }}</span>
            <span class="label">{{ __(ucfirst($workspace['role'])) }}</span>
        </span>
    </div>
    <div class="flex gap-1">
        <a href="{{ route('staff.password') }}" class="btn btn-small grow"><x-icon name="lock" />{{ __('Password') }}</a>
        <form method="POST" action="{{ route('staff.logout') }}">
            @csrf
            <button class="btn btn-small" aria-label="{{ __('Sign out') }}"><x-icon name="log-out" /></button>
        </form>
    </div>
@endsection

@section('content')
    <div id="workspace" class="grid grid-cols-1 gap-6">
        <div id="notice" class="notice" role="status" hidden></div>
        <div id="view" class="grid grid-cols-1 gap-6"></div>
    </div>

    <script type="application/json" id="workspace-data">@json($workspace)</script>
@endsection
