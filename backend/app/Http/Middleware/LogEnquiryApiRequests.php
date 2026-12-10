<?php

namespace App\Http\Middleware;

use App\Services\ApiRequestLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LogEnquiryApiRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = microtime(true);
        $response = $next($request);

        ApiRequestLogger::log($request, $response, $startedAt);

        return $response;
    }
}
