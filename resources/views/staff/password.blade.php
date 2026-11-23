@extends('layouts.app')

@section('title', __('Change password'))

@section('nav')
    <a href="{{ route('staff.index') }}" class="btn btn-small">{{ __('Back to workspace') }}</a>
@endsection

@section('content')
    <div class="mx-auto grid max-w-sm gap-6 py-10">
        <h1 class="text-3xl font-medium tracking-tight">{{ __('Change your password') }}</h1>

        @if (session('status'))
            <p class="notice notice-good" role="status">{{ session('status') }}</p>
        @endif

        <form method="POST" action="{{ route('staff.password') }}" class="panel grid gap-4">
            @csrf
            @method('PUT')
            <label class="field">
                {{ __('Current password') }}
                <input type="password" name="current_password" autocomplete="current-password" required>
                @error('current_password') <span class="text-rose">{{ $message }}</span> @enderror
            </label>
            <label class="field">
                {{ __('New password') }}
                <input type="password" name="password" autocomplete="new-password" minlength="10" required>
                <span class="font-normal text-muted">{{ __('At least 10 characters.') }}</span>
                @error('password') <span class="text-rose">{{ $message }}</span> @enderror
            </label>
            <label class="field">
                {{ __('New password again') }}
                <input type="password" name="password_confirmation" autocomplete="new-password" minlength="10" required>
            </label>
            <button class="btn btn-primary">{{ __('Change password') }}</button>
        </form>
    </div>
@endsection
