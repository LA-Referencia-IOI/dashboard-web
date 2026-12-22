<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class RequirePasswordChange
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->user()->must_change_password) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Change your temporary password first.'], 403);
            }
            return redirect()->route('initial-password.edit');
        }

        // A different session completed rotation. Never grant this one
        // access on the strength of the expired temporary password.
        if ($request->session()->has('initial_login')) {
            auth()->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            return redirect()->route('login');
        }

        return $next($request);
    }
}
