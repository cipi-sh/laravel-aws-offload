<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>{{ $title ?? config('app.name') }}</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="min-h-screen bg-stone-50 text-stone-900 antialiased">
        <div class="mx-auto max-w-6xl px-4 py-8 sm:px-6">
            @yield('content')

            <footer class="mt-12 border-t border-stone-200 pt-6 text-sm text-stone-500">
                A demo of <a class="underline" href="https://cipi.sh/docs/serverless">Cipi Serverless</a>.
                Deployed with <a class="underline" href="https://cipi.sh">Cipi</a> — Laravel &amp; PHP? Consider it deployed.
            </footer>
        </div>
    </body>
</html>
