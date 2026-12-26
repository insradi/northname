<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The client area and checkout are for customers (P40). Staff sign in at /admin, and the admin panel and the
 * storefront share one sign-in, so a staff member who opens a customer page gets a page that says so, with the way to
 * the admin panel or out, instead of a bare 403.
 *
 * A customer who closed their account (P57) and still has a session somewhere is signed out there too.
 */
class EnsureCustomer
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->is_staff) {
            return response()->view('account.staff', ['user' => $user], 403);
        }

        if ($user instanceof User && $user->isClosed()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login');
        }

        return $next($request);
    }
}
