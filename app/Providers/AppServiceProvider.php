<?php

namespace App\Providers;

use App\Contracts\EInvoiceDriver;
use App\Models\Device;
use App\Models\InventoryItem;
use App\Models\User;
use App\Modules\Ssl\Services\SslProviderRegistry;
use App\Observers\DeviceObserver;
use App\Observers\InventoryItemObserver;
use App\Services\Billing\ManualEInvoiceDriver;
use App\Services\Installer\InstallerService;
use App\Support\AppSettings;
use App\Support\Branding;
use App\Support\GridFilters;
use App\Support\GridSort;
use App\Support\Logging\RequestContext;
use App\Support\Theme;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laravel\Dusk\DuskServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Laravel Dusk is excluded from package auto-discovery
        // (composer.json -> extra.laravel.dont-discover) and registered here
        // ONLY for the dedicated `dusk` environment that .env.dusk declares.
        //
        // Dusk's own provider guard is `environment() !== 'production'`, and it
        // publishes GET /_dusk/login/{userId} — an unauthenticated "log in as
        // any user id" route. That guard is not sufficient here: .env.example
        // ships APP_ENV=local and bootstrap/app.php copies it verbatim on first
        // boot, so a real deployment that never sets APP_ENV would have served
        // that route to anyone. Binding registration to `dusk` (never a
        // production value) closes it even when APP_ENV is left misconfigured.
        //
        // `php artisan dusk` swaps .env for .env.dusk (APP_ENV=dusk) before
        // booting, so the browser suite is unaffected.
        if ($this->shouldRegisterDusk() && class_exists(DuskServiceProvider::class)) {
            $this->app->register(DuskServiceProvider::class);
        }

        // Per-request log correlation state shared with the logging
        // processors (see App\Support\Logging\RequestContext).
        $this->app->singleton(RequestContext::class);

        // SSL provider drivers register into this registry; a singleton keeps
        // registrations visible to every consumer in the request.
        $this->app->singleton(SslProviderRegistry::class);

        // E-invoicing: the manual driver records an IRN the admin obtained
        // from the IRP. Nothing calls an external e-invoice API yet, so this
        // is the only implementation and the contract keeps the seam open.
        $this->app->bind(EInvoiceDriver::class, ManualEInvoiceDriver::class);
    }

    /**
     * Whether Laravel Dusk's service provider may be registered this request.
     *
     * Never true for an HTTP request outside the `dusk` environment — that is
     * what keeps GET /_dusk/login/{userId} off a production host.
     */
    private function shouldRegisterDusk(): bool
    {
        if ($this->app->environment('dusk')) {
            return true;
        }

        // Chicken-and-egg: the `dusk` artisan command is itself provided by
        // DuskServiceProvider, and it is what swaps in .env.dusk (APP_ENV=dusk).
        // If the provider were bound to the dusk environment alone, the command
        // that produces that environment could never be invoked. Registering it
        // for its own CLI invocations keeps the browser suite working without
        // ever serving a route: console requests route nothing over HTTP, and
        // `php artisan serve` handles requests in a separate non-console
        // process, so this branch cannot expose the login endpoint.
        if (! $this->app->runningInConsole()) {
            return false;
        }

        $command = $_SERVER['argv'][1] ?? '';

        return $command === 'dusk' || str_starts_with($command, 'dusk:');
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrapFive();

        Device::observe(DeviceObserver::class);
        InventoryItem::observe(InventoryItemObserver::class);

        GridFilters::register();
        GridSort::register();

        // While the application is not installed (no install.lock), the setup
        // wizard must be able to render before the database even exists.
        // DB-backed session/cache would throw on the wizard page (no tables
        // yet), so force the file drivers until the lock file appears.
        if (! InstallerService::lockExists()) {
            config(['session.driver' => 'file', 'cache.default' => 'file']);
        }

        // Runtime timezone — the saved Settings > General > Timezone value wins
        // over the config default (env APP_TIMEZONE). Laravel stamps PHP's default
        // timezone once during boot from config('app.timezone'), which cannot see
        // DB-backed settings yet, so re-apply here for every request. Both config
        // and date_default_timezone_set are updated: Carbon/Blade helpers read the
        // former, plain PHP date() reads the latter.
        // Defensive try/catch: the settings table does not exist before install or
        // mid-migration; an unreadable value simply keeps the config default.
        try {
            $savedTimezone = AppSettings::get('timezone');
            if (is_string($savedTimezone) && $savedTimezone !== ''
                && in_array($savedTimezone, \DateTimeZone::listIdentifiers(), true)) {
                config(['app.timezone' => $savedTimezone]);
                date_default_timezone_set($savedTimezone);
            }
        } catch (\Throwable) {
            // Not installed / no settings table yet — keep env/config default.
        }

        // ------------------------------------------------------------------
        // HostVexa branding — DB settings win over config/env at runtime.
        // Mirrors the timezone pattern above: try/catch so
        // pre-install boots (no settings table) keep the shipped defaults
        // and never throw. Delegates value resolution to App\Support\Branding
        // (fallback chain: DB → config → hardcoded).
        // ------------------------------------------------------------------
        try {
            $appName = Branding::appName();
            $tagline = Branding::tagline();

            if ($appName !== '') {
                config(['app.name' => $appName]);
                config(['adminlte.title' => $appName]);
                config(['adminlte.logo_img_alt' => $appName]);
            }

            // Tagline drives the title postfix — " | Hosting Management Platform".
            // Only override when DB has a non-empty tagline; clearing it keeps
            // whatever config/adminlte.php declares (or removes postfix entirely
            // if the admin explicitly wants no suffix).
            if ($tagline !== '' && $tagline !== Branding::DEFAULT_TAGLINE) {
                config(['adminlte.title_postfix' => ' | '.$tagline]);
            } elseif ($tagline !== '') {
                // Tagline is default but still ensure postfix matches it (covers
                // fresh installs where DB tagline equals default).
                $currentPostfix = (string) config('adminlte.title_postfix');
                if ($currentPostfix === '' || str_contains($currentPostfix, 'Hosting Management Platform')) {
                    config(['adminlte.title_postfix' => ' | '.$tagline]);
                }
            }

            // Logo / mark
            config(['adminlte.logo' => Branding::logoHtml()]);

            // logo_img should be a path relative to public/ for asset() in
            // sidebar.blade.php, but Branding resolves storage URLs for the
            // view share. For config backwards-compat, store the raw relative
            // path: sidebar.blade.php will still call asset().
            $logoPath = Branding::logoPath();
            if ($logoPath !== '') {
                // If it's a storage path, keep raw for config but views use branding mark_url.
                // If it's a public asset path, put it straight into config.
                if (! str_starts_with($logoPath, 'branding/') && ! str_starts_with($logoPath, 'storage/')) {
                    config(['adminlte.logo_img' => ltrim($logoPath, '/')]);
                }
                // Storage-backed logos: sidebar.blade.php reads config logo_img via asset(),
                // which would 404 for a storage path. Leave the default mark in config
                // and let the View share (`branding.mark_url`) be the authoritative URL
                // for any template that wants the uploaded logo. The sidebar override
                // is handled via the branding view data — see composer below.
            }

            // Footer — {year} already interpolated by Branding::footerText()
            config(['adminlte.footer_left' => Branding::footerText()]);

            // Sidebar theme — branding key wins over legacy general key.
            $brandingTheme = Branding::sidebarThemeResolved();
            if (in_array($brandingTheme, ['dark', 'light'], true)) {
                config(['adminlte.sidebar_theme' => $brandingTheme]);
            }

            // Mail from name — when the admin hasn't set a dedicated From name,
            // use the branding app name so transactional emails carry HostVexa
            // (or the custom name) instead of the .env default.
            $mailFromName = trim((string) config('mail.from.name'));
            $envAppName = (string) env('APP_NAME', '');
            $legacyMailName = trim((string) AppSettings::get('mail_from_name'));
            if ($legacyMailName === '' && ($mailFromName === '' || $mailFromName === 'Laravel' || $mailFromName === $envAppName)) {
                config(['mail.from.name' => $appName]);
            }
        } catch (\Throwable) {
            // Branding table/group unreadable — keep shipped defaults.
        }

        // Share branding to every Blade view — `$branding` is available in all
        // blades (master, auth, client portal, emails, PDFs) without each
        // controller having to pass it. Also re-resolve per-request via a
        // composer so queued/PDF renders that boot without HTTP still see it;
        // the closure re-reads Branding::all() rather than capturing stale config.
        try {
            View::share('branding', Branding::all());

            View::composer('*', function ($view) {
                // Re-resolve fresh so late mutations (e.g. tests that mock
                // settings mid-request) are reflected. Cheap — AppSettings is
                // request-cached and Branding does no I/O beyond that.
                try {
                    $view->with('branding', Branding::all());
                } catch (\Throwable) {
                    // Never break view rendering if branding is unreadable.
                }

                // Colour scheme for <html data-bs-theme>. Cheap: one cookie read.
                try {
                    $view->with('themePreference', Theme::preference());
                    $view->with('themeResolved', Theme::resolved());
                } catch (\Throwable) {
                    // Queued/PDF renders with no request — leave both unset, which
                    // reads as Auto and falls through to the client resolver.
                }
            });
        } catch (\Throwable) {
            // View system not booted (e.g. pure console without views) — safe to ignore.
        }

        // Bridge the RBAC permission vocabulary (adminlte_roles / adminlte_roles
        // permissions, see App\Models\Concerns\HasRoles) into Laravel's Gate so
        // the `@can('permission.name')` directives used by the admin views work
        // against the same permission table the route middleware uses.
        Gate::before(function ($user, string $ability) {
            if (! $user instanceof User) {
                return null;
            }

            if ($user->hasPermission($ability)) {
                return true;
            }

            // Fallback: `*.manage` implies `*.view`
            if (str_ends_with($ability, '.view')) {
                $manage = substr($ability, 0, -5).'.manage';
                if ($user->hasPermission($manage)) {
                    return true;
                }
            }

            return null;
        });

        // Role-aware sidebar menus (see config/adminlte.php menu items).
        // Client items use a custom `RoleFilter` (bypasses the Gate system
        // because the AdminLTE package's Gate::before short-circuits for
        // admin users). Admin section headers still use `can: 'admin.panel'`
        // which works correctly — the Gate::before bridge returns null for
        // non-permission abilities, falling through to this definition.
        Gate::define('admin.panel', fn (User $user) => ! $user->hasRole('client'));

        // Default API limiter — applied to the whole `api` middleware group via
        // `$middleware->throttleApi()` in bootstrap/app.php. Keyed per user when
        // authenticated, per IP otherwise. Generous ceiling: it exists to stop
        // runaway abuse, not to constrain legitimate API consumers.
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->getAuthIdentifier() ?: $request->ip());
        });

        // First-run installer — brute-forcing the wizard's DB/admin credentials
        // is a classic takeover vector, so keep this tight and per-IP.
        RateLimiter::for('install', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        // Public self-registration — throttled per IP to slow spam/credential
        // stuffing while leaving genuine sign-ups unaffected.
        RateLimiter::for('register', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        // Client invoice payment — throttled per user to stop accidental or
        // malicious duplicate payment submissions.
        RateLimiter::for('payments', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->getAuthIdentifier() ?: $request->ip());
        });

        // Inbound gateway webhooks — per IP, and far looser than the customer
        // payment form: a gateway legitimately bursts (delivery retries, several
        // customers paying at once) from a small set of addresses, and
        // throttling one into a 429 costs us the payment confirmation.
        RateLimiter::for('payment-webhooks', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip());
        });

        // Admin impersonation — per-user cap on session switches.
        RateLimiter::for('impersonate', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->getAuthIdentifier() ?: $request->ip());
        });

        // Admin panel writes — applied to the `permission:`-gated admin resource
        // routes via the `throttle:admin` middleware on every admin group header.
        // READ/WRITE-AWARE: read-only browsing (GET/HEAD/OPTIONS) gets a generous
        // ceiling so list pagination is never throttled, while state-changing
        // requests (POST/PUT/PATCH/DELETE) are capped tightly per user to blunt
        // brute-force / abusive submissions on permission-gated endpoints.
        RateLimiter::for('admin', function (Request $request) {
            $key = $request->user()?->getAuthIdentifier() ?: $request->ip();

            return $request->isMethod('GET')
                ? Limit::perMinute(300)->by($key)
                : Limit::perMinute(30)->by($key);
        });

        // Global search — applied as `throttle:search` to the typeahead and
        // full-results routes, which opt OUT of `throttle:admin` so a single
        // keystroke is not charged to two buckets. The palette debounces at
        // 250ms, so a sustained typist peaks at ~240 requests/min; 300/min
        // matches the `admin` limiter's GET ceiling and still stops a scripted
        // flood. Keyed per user (IP only for the unauthenticated caller the
        // route's `auth` middleware rejects anyway), so one noisy staff member
        // cannot throttle everybody else.
        RateLimiter::for('search', function (Request $request) {
            return Limit::perMinute(300)->by($request->user()?->getAuthIdentifier() ?: $request->ip());
        });

        // Chat writes — applied as `throttle:chat` to the chat's message routes,
        // which additionally opt OUT of `throttle:admin`. Chat is the one admin
        // surface where a human legitimately posts faster than the 30/min the
        // `admin` limiter allows for writes: a busy channel plus reactions hits
        // that ceiling in normal use, and a 429 there loses a message the user
        // has already typed. 60/min per user is the Slack-like budget the plan
        // specifies, and it still stops a scripted flood dead.
        //
        // Keyed per user (falling back to IP only for an unauthenticated caller
        // that the route's `auth` middleware would have rejected anyway), so one
        // noisy staff member cannot throttle everybody else.
        RateLimiter::for('chat', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->getAuthIdentifier() ?: $request->ip());
        });

        // --- customer chat widget (unauthenticated, routes/chat.php) --------
        //
        // These three replace a single `throttle:30,1` that covered the whole
        // guest group. That one limit could not be right for all of it: it was
        // simultaneously too loose for the endpoint that creates rows and too
        // tight for the widget's own background traffic. The widget spends 10
        // requests a minute polling and up to 12 more on typing heartbeats, so
        // a SINGLE customer who is actively typing could approach 30/min on
        // their own, and two colleagues behind one office NAT — a guest has no
        // user id, so the key is the shared IP — went over it reliably. The
        // resulting 429 surfaced as a widget that had silently stopped working.
        //
        // Splitting by what each endpoint costs keeps the cheap, chatty calls
        // generous while tightening the two that are genuinely expensive.

        // Opening a conversation. This is the one that mints rows, and it is
        // the abuse the original per-IP limit was really aimed at. A person
        // opens a chat once; ten a minute is already far past human.
        RateLimiter::for('chat-start', function (Request $request) {
            return Limit::perMinute(10)->by('chat-start:'.$request->ip());
        });

        // File uploads, kept OFF the generous limit below. Attachments are
        // capped at 10MB each, so letting them run at the widget's rate would
        // be a way to write a gigabyte a minute to the disk.
        RateLimiter::for('chat-attach', function (Request $request) {
            return Limit::perMinute(10)->by('chat-attach:'.$request->ip());
        });

        // Everything else the widget does: polling for replies, typing
        // heartbeats, sending messages, websocket channel auth. Sized so that
        // several visitors behind one address can all be served at once —
        // roughly 25/min each in the worst case of a customer who never stops
        // typing, and nearer 11 in ordinary use.
        //
        // Still keyed on IP rather than on the guest token. The token is worth
        // more as a key (it would give each visitor their own budget) but it
        // arrives in a request header, so a flooder would simply send a fresh
        // random one per request and buy themselves unlimited buckets. An
        // attacker-supplied rate-limit key is not a rate limit.
        RateLimiter::for('chat-widget', function (Request $request) {
            return Limit::perMinute(120)->by('chat-widget:'.$request->ip());
        });

        // Password reset email — 3 per 10 minutes per actor+target URL to prevent
        // spamming reset links at a specific user account.
        RateLimiter::for('password-reset-email', function (Request $request) {
            $key = ($request->user()?->getAuthIdentifier() ?: $request->ip()).'|'.$request->path();

            return Limit::perMinutes(10, 3)->by($key)->response(function () {
                return back()->withErrors(['error' => 'Too many password reset requests. Please wait before trying again.']);
            });
        });

        // Password direct-set — 5 per minute per actor+target URL to blunt
        // any attempt to cycle passwords through the admin form.
        RateLimiter::for('password-set', function (Request $request) {
            $key = ($request->user()?->getAuthIdentifier() ?: $request->ip()).'|'.$request->path();

            return Limit::perMinute(5)->by($key)->response(function () {
                return back()->withErrors(['error' => 'Too many password set attempts. Please wait before trying again.']);
            });
        });
    }
}
