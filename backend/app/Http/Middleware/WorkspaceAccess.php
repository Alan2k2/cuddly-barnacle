<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class WorkspaceAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = config('erp.workspace_key');
        abort_unless(is_string($key) && strlen($key) >= 32, 503, 'The workspace access key is not configured.');
        abort_unless(hash_equals($key, $request->bearerToken() ?? ''), 401, 'A valid workspace access key is required.');

        return $next($request);
    }
}
