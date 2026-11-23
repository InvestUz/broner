@extends('layouts.app', ['scripts' => ['resources/js/business.js']])

@section('title', $organization->name)

@section('content')
    <div id="business" data-org="{{ $organization->slug }}">
        <section class="flex items-start gap-4 py-8">
            <span class="avatar" aria-hidden="true">{{ Str::upper(Str::substr($organization->name, 0, 1)) }}</span>
            <div class="grid gap-1">
                <h1 class="text-3xl font-medium tracking-tight sm:text-4xl">{{ $organization->name }}</h1>
                <ul id="places" class="grid gap-0.5 text-sm text-muted"></ul>
            </div>
        </section>

        <div id="load-error" class="notice notice-bad" role="alert" hidden></div>

        <div class="grid items-start gap-8 lg:grid-cols-[1fr_22rem]">
            <ol class="grid gap-8">
                <li class="grid gap-3">
                    <h2 class="step"><span>1</span><span>{{ __('Service') }}</span></h2>
                    <div id="services" class="grid gap-3 sm:grid-cols-2"></div>
                </li>
                <li id="step-who" class="grid gap-3" hidden>
                    <h2 class="step"><span>2</span><span>{{ __('Place and specialist') }}</span></h2>
                    <div id="branches" class="grid gap-3 sm:grid-cols-2"></div>
                    <div id="employees" class="grid grid-cols-2 gap-3 sm:grid-cols-3"></div>
                </li>
                <li id="step-when" class="grid gap-3" hidden>
                    <h2 class="step"><span>3</span><span>{{ __('Day and time') }}</span></h2>
                    <div id="days" class="flex gap-2 overflow-x-auto pb-1"></div>
                    <div id="slots" class="grid grid-cols-3 gap-2 sm:grid-cols-5" aria-live="polite"></div>
                </li>
                <li id="step-you" class="grid gap-3" hidden>
                    <h2 class="step"><span>4</span><span>{{ __('Your details') }}</span></h2>
                    <form id="details" class="grid gap-3 sm:grid-cols-2" novalidate>
                        <label class="field">
                            {{ __('Your name') }}
                            <input name="name" autocomplete="name" maxlength="120" required>
                        </label>
                        <label class="field">
                            {{ __('Phone') }}
                            <input name="phone" type="tel" autocomplete="tel" inputmode="tel" placeholder="+998901234567" required>
                        </label>
                        <label class="field sm:col-span-2">
                            {{ __('Email (optional)') }}
                            <input name="email" type="email" autocomplete="email" maxlength="255">
                            <span class="font-normal text-muted">{{ __('We send your confirmation, a reminder and the link to this booking there.') }}</span>
                        </label>
                    </form>
                    <p class="text-muted">{{ __('We use your phone number to find your booking and to tell you if anything changes.') }}</p>
                </li>
            </ol>

            <aside class="summary lg:sticky lg:top-6" aria-label="{{ __('Your booking') }}">
                <div id="summary-main" class="summary-main grid gap-4"></div>
                <div class="summary-foot grid gap-3">
                    <div id="ticket-price" class="flex items-baseline justify-between gap-4"></div>
                    <div id="book-error" class="notice notice-bad" role="alert" hidden></div>
                    <button id="book" class="btn btn-primary w-full" disabled>{{ __('Book this visit') }}</button>
                    <p id="book-hint" class="text-sm text-muted"></p>
                </div>
            </aside>
        </div>
    </div>
@endsection
