<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SmsMarketingConsent;
use App\Models\SmsMarketingOwnerTestConsent;
use App\Models\SmsMarketingTestSend;
use App\Models\User;
use App\Services\SmsMarketing\OwnerReconsent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class SmsMarketingConsentIndexController extends Controller
{
    public function index(Request $request): Response
    {
        $actor = $request->user() ? User::find($request->user()->getAuthIdentifier()) : null;
        abort_unless($actor?->isAdmin(), 403);

        $input = $request->validate([
            'phone' => ['nullable', 'string', 'max:32', 'regex:/\A[+0-9()\s.\-]*\z/u'],
            'status' => ['nullable', Rule::in(['all', 'active', 'withdrawn'])],
        ]);
        $phone = trim($input['phone'] ?? '');
        $status = $input['status'] ?? 'all';
        $installed = class_exists(SmsMarketingConsent::class) && Schema::hasTable(SmsMarketingConsent::TABLE);
        $counts = ['total' => 0, 'active' => 0, 'withdrawn' => 0];
        $consents = null;
        if ($installed) {
            $summary = SmsMarketingConsent::query()->selectRaw('COUNT(*) AS total,
                SUM(CASE WHEN is_subscribed = 1 THEN 1 ELSE 0 END) AS active,
                SUM(CASE WHEN is_subscribed = 0 THEN 1 ELSE 0 END) AS withdrawn')->first();
            foreach (array_keys($counts) as $key) {
                $counts[$key] = (int) ($summary->{$key} ?? 0);
            }
            $query = SmsMarketingConsent::query()->select([
                'id', 'phone', 'is_subscribed', 'consented_at', 'withdrawn_at', 'source', 'text_version', 'revision',
            ]);
            if ($phone !== '') {
                $digits = preg_replace('/\D/', '', $phone);
                $digits === '' ? $query->whereRaw('1 = 0') : $query->where('phone', 'like', '%'.$digits.'%');
            }
            if ($status !== 'all') {
                $query->where('is_subscribed', $status === 'active');
            }
            $consents = $query->orderByDesc('consented_at')->orderByDesc('id')->paginate(25)->withQueryString();
        }

        // Owner-test proofs live in a different table and never enter the audience counts.
        $ownerTests = null;
        $testSends = collect();
        if (class_exists(SmsMarketingOwnerTestConsent::class)
            && Schema::hasTable((new SmsMarketingOwnerTestConsent)->getTable())) {
            $ownerTests = SmsMarketingOwnerTestConsent::query()->select([
                'id', 'phone', 'is_active', 'consented_at', 'withdrawn_at', 'source', 'text_version',
            ])->orderByDesc('consented_at')->orderByDesc('id')->paginate(10, ['*'], 'test_page')->withQueryString();
            if ($ownerTests->isNotEmpty() && class_exists(SmsMarketingTestSend::class)
                && Schema::hasTable((new SmsMarketingTestSend)->getTable())) {
                $testSends = SmsMarketingTestSend::query()->where('consent_kind', 'owner_test')
                    ->whereIn('consent_id', $ownerTests->pluck('id'))->orderByDesc('id')
                    ->get(['consent_id', 'state', 'reserved_at', 'finished_at'])
                    ->unique('consent_id')->keyBy('consent_id');
            }
        }

        return response()->view('admin.sms-marketing.index', [
            'installed' => $installed, 'counts' => $counts, 'consents' => $consents,
            'phone' => $phone, 'status' => $status, 'ownerTests' => $ownerTests, 'testSends' => $testSends,
            'ownerRenewalConsentId' => app(OwnerReconsent::class)->renewableConsentId($actor),
            'sources' => [
                'checkout' => __('sms_marketing_admin.sources.checkout'),
                'quick_order' => __('sms_marketing_admin.sources.quick_order'),
                'sales_chat' => __('sms_marketing_admin.sources.sales_chat'),
                'owner_test' => __('sms_marketing_admin.sources.owner_test'),
                'owner_self_renewal' => __('sms_marketing_admin.sources.owner_self_renewal'),
            ],
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function ownerRenewal(Request $request, int $id, OwnerReconsent $renewal): RedirectResponse
    {
        $actor = $request->user() ? User::find($request->user()->getAuthIdentifier()) : null;
        abort_unless($actor?->isAdmin(), 403);
        $input = $request->validate(['confirm_own_consent' => ['required', 'accepted'], 'revision' => ['required', 'integer', 'min:1']], [
            'confirm_own_consent.required' => __('sms_marketing_admin.owner_renewal.errors.required'),
            'confirm_own_consent.accepted' => __('sms_marketing_admin.owner_renewal.errors.required'),
        ]);
        $renewal->renew($id, $actor, (int) $input['revision'], true);

        return redirect()->route('admin.sms-consents')->with('owner_renewal_saved', true);
    }
}
