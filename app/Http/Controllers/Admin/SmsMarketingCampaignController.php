<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\SmsMarketingCampaign;
use App\Models\User;
use App\Services\SmsMarketing\ManualCampaign;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SmsMarketingCampaignController extends Controller
{
    public function index(Request $request, ManualCampaign $campaigns): View
    {
        $this->actor($request);
        abort_unless($campaigns->available(), 503);
        $rows = SmsMarketingCampaign::query()->withCount('deliveries');
        foreach (['accepted', 'rejected', 'unknown', 'skipped'] as $state) {
            $rows->withCount(['deliveries as '.$state.'_count' => fn ($query) => $query->where('state', $state)]);
        }

        return view('admin.sms-marketing.campaigns.index', ['campaigns' => $rows->latest('id')->paginate(20)] + $this->limits());
    }

    public function create(Request $request, ManualCampaign $campaigns): View
    {
        $actor = $this->actor($request);
        $input = $request->validate(['statuses' => ['sometimes', 'array'], 'statuses.*' => ['string', Rule::in(Order::STATUSES)]] + $this->dateRules());
        $statuses = $input['statuses'] ?? [];
        $filters = $this->dateInput($input);

        return view('admin.sms-marketing.campaigns.create', $campaigns->audienceData($actor, $statuses, max(1, (int) $request->query('page', 1)), $filters)
            + ['selectedStatuses' => $statuses, 'statuses' => Order::labels(), 'from' => $filters['from'],
                'to' => $filters['to'], 'dateBasis' => $filters['date_basis']] + $this->limits());
    }

    public function preview(Request $request, ManualCampaign $campaigns): RedirectResponse
    {
        $actor = $this->actor($request);
        $all = $request->boolean('select_all');
        $rules = ['body' => ['required', 'string', 'max:'.ManualCampaign::MAX_BODY],
            'select_all' => ['sometimes', 'boolean'],
            'statuses' => ['sometimes', 'array'], 'statuses.*' => ['string', Rule::in(Order::STATUSES)]] + $this->dateRules();
        if (! $all) {
            $rules += ['consent_ids' => ['required', 'array', 'min:1', 'max:'.ManualCampaign::MANUAL_SELECTION_LIMIT],
                'consent_ids.*' => ['required', 'integer', 'min:1', 'distinct']];
        }
        $input = $request->validate($rules);
        $preview = $campaigns->preview($actor, $input['body'], $all ? [] : $input['consent_ids'], $input['statuses'] ?? [], $all, $this->dateInput($input));
        $request->session()->put('sms_campaign_preview.'.$preview['campaign']->id, $preview['confirmation_token']);

        return redirect()->route('admin.sms-campaigns.show', ['campaign' => $preview['campaign']->id]);
    }

    public function show(Request $request, int $campaign, ManualCampaign $campaigns): View
    {
        $actor = $this->actor($request);
        $data = $campaigns->details($campaign, $actor);
        $token = $request->session()->get('sms_campaign_preview.'.$campaign);
        $data['confirmationToken'] = $data['canConfirm'] && is_string($token) ? $token : null;
        $data['canConfirm'] = $data['canConfirm'] && $data['confirmationToken'] !== null;

        return view('admin.sms-marketing.campaigns.show', $data + ['statuses' => Order::labels()] + $this->limits());
    }

    public function confirm(Request $request, int $campaign, ManualCampaign $campaigns): JsonResponse|RedirectResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate([
            'confirmation_token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/D'],
            'confirm_send' => ['required', 'accepted'],
        ], ['confirm_send.required' => __('sms_campaigns.errors.confirmation'), 'confirm_send.accepted' => __('sms_campaigns.errors.confirmation')]);
        $campaigns->confirm($campaign, $actor, $input['confirmation_token']);
        $request->session()->forget('sms_campaign_preview.'.$campaign);

        return $request->expectsJson() ? response()->json($campaigns->progress($campaign, $actor))
            : redirect()->route('admin.sms-campaigns.show', ['campaign' => $campaign]);
    }

    public function process(Request $request, int $campaign, ManualCampaign $campaigns): JsonResponse|RedirectResponse
    {
        $actor = $this->actor($request);
        $progress = $campaigns->process($campaign, $actor);

        return $request->expectsJson() ? response()->json($progress)
            : redirect()->route('admin.sms-campaigns.show', ['campaign' => $campaign]);
    }

    public function test(Request $request, int $campaign, ManualCampaign $campaigns): RedirectResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate(['test_phone' => ['required', 'string', 'max:40'],
            'test_attestation' => ['required', 'accepted'], 'sample_delivery_id' => ['nullable', 'integer', 'min:1']], [
                'test_attestation.required' => __('sms_campaigns.errors.test_attestation'),
                'test_attestation.accepted' => __('sms_campaigns.errors.test_attestation'),
            ]);
        $test = $campaigns->testPreview($campaign, $actor, $input['test_phone'], true, $input['sample_delivery_id'] ?? null);

        return redirect()->route('admin.sms-campaigns.show', ['campaign' => $campaign])->with('preview_test_state', $test->state);
    }

    private function dateRules(): array
    {
        return ['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'date_basis' => ['sometimes', 'required', Rule::in(['order', 'consent'])]];
    }

    private function dateInput(array $input): array
    {
        return ['from' => $input['from'] ?? null, 'to' => $input['to'] ?? null, 'date_basis' => $input['date_basis'] ?? 'order'];
    }

    private function actor(Request $request): User
    {
        $actor = User::find($request->user()?->id);
        abort_unless($actor?->isAdmin(), 403);

        return $actor;
    }

    private function limits(): array
    {
        return ['maxRecipients' => null, 'manualSelectionLimit' => ManualCampaign::MANUAL_SELECTION_LIMIT,
            'processDelayMs' => ManualCampaign::PROCESS_DELAY_MS, 'maxBodyLength' => ManualCampaign::MAX_BODY,
            'cooldownHours' => ManualCampaign::COOLDOWN_HOURS, 'previewMinutes' => ManualCampaign::PREVIEW_MINUTES,
            'sendWindowMinutes' => ManualCampaign::SEND_WINDOW_MINUTES];
    }
}
