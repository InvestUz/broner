@extends('layouts.app')

@section('title', __('Staff sign in'))

@section('content')
    <div class="mx-auto grid max-w-sm gap-6 py-10">
        <div class="grid gap-1">
            <span class="label">{{ __('For staff') }}</span>
            <h1 class="text-3xl font-medium tracking-tight">{{ __('Sign in to your workspace') }}</h1>
        </div>

        <form method="POST" action="{{ route('staff.login') }}" class="panel grid gap-4">
            @csrf
            @error('email')
                <p class="notice notice-bad" role="alert">{{ $message }}</p>
            @enderror
            <label class="field">
                {{ __('Email') }}
                <input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus>
            </label>
            <label class="field">
                {{ __('Password') }}
                <input type="password" name="password" autocomplete="current-password" required>
            </label>
            <label class="flex items-center gap-2 text-sm">
                <input type="checkbox" name="remember" value="1" class="size-4">
                {{ __('Keep me signed in on this device') }}
            </label>
            <button class="btn btn-primary">{{ __('Sign in') }}</button>
        </form>

        <p class="text-muted">{{ __('Accounts are created by the owner of your business. Ask them if you cannot sign in.') }}</p>
    </div>
@endsection
