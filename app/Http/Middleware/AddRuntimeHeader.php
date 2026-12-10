<?php

namespace App\Http\Middleware;

use App\Support\Runtime;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds X-Cipi-Runtime to every response, so `curl -sI` tells you whether a
 * URL was served by the Cipi server or by AWS Lambda. Turn it off with
 * DEMO_RUNTIME_HEADER=false: it names the server's host and release.
 */
class AddRuntimeHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (config('demo.runtime_header')) {
            $response->headers->set('X-Cipi-Runtime', Runtime::header());
        }

        return $response;
    }
}
