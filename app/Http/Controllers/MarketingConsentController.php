<?php

namespace App\Http\Controllers;

use App\Services\Marketing\Attribution;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class MarketingConsentController
{
    public function __invoke(Request $request, Attribution $attribution): Response
    {
        abort_unless(config('marketing.enabled'),404);
        // Default web stack supplies CSRF protection. Consent cookie is independently checked.
        $attribution->observe($request, $request->only(['utm_source','utm_medium','utm_id','utm_content','utm_term']));
        return response()->noContent();
    }
}
