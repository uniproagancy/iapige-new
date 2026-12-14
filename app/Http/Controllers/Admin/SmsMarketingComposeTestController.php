<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SmsMarketing\ComposeTest;
use App\Services\SmsMarketing\PreviewTest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class SmsMarketingComposeTestController extends Controller
{
    public function create(Request $request, ComposeTest $tests): View
    {
        return $this->page($request, $tests);
    }

    /** Forward only the unsaved authored body; this creates no attempt and sends nothing. */
    public function draft(Request $request, ComposeTest $tests): View
    {
        $this->actor($request);
        $input = $request->validate(['body' => ['nullable', 'string', 'max:'.ComposeTest::MAX_BODY]]);

        return $this->page($request, $tests, $input['body'] ?? '');
    }

    public function send(Request $request, ComposeTest $tests): RedirectResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate(['body' => ['required', 'string', 'max:'.ComposeTest::MAX_BODY],
            'test_phone' => ['required', 'string', 'max:40'], 'test_attestation' => ['required', 'accepted'],
            'request_token' => ['required', 'string', 'max:160'], 'product_url' => ['nullable', 'string', 'max:2048'],
            'product_id' => ['nullable', 'integer', 'min:1']], [
                'test_attestation.required' => __('sms_campaigns.errors.test_attestation'),
                'test_attestation.accepted' => __('sms_campaigns.errors.test_attestation'),
            ]);
        $attempt = $tests->send($actor, $request->session()->getId(), $input['request_token'], $input['body'],
            $input['test_phone'], true, $input['product_url'] ?? null, $input['product_id'] ?? null);

        return redirect()->route('admin.sms-compose-tests')->with('compose_test_state', $attempt->state)
            ->with('compose_test_masked_phone', '+9955*****'.substr($attempt->phone, -3));
    }

    public function unsubscribe(string $token, ComposeTest $tests): Response
    {
        return $this->withdrawalPage($token, $tests);
    }

    public function withdraw(string $token, ComposeTest $tests): Response
    {
        $tests->withdraw($token);

        return $this->withdrawalPage($token, $tests);
    }

    private function page(Request $request, ComposeTest $tests, string $draft = ''): View
    {
        $actor = $this->actor($request);
        abort_unless($tests->available(), 503);

        return view('admin.sms-marketing.campaigns.test', ['requestToken' => $tests->issueKey($actor, $request->session()->getId()),
            'maxBodyLength' => ComposeTest::MAX_BODY, 'testHourlyLimit' => PreviewTest::HOURLY_LIMIT,
            'draftBody' => $draft, 'testHistory' => $tests->history($actor)]);
    }

    private function withdrawalPage(string $token, ComposeTest $tests): Response
    {
        app()->setLocale('ka');
        $status = $tests->tokenStatus($token);

        return response()->view('sms-marketing.preview-unsubscribe', ['token' => $token,
            'validToken' => $status !== null, 'alreadyRevoked' => $status['alreadyRevoked'] ?? false,
            'confirmRoute' => 'sms-marketing.compose.unsubscribe.confirm'])
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private function actor(Request $request): User
    {
        $actor = User::find($request->user()?->id);
        abort_unless($actor?->isAdmin(), 403);

        return $actor;
    }
}
