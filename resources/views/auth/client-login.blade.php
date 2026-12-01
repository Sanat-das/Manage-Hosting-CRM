@extends('adminlte::auth.auth-master', ['authType' => 'login', 'title' => 'Client portal — HostVexa'])

@section('auth_body')
    <p class="login-box-msg">{{ __('Client Portal — Sign in to manage your services') }}</p>

    <form action="{{ route('login') }}" method="post">
        @csrf
        {{-- Generic throttle / credential error — surfaced via email key without leaking whether the account exists --}}
        @if($errors->has('email'))
            <div class="alert alert-danger py-2 small" role="alert" aria-live="polite">
                {{ $errors->first('email') }}
            </div>
        @endif

        <label class="form-label" for="email">{{ __('adminlte.email') }}</label>
        <div class="input-group mb-3">
            <input type="email" id="email" name="email" value="{{ old('email') }}"
                   class="form-control @error('email') is-invalid @enderror"
                   placeholder="{{ __('adminlte.email') }}" required autofocus
                   autocomplete="email" aria-label="{{ __('adminlte.email') }}">
            <div class="input-group-text"><span class="bi bi-envelope" aria-hidden="true"></span></div>
            @error('email')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
        </div>

        <label class="form-label" for="password">{{ __('adminlte.password') }}</label>
        <div class="input-group mb-3" data-password-field>
            <input type="password" id="password" name="password" data-password-input
                   class="form-control @error('password') is-invalid @enderror"
                   placeholder="{{ __('adminlte.password') }}" required
                   autocomplete="current-password" aria-label="{{ __('adminlte.password') }}">
            <div class="input-group-text"><span class="bi bi-lock-fill" aria-hidden="true"></span></div>
            <x-password-actions :generate="false" :copy="false" />
            @error('password')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
        </div>

        @include('components.math-captcha')

        <div class="row">
            <div class="col-8">
                <div class="form-check">
                    <input type="checkbox" name="remember" class="form-check-input" id="remember" aria-label="{{ __('adminlte.remember_me') }}">
                    <label class="form-check-label" for="remember">{{ __('adminlte.remember_me') }}</label>
                </div>
            </div>
            <div class="col-4">
                <button type="submit" class="btn btn-primary w-100">{{ __('adminlte.sign_in') }}</button>
            </div>
        </div>
    </form>

    <p class="mb-1 mt-3">
        <a href="{{ route('password.request') }}">{{ __('adminlte.i_forgot_my_password') }}</a>
    </p>
    @if (Route::has('register'))
        <p class="mb-1">
            <a href="{{ route('register') }}" class="text-center">{{ __('adminlte.register_new_membership') }}</a>
        </p>
    @endif
    <p class="mb-0 text-center">
        <a href="{{ route('admin.login') }}" class="text-muted">{{ __('Staff login') }}</a>
    </p>
@endsection
