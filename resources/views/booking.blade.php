@extends('layouts.app', ['scripts' => ['resources/js/booking.js']])

@section('title', __('Your booking'))

@section('nav')
    <a href="{{ route('business', $organization->slug) }}" class="btn btn-small">{{ __('Book another visit') }}</a>
@endsection

@section('content')
    <div id="booking" data-reference="{{ $reference }}" class="mx-auto grid max-w-md gap-6 py-6">
        {{-- The outcome first: one mark, one sentence. Filled in once the booking loads. --}}
        <div id="status-hero" class="grid justify-items-center gap-3 pt-4 text-center">
            <span class="label">{{ __('Your booking at') }} {{ $organization->name }}</span>
        </div>

        <div id="payment-wait" class="notice" role="status" hidden></div>
        <div id="error" class="notice notice-bad" role="alert" hidden></div>

        <article class="summary">
            <div class="flex items-center gap-3 border-b border-line px-6 py-4">
                <span class="avatar avatar-brand size-10 text-base" aria-hidden="true">{{ Str::upper(Str::substr($organization->name, 0, 1)) }}</span>
                <span class="font-semibold">{{ $organization->name }}</span>
            </div>
            <div id="summary-main" class="summary-main grid gap-4"><p class="text-muted">{{ __('Loading your booking…') }}</p></div>
            <div id="summary-foot" class="summary-foot grid gap-3"></div>
        </article>

        <p class="text-muted">{{ __('Keep this link. Anyone who has it can see and cancel this booking.') }}</p>
    </div>
@endsection
