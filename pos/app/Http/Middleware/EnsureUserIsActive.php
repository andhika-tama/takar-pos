<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** ACC-3: a deactivated user is signed out on their next request. */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && ! $request->user()->active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $message = __('Your account has been deactivated. Ask the Owner to activate it again.');

            // The till's fetch would follow a redirect to the sign-in page and read its 200 as "recorded" (OFF-12).
            // Livewire's own requests keep the redirect: its client follows it to the sign-in page.
            if ($request->expectsJson() && ! $request->hasHeader('X-Livewire')) {
                return response()->json(['message' => $message], 401);
            }

            return redirect()->route('login')->with('status', $message);
        }

        return $next($request);
    }
}
