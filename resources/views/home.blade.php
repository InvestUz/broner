@extends('layouts.app', ['scripts' => ['resources/js/home.js']])

@section('title', __('Online booking for service businesses'))

@section('nav')
    <a href="{{ route('staff.login') }}" class="btn btn-small max-sm:hidden">{{ __('Sign in for staff') }}</a>
@endsection

@php
    // The headline marks its accent words with *asterisks*; each word rises on its own.
    $headlineText = __("Value your customers' *time*.");
    $headlineWords = [];
    foreach (preg_split('/(\*[^*]+\*)/u', $headlineText, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
        $accent = str_starts_with($part, '*');
        foreach (preg_split('/\s+/u', trim($part, '* '), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $headlineWords[] = [$word, $accent];
        }
    }
@endphp

@section('content')
    {{-- The hero stands alone on the first screen and enters once. --}}
    <section class="relative grid items-center gap-10 py-10 lg:min-h-[calc(100svh-4.5rem)] lg:grid-cols-[1fr_1.1fr] lg:py-14" data-enter>
        <div class="hero-canvas pointer-events-none absolute inset-0 -z-10" aria-hidden="true"></div>

        <div class="grid gap-7">
            <h1 class="display-title" aria-label="{{ str_replace('*', '', $headlineText) }}">
                @foreach ($headlineWords as [$word, $accent])<span class="word" style="--i: {{ $loop->index }}" aria-hidden="true">@if ($accent)<em class="text-brand">{{ $word }}</em>@else{{ $word }}@endif</span>{{ $loop->last ? '' : ' ' }}@endforeach
            </h1>
            <p class="measure text-lg text-muted sm:text-xl" data-enter-item="2">
                {{ __('Bookings, team and takings for barbershops, salons and clinics — in one app.') }}
            </p>
            <form class="flex max-w-lg flex-wrap items-end gap-3" data-enter-item="3" onsubmit="event.preventDefault(); const slug = this.slug.value.trim().toLowerCase(); if (slug) location.href = '/b/' + encodeURIComponent(slug);">
                <label class="field min-w-56 grow">
                    {{ __('Find a business by its short name') }}
                    <input name="slug" placeholder="demo" autocomplete="off" required pattern="[A-Za-z0-9\-_]+">
                </label>
                <button class="btn btn-primary">{{ __('Open booking page') }}</button>
            </form>
            <a href="{{ route('staff.login') }}" class="w-fit font-medium underline decoration-1 underline-offset-4 hover:text-brand" data-enter-item="3">{{ __('Sign in for staff') }} →</a>
        </div>

        {{-- The product in glass: a ring of slots filling up behind, the owner's day, and a customer booking in Telegram. --}}
        <div class="relative isolate z-0 h-[34rem] max-sm:hidden" aria-hidden="true" data-enter-visual>
            <div id="hero-3d" class="hero-3d pointer-events-none absolute -inset-12"></div>

            <div class="hero-card absolute top-10 left-0 w-64">
                <span class="eyebrow">{{ __('Today') }}</span>
                <span class="stat-value">1 260 000 <span class="text-base font-bold text-muted">UZS</span></span>
                <div class="meter"><span style="width: 72%"></span></div>
                <span class="flex items-center gap-2 text-sm text-muted"><span class="status-dot" aria-hidden="true"></span>14 · {{ __('Visits') }}</span>
            </div>

            <div class="glass-phone absolute right-4 bottom-0 lg:right-8">
                <div class="mock-screen">
                    <div class="flex items-center gap-2 pb-1" style="--i: 0">
                        <x-logo :wordmark="false" />
                        <span class="grid leading-tight"><span class="font-semibold">Broner</span><span class="text-[0.6875rem] opacity-60">Telegram bot</span></span>
                    </div>
                    <div class="bubble" style="--i: 0">{{ __('Hello! Choose what you would like to book:') }}</div>
                    <span class="bubble-btn" style="--i: 1"><x-icon name="scissors" />{{ __('Choose a service') }}</span>
                    <span class="bubble-btn" style="--i: 2"><x-icon name="clock" />{{ __('Choose day and time') }}</span>
                    <span class="bubble-btn" style="--i: 3"><x-icon name="user" />{{ __('Choose a specialist') }}</span>
                    <div class="bubble bubble-done grid gap-0.5" style="--i: 4">
                        <span class="flex items-center gap-1.5 font-semibold"><x-icon name="check" />{{ __('Booking confirmed') }}</span>
                        <span>{{ __('Haircut') }} · Jasur · 12:00</span>
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- Three plain facts, set large. --}}
    <section class="grid gap-4 pb-16 md:grid-cols-3">
        @foreach ([
            ['calendar', __('2 minutes'), __('to book a visit')],
            ['message', __('3 languages'), __('Uzbek, Russian and English')],
            ['send', __('24/7 in Telegram'), __('customers book at any hour')],
        ] as [$glyph, $figure, $caption])
            <div class="fact spot" data-reveal style="--d: {{ $loop->index }}">
                <span class="fact-icon"><x-icon :name="$glyph" /></span>
                <span class="grid">
                    <span class="fact-figure">{{ $figure }}</span>
                    <span class="text-muted">{{ $caption }}</span>
                </span>
            </div>
        @endforeach
    </section>

    <section class="grid gap-10 border-t border-line py-16 md:grid-cols-[1fr_2fr]">
        <h2 class="text-4xl" data-reveal>{{ __('Everything a busy day needs') }}</h2>
        <div class="grid gap-8 sm:grid-cols-3">
            @foreach ([
                ['calendar', __('Take bookings on your own page'), __('Services, places, specialists and free times. Customers book without creating an account.')],
                ['message', __('Book and check in through Telegram'), __('Customers book and get reminders in the bot. Staff check in, see their day and report on tasks there.')],
                ['wallet', __('See takings by place and employee'), __('Staff record what each customer paid at the desk. Reports split takings by place, channel and employee.')],
            ] as [$glyph, $title, $text])
                <div class="grid content-start gap-3" data-reveal style="--d: {{ $loop->index }}">
                    <span class="fact-icon"><x-icon :name="$glyph" /></span>
                    <h3 class="text-xl">{{ $title }}</h3>
                    <p class="text-muted">{{ $text }}</p>
                </div>
            @endforeach
        </div>
    </section>

    <section class="grid gap-8 border-t border-line py-16" id="industries">
        <div class="grid gap-3" data-reveal>
            <h2 class="text-4xl">{{ __('Ready templates for your industry') }}</h2>
            <p class="measure text-muted">{{ __('Pick your industry when you start: services, lengths and opening hours are filled in, and you change them to yours.') }}</p>
        </div>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($industries as $industry)
                <article class="panel spot grid gap-4" data-reveal style="--d: {{ $loop->index % 4 }}">
                    <div class="flex items-center gap-3">
                        <span class="fact-icon"><x-icon :name="$industry['icon']" /></span>
                        <h3 class="text-xl">{{ $industry['name'] }}</h3>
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
