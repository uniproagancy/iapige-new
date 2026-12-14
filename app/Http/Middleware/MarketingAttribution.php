<?php

namespace App\Http\Middleware;

use App\Services\Marketing\Attribution;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class MarketingAttribution
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('marketing.enabled') && $request->isMethod('GET') && ! $request->ajax()
            && ! $request->is('admin','admin/*','livewire/*','feed/*','feeds/*','payment/*','cron/*','invoice/*','courier/*','up')
            && ! $request->wantsJson()) {
            app(Attribution::class)->observe($request);
        }
        return $next($request);
    }
}
