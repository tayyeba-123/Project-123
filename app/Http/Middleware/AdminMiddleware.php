<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        \Log::info('=== AdminMiddleware Debug ===', [
            'authenticated' => auth()->check(),
            'user_id' => auth()->id(),
            'user_object' => auth()->user() ? auth()->user()->toArray() : null,
            'user_role' => auth()->user() ? auth()->user()->role : 'no user',
            'request_url' => $request->url(),
            'request_method' => $request->method()
        ]);
        
        if (!auth()->check()) {
            \Log::warning('AdminMiddleware: User not authenticated');
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated'
            ], 401);
        }

        $user = auth()->user();
        $userRole = $user->role;

        \Log::info('AdminMiddleware: Role check', [
            'user_role' => $userRole,
            'is_admin' => ($userRole === 'admin'),
            'role_type' => gettype($userRole)
        ]);

        if ($userRole !== 'admin') {
            \Log::warning('AdminMiddleware: Access denied', [
                'user_id' => $user->id,
                'user_role' => $userRole,
                'expected_role' => 'admin'
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Access denied. Admin privileges required.',
                'debug' => [
                    'current_role' => $userRole,
                    'required_role' => 'admin'
                ]
            ], 403);
        }

        \Log::info('AdminMiddleware: Access granted');
        return $next($request);
    }
}