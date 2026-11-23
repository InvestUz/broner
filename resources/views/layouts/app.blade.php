<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#0b7a5c">
        <title>@yield('title', 'Broner') · Broner</title>
        <link rel="icon" type="image/svg+xml" href="/brand/broner-mark.svg">
        @php($messages = is_file(lang_path(app()->getLocale().'.json')) ? json_decode(file_get_contents(lang_path(app()->getLocale().'.json')), true) : [])
        <script>window.BRONER = @json(['locale' => app()->getLocale(), 'messages' => $messages]);</script>
        @fonts
        @vite(array_merge(['resources/css/app.css'], $scripts ?? []))
    </head>
    <body class="flex min-h-screen flex-col antialiased">
        <header class="site-header">
            <div class="mx-auto flex max-w-6xl items-center justify-between gap-4 px-4 sm:px-6">
                <a href="{{ route('home') }}" aria-label="{{ __('Broner, start page') }}"><x-logo /></a>
                <nav class="flex items-center gap-2 text-sm">
                    @yield('nav')
                    <span class="lang" role="group" aria-label="{{ __('Language') }}">
                        @foreach (['uz' => 'UZ', 'ru' => 'RU', 'en' => 'EN'] as $code => $label)
                            <a href="{{ route('locale', $code) }}" @class(['lang-on' => app()->getLocale() === $code]) @if (app()->getLocale() === $code) aria-current="true" @endif hreflang="{{ $code }}">{{ $label }}</a>
                        @endforeach
                    </span>
                </nav>
            </div>
        </header>

        <main class="mx-auto w-full max-w-6xl grow px-4 pb-20 sm:px-6">
            @yield('content')
        </main>

        <footer class="border-t border-line">
            <div class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-3 px-4 py-5 text-sm text-muted sm:px-6">
                <span>© {{ date('Y') }} Broner</span>
                <span>{{ __('Online booking for service businesses') }}</span>
            </div>
        </footer>
    </body>
</html>
