@extends('layouts.app', ['scripts' => ['resources/js/home.js']])

@section('title', __('Online booking for service businesses'))

@section('nav')
    <a href="{{ route('staff.login') }}" class="btn btn-small">{{ __('Sign in for staff') }}</a>
@endsection

@php($mockDay = [
    ['Dilnoza', [[0, 45, __('Haircut'), 'Azizbek T.', 'completed'], [150, 75, __('Colouring'), 'Kamila S.', ''], [270, 45, __('Haircut'), 'Umid S.', 'pending']]],
    ['Jasur', [[60, 45, __('Beard trim'), 'Bekzod M.', ''], [195, 45, __('Haircut'), 'Diyor A.', ''], [300, 45, __('Beard trim'), 'Rustam J.', '']]],
    ['Timur', [[30, 60, __('Consultation'), 'Oybek R.', 'completed'], [135, 45, __('Haircut'), 'Eldor N.', ''], [240, 60, __('Colouring'), 'Nilufar D.', '']]],
])

@section('content')
    {{-- The hero stands alone on the first screen and enters once. --}}
    <section class="relative grid items-center gap-12 py-12 lg:min-h-[calc(100svh-4.5rem)] lg:grid-cols-[1fr_1.15fr] lg:py-16" data-enter>
        <div class="hero-canvas pointer-events-none absolute inset-0 -z-10" aria-hidden="true"></div>

        <div class="grid gap-6">
            <span class="badge badge-good w-fit" data-enter-item="1">{{ __('Barbershop · Salon · Clinic') }}</span>
            <h1 class="text-4xl font-semibold tracking-tight text-balance sm:text-5xl lg:text-6xl lg:leading-[1.05]" aria-label="{{ __('Bookings, team and takings in one place') }}">
                @foreach (explode(' ', __('Bookings, team and takings in one place')) as $word)<span class="word" style="--i: {{ $loop->index }}" aria-hidden="true">{{ $word }}</span>{{ $loop->last ? '' : ' ' }}@endforeach
            </h1>
            <p class="measure text-lg text-muted" data-enter-item="2">
                {{ __('Customers book on your page or in Telegram. You see the calendar, your staff and the reports in one window.') }}
            </p>
            <form class="flex max-w-lg flex-wrap items-end gap-2" data-enter-item="3" onsubmit="event.preventDefault(); const slug = this.slug.value.trim().toLowerCase(); if (slug) location.href = '/b/' + encodeURIComponent(slug);">
                <label class="field min-w-56 grow">
                    {{ __('Find a business by its short name') }}
                    <input name="slug" placeholder="demo" autocomplete="off" required pattern="[A-Za-z0-9\-_]+">
                </label>
                <button class="btn btn-primary">{{ __('Open booking page') }}</button>
            </form>
            <ul class="flex flex-wrap gap-x-6 gap-y-2 text-sm text-muted" data-enter-item="3">
                <li class="inline-flex items-center gap-2"><x-icon name="check" class="text-brand" />{{ __('Uzbek, Russian and English') }}</li>
                <li class="inline-flex items-center gap-2"><x-icon name="check" class="text-brand" />{{ __('Telegram bot included') }}</li>
                <li class="inline-flex items-center gap-2"><x-icon name="check" class="text-brand" />{{ __('No app to install') }}</li>
            </ul>
        </div>

        {{-- The product as it looks: the owner's day calendar, and a customer booking in Telegram. --}}
        <div class="relative pb-10 max-sm:hidden lg:pb-0" aria-hidden="true" data-enter-visual>
            <div id="hero-3d" class="hero-3d pointer-events-none absolute -inset-x-20 -inset-y-24 -z-10"></div>
            <div class="mock-window relative ml-auto max-w-2xl lg:ml-20">
                {{-- A booking made in Telegram lands in the calendar a moment after the page opens. --}}
                <div class="mock-toast">
                    <span class="person size-7!"><x-icon name="send" /></span>
                    <span class="grid leading-tight"><span class="font-semibold">{{ __('New booking') }}</span><span class="text-muted">Telegram · Jasur · 12:00</span></span>
                </div>
                <div class="mock-bar"><i></i><i></i><i></i><span class="label mx-auto">app.broner.uz</span></div>
                <div class="grid grid-cols-[8.5rem_minmax(0,1fr)]">
                    <div class="grid content-start gap-1 border-r border-line p-3 text-sm">
                        <x-logo class="mb-3 origin-left scale-90" />
                        <span class="nav-item min-h-8! px-2!" aria-selected="true"><x-icon name="calendar" />{{ __('Today') }}</span>
                        <span class="nav-item min-h-8! px-2!"><x-icon name="list-checks" />{{ __('Tasks') }}</span>
                        <span class="nav-item min-h-8! px-2!"><x-icon name="users" />{{ __('Team') }}</span>
                        <span class="nav-item min-h-8! px-2!"><x-icon name="wallet" />{{ __('Money') }}</span>
                    </div>
                    <div class="grid min-w-0 gap-3 p-4">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-semibold">{{ __('Calendar') }}</span>
                            <span class="btn btn-primary btn-small min-h-8! px-3! text-xs!"><x-icon name="plus" />{{ __('New booking') }}</span>
                        </div>
                        <div class="grid grid-cols-[2.5rem_repeat(3,minmax(0,1fr))] text-xs">
                            <span></span>
                            @foreach ($mockDay as [$name])
                                <span class="flex min-w-0 items-center gap-1.5 border-b border-line pb-2 pl-2 font-semibold"><span class="person size-6! text-[0.625rem]!">{{ Str::substr($name, 0, 1) }}</span><span class="truncate">{{ $name }}</span></span>
                            @endforeach
                            <div class="relative h-[22.5rem]">
                                @foreach (['10:00', '11:00', '12:00', '13:00', '14:00'] as $i => $hour)
                                    <span class="absolute right-1.5 -translate-y-1/2 text-[0.625rem] text-muted tabular-nums" style="top: {{ ($i + 1) * 60 }}px">{{ $hour }}</span>
                                @endforeach
                            </div>
                            @foreach ($mockDay as [$name, $visits])
                                <div class="cal-col h-[22.5rem]" style="--hour: 60px">
                                    @foreach ($visits as [$start, $length, $service, $customer, $status])
                                        <span class="cal-event text-[0.6875rem]!" data-status="{{ $status }}" style="top: {{ $start + 1 }}px; height: {{ $length - 3 }}px; --i: {{ $loop->index * 3 + $loop->parent->index }}">
                                            <span class="truncate font-semibold">{{ $service }}</span><span class="truncate text-muted">{{ $customer }}</span>
                                        </span>
                                    @endforeach
                                    @if ($name === 'Jasur')
                                        <span class="cal-event mock-new text-[0.6875rem]!" style="top: 121px; height: 42px">
                                            <span class="truncate font-semibold">{{ __('Haircut') }}</span><span class="truncate text-muted">Malika K.</span>
                                        </span>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>

            <div class="mock-phone absolute -bottom-6 left-0 max-lg:hidden">
                <div class="mock-screen">
                    <div class="flex items-center gap-2 pb-1" style="--i: 0">
                        <x-logo :wordmark="false" />
                        <span class="grid leading-tight"><span class="font-semibold">Broner Bot</span><span class="text-[0.6875rem] opacity-60">bot</span></span>
                    </div>
                    <div class="bubble" style="--i: 0">{{ __('Hello! Choose what you would like to book:') }}</div>
                    <span class="bubble-btn" style="--i: 1"><x-icon name="scissors" />{{ __('Choose a service') }}</span>
                    <span class="bubble-btn" style="--i: 2"><x-icon name="user" />{{ __('Choose a specialist') }}</span>
                    <span class="bubble-btn" style="--i: 3"><x-icon name="clock" />{{ __('Choose day and time') }}</span>
                    <div class="bubble grid gap-0.5" style="--i: 4">
                        <span class="flex items-center gap-1.5 font-semibold"><x-icon name="check" class="text-brand" />{{ __('Booking confirmed') }}</span>
                        <span>{{ __('Haircut') }} · Jasur</span>
                        <span class="tabular-nums opacity-70">12:00</span>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="grid grid-cols-2 gap-3 pb-16 lg:grid-cols-4" aria-label="{{ __('Ready templates for your industry') }}">
        @foreach (array_slice($industries, 0, 4) as $industry)
            <a href="#industries" class="industry-chip spot" data-reveal style="--d: {{ $loop->index }}"><x-icon :name="$industry['icon']" /><span class="min-w-0 leading-tight max-sm:text-sm">{{ $industry['name'] }}</span></a>
        @endforeach
    </section>

    <section class="grid gap-10 border-t border-line py-16 sm:grid-cols-3 sm:gap-6">
        <div class="grid content-start gap-3" data-reveal style="--d: 0">
            <span class="avatar size-10"><x-icon name="calendar" /></span>
            <h2 class="text-lg font-semibold">{{ __('Take bookings on your own page') }}</h2>
            <p class="text-muted">{{ __('Services, places, specialists and free times. Customers book without creating an account.') }}</p>
        </div>
        <div class="grid content-start gap-3" data-reveal style="--d: 1">
            <span class="avatar size-10"><x-icon name="message" /></span>
            <h2 class="text-lg font-semibold">{{ __('Book and check in through Telegram') }}</h2>
            <p class="text-muted">{{ __('Customers book and get reminders in the bot. Staff check in, see their day and report on tasks there.') }}</p>
        </div>
        <div class="grid content-start gap-3" data-reveal style="--d: 2">
            <span class="avatar size-10"><x-icon name="wallet" /></span>
            <h2 class="text-lg font-semibold">{{ __('See takings by place and employee') }}</h2>
            <p class="text-muted">{{ __('Staff record what each customer paid at the desk. Reports split takings by place, channel and employee.') }}</p>
        </div>
    </section>

    <section class="grid gap-8 border-t border-line py-16" id="industries">
        <div class="grid gap-3" data-reveal>
            <h2 class="text-3xl font-medium tracking-tight">{{ __('Ready templates for your industry') }}</h2>
            <p class="measure text-muted">{{ __('Pick your industry when you start: services, lengths and opening hours are filled in, and you change them to yours.') }}</p>
        </div>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($industries as $industry)
                <article class="panel spot grid gap-4" data-reveal style="--d: {{ $loop->index % 4 }}">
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
