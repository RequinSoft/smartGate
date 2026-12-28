<?php

namespace App\Http\Controllers;

use App\Livewire\Workspace;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'max:255', Rule::when($request->input('email') !== 'sa', 'email')],
            'password' => 'required|string',
        ]);
        $key = 'login:'.hash('sha256', strtolower($credentials['email']).'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => 'Demasiados intentos. Intente nuevamente en un minuto.']);
        }
        if (! Auth::attempt($credentials)) {
            RateLimiter::hit($key, 60);
            Audit::record('auth.failed', properties: ['email' => $credentials['email']]);
            throw ValidationException::withMessages(['email' => 'Credenciales incorrectas.']);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();
        Audit::record('auth.login', $request->user());

        if ($request->user()->must_change_password) {
            return redirect()->route('password.change');
        }

        return redirect()->intended(route(Workspace::homeSectionFor($request->user()) ?? 'vehicle-events', absolute: false));
    }

    public function changePassword(Request $request): RedirectResponse
    {
        $values = $request->validate([
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => ['required', 'string', 'min:12', 'max:128', 'confirmed', 'different:current_password'],
        ], attributes: ['current_password' => 'contraseña actual', 'password' => 'nueva contraseña']);

        $request->user()->forceFill([
            'password' => $values['password'],
            'must_change_password' => false,
            'remember_token' => Str::random(60),
        ])->save();
        $request->session()->regenerate();
        Audit::record('auth.password_changed', $request->user());

        return redirect()->intended(route(Workspace::homeSectionFor($request->user()) ?? 'vehicle-events', absolute: false));
    }

    public function logout(Request $request): RedirectResponse
    {
        Audit::record('auth.logout', $request->user());
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
