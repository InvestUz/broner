@extends('layouts.app', ['scripts' => ['resources/js/booking.js']])

@section('title', __('Your booking'))

@section('nav')
    <a href="{{ route('business', $organization->slug) }}" class="btn btn-small">{{ __('Book another visit') }}</a>
@endsection

@section('content')
    <div id="booking" data-reference="{{ $reference }}" class="mx-auto grid max-w-md gap-6 py-6">
        <div class="grid gap-1">
            <span class="label">{{ __('Your booking at') }}</span>
            <h1 class="text-3xl font-medium tracking-tight">{{ $organization->name }}</h1>
        </div>

        <div id="payment-wait" class="notice" role="status" hidden></div>
        <div id="error" class="notice notice-bad" role="alert" hidden></div>

        <article class="summary">
            <div id="summary-main" class="summary-main grid gap-4"><p class="text-muted">{{ __('Loading your booking…') }}</p></div>
            <div id="summary-foot" class="summary-foot grid gap-3"></div>
        </article>

        <p class="text-muted">{{ __('Keep this link. Anyone who has it can see and cancel this booking.') }}</p>
    </div>
@endsection
