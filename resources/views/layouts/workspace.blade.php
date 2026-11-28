<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#120f17">
        <title>@yield('title', 'Broner') · Broner</title>
        <link rel="icon" type="image/svg+xml" href="/brand/broner-mark.svg">
        @php($messages = is_file(lang_path(app()->getLocale().'.json')) ? json_decode(file_get_contents(lang_path(app()->getLocale().'.json')), true) : [])
        <script>window.BRONER = @json(['locale' => app()->getLocale(), 'messages' => $messages]);</script>
        @fonts
        @vite(array_merge(['resources/css/app.css'], $scripts ?? []))
    </head>
    {{--
        The staff app: a narrow rail of sections on the left (a bar along the
        bottom on a phone), a glass top bar with the clock and the account,
        and the chosen section in a large glass frame.
    --}}
    <body class="antialiased">
        <div class="shell">
            <aside class="rail">
                @yield('rail-top')
                <nav id="tabs" role="tablist" class="rail-nav" aria-label="{{ __('Sections') }}"></nav>
            </aside>

            <div class="grid min-w-0 content-start gap-4 p-3 pb-28 sm:p-4 lg:pb-4">
                <header class="topbar">
                    @yield('topbar')
                </header>

                <main class="frame">
                    @yield('content')
                </main>
            </div>
        </div>
    </body>
</html>
