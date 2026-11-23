@extends('layouts.app')

@section('title', __('Online booking for service businesses'))

@section('nav')
    <a href="{{ route('staff.login') }}" class="btn btn-small">{{ __('Sign in for staff') }}</a>
@endsection

@section('content')
    {{-- The hero stands alone on the first screen and enters once. --}}
    <section class="grid min-h-[calc(100svh-4.5rem)] items-center gap-12 py-12 lg:grid-cols-[1.1fr_1fr]" data-enter>
        <div class="grid gap-6">
            <span class="badge w-fit" data-enter-item="1">{{ __('3 languages: Uzbek, Russian, English') }}</span>
            <h1 class="text-4xl font-medium tracking-tight text-balance lg:text-5xl">
                {{ __('Booking and staff app for service businesses') }}
            </h1>
            <p class="measure text-lg text-muted" data-enter-item="2">
                {{ __('Customers book on your page or in Telegram and pay at the visit. Your staff see the same schedule and tasks on the web and in the bot.') }}
            </p>
            <form class="flex max-w-md flex-wrap items-end gap-2" data-enter-item="3" onsubmit="event.preventDefault(); const slug = this.slug.value.trim().toLowerCase(); if (slug) location.href = '/b/' + encodeURIComponent(slug);">
                <label class="field grow">
                    {{ __('Find a business by its short name') }}
                    <input name="slug" placeholder="demo" autocomplete="off" required pattern="[A-Za-z0-9\-_]+">
                </label>
                <button class="btn btn-primary">{{ __('Open booking page') }}</button>
            </form>
        </div>

        {{-- A faithful miniature of the booking summary customers see. --}}
        <div class="summary w-full max-w-sm lg:mx-auto" aria-hidden="true" data-enter-visual>
            <div class="summary-main grid gap-4">
                <div class="flex items-center justify-between gap-3">
                    <span class="label">{{ __('Haircut · 45 min') }}</span>
                    <span class="badge badge-good">{{ __('Confirmed') }}</span>
                </div>
                <span class="summary-time">14:30</span>
                <span class="text-muted">{{ __('Saturday 21 November') }}</span>
                <dl class="grid grid-cols-2 gap-3">
                    <div><dt class="label">{{ __('With') }}</dt><dd class="font-medium">Dilnoza</dd></div>
                    <div><dt class="label">{{ __('At') }}</dt><dd class="font-medium">Amir Temur</dd></div>
                </dl>
            </div>
            <div class="summary-foot flex items-center justify-between">
                <span class="label">{{ __('To pay at the visit') }}</span>
                <span class="font-semibold tabular-nums">120 000 UZS</span>
            </div>
        </div>
    </section>

    <section class="grid gap-10 border-t border-line py-16 sm:grid-cols-3 sm:gap-6">
        <div class="grid content-start gap-3">
            <span class="avatar size-10"><x-icon name="calendar" /></span>
            <h2 class="text-lg font-semibold">{{ __('Take bookings on your own page') }}</h2>
            <p class="text-muted">{{ __('Services, places, specialists and free times. Customers book without creating an account.') }}</p>
        </div>
        <div class="grid content-start gap-3">
            <span class="avatar size-10"><x-icon name="message" /></span>
            <h2 class="text-lg font-semibold">{{ __('Book and check in through Telegram') }}</h2>
            <p class="text-muted">{{ __('Customers book and get reminders in the bot. Staff check in, see their day and report on tasks there.') }}</p>
        </div>
        <div class="grid content-start gap-3">
            <span class="avatar size-10"><x-icon name="wallet" /></span>
            <h2 class="text-lg font-semibold">{{ __('See takings by place and employee') }}</h2>
            <p class="text-muted">{{ __('Staff record what each customer paid at the desk. Reports split takings by place, channel and employee.') }}</p>
        </div>
    </section>

    <section class="grid gap-8 border-t border-line py-16" id="industries">
        <div class="grid gap-3">
            <h2 class="text-3xl font-medium tracking-tight">{{ __('Ready templates for your industry') }}</h2>
            <p class="measure text-muted">{{ __('Pick your industry when you start: services, lengths and opening hours are filled in, and you change them to yours.') }}</p>
        </div>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($industries as $industry)
                <article class="panel grid gap-4">
                    <div class="flex items-center gap-3">
                        <span class="avatar size-10"><x-icon :name="$industry['icon']" /></span>
                        <h3 class="text-lg font-semibold">{{ $industry['name'] }}</h3>
                    </div>
                    <ul class="grid gap-1.5">
                        @foreach (array_slice($industry['services'], 0, 3) as $service)
                            <li class="flex items-baseline justify-between gap-3">
                                <span>{{ $service['name'] }}</span>
                                <span class="label whitespace-nowrap">{{ $service['duration_minutes'] }} {{ __('min') }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <span class="label">{{ __('Opening hours') }} {{ $industry['opens_at'] }}–{{ $industry['closes_at'] }}</span>
                </article>
            @endforeach
        </div>
    </section>
@endsection
