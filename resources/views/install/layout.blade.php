<!DOCTYPE html>
<html lang="en" @if (! empty($themeResolved)) data-bs-theme="{{ $themeResolved }}" @endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ config('adminlte.title', config('app.name')) }} — Setup</title>
    {{-- Resolve the theme before first paint. Shares the app-wide keys
         (adminlte.colorMode in localStorage, mh_theme cookie) so a choice made
         here carries into the panel once setup finishes. --}}
    <script>
        (function () {
            try {
                var match = document.cookie.match(/(?:^|;\s*)mh_theme=([^;]+)/);
                var preference = localStorage.getItem('adminlte.colorMode')
                    || (match ? decodeURIComponent(match[1]) : 'auto');
                var resolved = preference === 'auto'
                    ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
                    : preference;
                document.documentElement.setAttribute('data-bs-theme', resolved);
                document.documentElement.setAttribute('data-preference', preference);
            } catch (e) {
                /* Storage blocked — the runtime script below still resolves Auto. */
            }
        })();
    </script>
    {{-- Password field controls. A separate Vite entry: this layout has no
         Bootstrap and no AdminLTE bundle, so the main entry cannot come along. --}}
@php
    $_pfAsset = null;
    try {
        $_pfAsset = \Illuminate\Support\Facades\Vite::asset('resources/js/password-field.js');
    } catch (\Throwable) {
        $_pfAsset = null;
    }
@endphp
@if (is_string($_pfAsset))
    @vite('resources/js/password-field.js')
@endif
{{-- Standalone, token-backed stylesheet for this layout: no Bootstrap, no
     AdminLTE bundle. Guarded like the password entry so a missing manifest
     cannot break first-run setup. --}}
@php
    $_installerCss = null;
    try {
        $_installerCss = \Illuminate\Support\Facades\Vite::asset('resources/css/installer.css');
    } catch (\Throwable) {
        $_installerCss = null;
    }
@endphp
@if (is_string($_installerCss))
    @vite('resources/css/installer.css')
@endif
</head>
<body>
    <main class="shell">
        <header class="brand">
            <div class="mark">{{ strtoupper(substr(config('adminlte.title', config('app.name')), 0, 1)) }}</div>
            <div>
                <h1>{{ config('adminlte.title', config('app.name')) }}</h1>
                <p>First-run setup</p>
            </div>
            <div class="theme-toggle" role="group" aria-label="Colour scheme">
                <button type="button" data-install-theme="light" aria-pressed="false">Light</button>
                <button type="button" data-install-theme="dark" aria-pressed="false">Dark</button>
                <button type="button" data-install-theme="auto" aria-pressed="true">Auto</button>
            </div>
        </header>

        <div class="card">
            @if ($errors->has('installer'))
                <div class="alert alert-error">{{ $errors->first('installer') }}</div>
            @endif
            @yield('content')
        </div>

        <p class="footnote">Setup wizard — this page is disabled after installation completes.</p>
    </main>

    <script>
        (function () {
            var root = document.documentElement;
            var buttons = document.querySelectorAll('[data-install-theme]');

            function resolve(preference) {
                return preference === 'auto'
                    ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
                    : preference;
            }

            function paint(preference) {
                root.setAttribute('data-preference', preference);
                root.setAttribute('data-bs-theme', resolve(preference));
                buttons.forEach(function (button) {
                    button.setAttribute('aria-pressed',
                        button.dataset.installTheme === preference ? 'true' : 'false');
                });
            }

            paint(root.getAttribute('data-preference') || 'auto');

            buttons.forEach(function (button) {
                button.addEventListener('click', function () {
                    var preference = button.dataset.installTheme;
                    try {
                        localStorage.setItem('adminlte.colorMode', preference);
                        document.cookie = 'mh_theme=' + encodeURIComponent(preference)
                            + '; path=/; max-age=31536000; samesite=lax';
                    } catch (e) {
                        /* Storage blocked — the choice still applies to this page. */
                    }
                    paint(preference);
                });
            });

            window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function () {
                if (root.getAttribute('data-preference') === 'auto') paint('auto');
            });
        })();
    </script>
</body>
</html>
