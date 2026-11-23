@extends('layouts.app')

@section('title', __('Choose a workspace'))

@section('nav')
    <a href="{{ route('staff.password') }}" class="btn btn-small" aria-label="{{ __('Password') }}"><x-icon name="lock" /><span class="max-sm:hidden">{{ __('Password') }}</span></a>
    <form method="POST" action="{{ route('staff.logout') }}">
        @csrf
        <button class="btn btn-small" aria-label="{{ __('Sign out') }}"><x-icon name="log-out" /><span class="max-sm:hidden">{{ __('Sign out') }}</span></button>
    </form>
@endsection

@section('content')
    <div class="mx-auto grid max-w-md gap-6 py-10">
        <h1 class="text-3xl font-medium tracking-tight">{{ __('Choose a workspace') }}</h1>

        @if (auth()->user()->is_platform_admin)
            <a href="{{ route('platform') }}" class="choice">
                <span class="font-semibold">{{ __('Platform') }}</span>
                <span class="text-muted">{{ __('Super Admin') }}</span>
            </a>
        @endif

        @forelse ($memberships as $membership)
            <a href="{{ route('staff.workspace', $membership->organization->slug) }}" class="choice">
                <span class="font-semibold">{{ $membership->organization->name }}</span>
                <span class="text-muted">{{ __(ucfirst($membership->role->value)) }}</span>
            </a>
        @empty
            <p class="notice">{{ __('Your account is not part of any business yet. Ask the owner to add you.') }}</p>
        @endforelse
    </div>
@endsection
