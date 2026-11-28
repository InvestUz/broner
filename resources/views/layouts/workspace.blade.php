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
    {{-- The staff app: a sidebar with the business and its sections, the chosen section beside it. On a phone the sidebar becomes a top bar. --}}
    <body class="antialiased">
        <div class="shell">
            <aside class="sidebar">
                <div class="flex items-center justify-between gap-2">
                    <a href="{{ route('home') }}" aria-label="{{ __('Broner, start page') }}"><x-logo /></a>
                    <div class="flex items-center gap-1 lg:hidden">
                        <x-lang />
                        @yield('account-actions')
                    </div>
                </div>

                @yield('sidebar')

                <div class="sidebar-foot max-lg:hidden">
                    <x-lang class="w-fit" />
                    @yield('account')
                </div>
            </aside>

            <main class="min-w-0 px-4 pt-6 pb-20 sm:px-6 lg:px-10 lg:pt-8">
                @yield('content')
            </main>
        </div>
    </body>
</html>
