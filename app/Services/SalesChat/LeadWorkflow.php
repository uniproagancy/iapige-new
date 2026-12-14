<?php

namespace App\Services\SalesChat;

use App\Models\CallbackRequest;
use App\Models\SalesChatConversation;
use App\Models\SalesChatLeadEvent;
use App\Models\SalesChatLeadWork;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Working outcomes for inquiries, without manufacturing customer orders. */
class LeadWorkflow
{
    public const STATUSES = ['new', 'viewed', 'noanswer', 'calllater', 'selecting', 'link_sent',
        'installment_submitted', 'awaiting_transfer', 'cancelled', 'closed'];

    public const OUTCOMES = ['noanswer', 'calllater', 'selecting', 'link_sent',
        'installment_submitted', 'awaiting_transfer', 'cancelled'];

    public function available(): bool
    {
        foreach (['callback_requests', 'sales_chat_conversations', SalesChatLeadWork::TABLE, SalesChatLeadEvent::TABLE] as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    public function canAccess(User $actor): bool
    {
        return $this->available() && User::find($actor->getKey())?->isStaff() === true;
    }

    /** Private common-queue projection. All amounts remain inquiry metadata, not sales. */
    public function query(User $actor, ?string $status = null): Builder
    {
        $this->staff($actor);
        $this->installed();
        if ($status !== null && $status !== 'all' && ! in_array($status, self::STATUSES, true)) {
            $this->invalid('outcome', 'invalid_status');
        }
        $legacy = "CASE WHEN callback_requests.status = 'called' THEN 'viewed' WHEN callback_requests.status = 'new' THEN 'new' ELSE 'closed' END";
        $openedOnly = "(chat_work.status = 'new' AND chat_work.outcome_at IS NULL AND chat_work.requeued_from IS NULL)";
        $effective = "CASE WHEN callback_requests.status = 'closed' THEN 'closed' WHEN ".$openedOnly." THEN ".$legacy." ELSE COALESCE(chat_work.status, ".$legacy.") END";
        $canMarkCalled = "(callback_requests.status = 'new' AND (chat_work.id IS NULL OR ".$openedOnly."))";
        $passiveOpener = "COALESCE(NULLIF(chat_opener.role, ''), CASE WHEN chat_opener.is_admin = 1 THEN ? ELSE ? END) = ?";

        return CallbackRequest::query()
            ->join('sales_chat_conversations as chat_conversation', function ($join): void {
                $join->on('chat_conversation.callback_request_id', '=', 'callback_requests.id')->whereNotNull('chat_conversation.contact_consent_at');
            })
            ->leftJoin(SalesChatLeadWork::TABLE.' as chat_work', 'chat_work.callback_request_id', '=', 'callback_requests.id')
            ->leftJoin('users as chat_operator', 'chat_operator.id', '=', DB::raw('COALESCE(chat_work.updated_by, callback_requests.handled_by)'))
            ->leftJoin('users as chat_opener', 'chat_opener.id', '=', 'chat_work.opened_by')
            ->where('callback_requests.page', 'sales-chat')->whereNull('callback_requests.order_id')
            ->select('callback_requests.*', 'chat_conversation.id as conversation_id', 'chat_conversation.assigned_to as conversation_assigned_to',
                'chat_work.followup_at as workflow_due_at',
                'chat_operator.name as workflow_operator_name',
                'chat_work.requeued_from as workflow_requeued_from')
            ->selectRaw('CASE WHEN '.$passiveOpener.' THEN NULL ELSE chat_work.opened_by END AS workflow_opened_by', [User::ADMIN, User::CUSTOMER, User::ADMIN])
            ->selectRaw('CASE WHEN '.$passiveOpener.' THEN NULL ELSE chat_work.opened_at END AS workflow_opened_at', [User::ADMIN, User::CUSTOMER, User::ADMIN])
            ->selectRaw('CASE WHEN '.$passiveOpener.' THEN NULL ELSE chat_opener.name END AS workflow_opened_by_name', [User::ADMIN, User::CUSTOMER, User::ADMIN])
            ->selectRaw($effective.' AS workflow_status')
            ->selectRaw('CASE WHEN '.$canMarkCalled.' THEN 1 ELSE 0 END AS workflow_can_mark_called')
            ->selectRaw('COALESCE(chat_work.version, 0) AS workflow_version')
            ->selectRaw('COALESCE(chat_work.updated_by, callback_requests.handled_by) AS workflow_updated_by')
            ->selectRaw('COALESCE(chat_work.outcome_at, callback_requests.handled_at) AS workflow_updated_at')
            ->selectRaw('COALESCE(chat_work.queue_at, callback_requests.created_at) AS workflow_queue_at')
            ->when($status !== null && $status !== 'all', fn (Builder $query) => $query->whereRaw($effective.' = ?', [$status]))
            ->orderByDesc('workflow_queue_at')->orderByDesc('callback_requests.id');
    }

    /** Only explicitly scheduled chat follow-ups join the common Orders lead queue. */
    public function commonQueue(User $actor, ?string $status = null): Builder
    {
        $operators = User::withRole(User::OPERATOR)->select('id');
        $queueStatus = "CASE WHEN chat_work.status = 'new' AND chat_work.opened_at IS NOT NULL AND chat_work.opened_by IN (".$operators->toSql().") THEN 'viewed' ELSE chat_work.status END";

        return $this->query($actor, in_array($status, ['new', 'viewed'], true) ? null : $status)
            ->selectRaw($queueStatus.' AS workflow_queue_status', $operators->getBindings())
            ->when(in_array($status, ['new', 'viewed'], true), fn (Builder $query) => $query
                ->whereRaw($queueStatus.' = ?', [...$operators->getBindings(), $status]))
            ->whereIn('callback_requests.status', [CallbackRequest::NEW, CallbackRequest::CALLED])
            ->where(function (Builder $followups): void {
                $followups->whereIn('chat_work.status', ['noanswer', 'calllater'])
                    ->orWhere(fn (Builder $requeued) => $requeued->where('chat_work.status', 'new')
                        ->whereIn('chat_work.requeued_from', ['noanswer', 'calllater']));
            });
    }

    public function details(int $id, User $actor): array
    {
        $this->staff($actor);
        $this->installed();
        $conversation = SalesChatConversation::query()->where('callback_request_id', $id)->whereNotNull('contact_consent_at')->firstOrFail();
        $lead = CallbackRequest::query()->whereKey($id)->where('page', 'sales-chat')->with('handler:id,name')->firstOrFail();
        $state = SalesChatLeadWork::query()->where('callback_request_id', $id)->with(['updater:id,name', 'opener:id,name,role,is_admin'])->first();
        $opener = $state?->opener;
        if ($opener?->isAdmin()) {
            $opener = null;
        }

        return ['lead' => $lead, 'conversation' => $conversation, 'state' => $state,
            'status' => $this->status($lead, $state), 'due_at' => $state?->followup_at,
            'can_mark_called' => $this->canMarkCalled($lead, $state),
            'version' => (int) $state?->version, 'updated_by' => $state?->updater ?? $lead->handler,
            'updated_at' => $state?->outcome_at ?? $lead->handled_at,
            'opened_by' => $opener, 'opened_at' => $opener ? $state?->opened_at : null,
            'queue_at' => $state?->queue_at ?? $lead->created_at,
            'history' => SalesChatLeadEvent::query()->where('callback_request_id', $id)->with('user:id,name')->latest('id')->limit(100)->get(),
            'converted' => $lead->order_id !== null, 'order_id' => $lead->order_id];
    }

    /** Opening a conversation alone does not replace the original callback lifecycle. */
    public function canMarkCalled(CallbackRequest $lead, ?SalesChatLeadWork $state = null): bool
    {
        return $lead->status === CallbackRequest::NEW && $lead->order_id === null
            && ($state === null || ($state->status === 'new' && $state->outcome_at === null && $state->requeued_from === null));
    }

    public function record(int $id, User $actor, string $status, ?string $note = null, ?CarbonInterface $dueAt = null, ?int $expectedVersion = null): SalesChatLeadWork
    {
        $actor = $this->staff($actor);
        $this->installed();
        if ($status === 'completed') {
            $this->invalid('outcome', 'create_order_first');
        }
        if (! in_array($status, self::OUTCOMES, true)) {
            $this->invalid('outcome', 'invalid_status');
        }
        $note = trim((string) $note) ?: null;
        Validator::make(['note' => $note], ['note' => ['nullable', 'string', 'max:2000']])->validate();
        if ($status === 'cancelled' && $note === null) {
            $this->invalid('note', 'cancel_note_required');
        }

        return DB::transaction(function () use ($id, $actor, $status, $note, $dueAt, $expectedVersion): SalesChatLeadWork {
            [$lead] = $this->lockedLead($id);
            $this->unconverted($lead);
            $state = $this->lockedState($lead);
            $previous = $this->status($lead, $state);
            if (in_array($previous, ['closed', 'cancelled'], true)) {
                $this->invalid('outcome', 'closed');
            }
            if ($expectedVersion !== null && $expectedVersion !== (int) $state->version) {
                $this->invalid('outcome', 'changed');
            }
            $now = CarbonImmutable::now(config('app.timezone', 'UTC'));
            $deadline = match ($status) {
                'noanswer' => $now->addHour(),
                'calllater' => $dueAt === null ? null : CarbonImmutable::instance($dueAt)->setTimezone($now->getTimezone()),
                default => null,
            };
            if ($status === 'calllater' && ($deadline === null || $deadline->lte($now))) {
                $this->invalid('followupAt', 'followup_required');
            }
            $state->fill(['status' => $status, 'followup_at' => $deadline, 'requeued_from' => null,
                'opened_by' => null, 'opened_at' => null, 'updated_by' => $actor->id, 'outcome_at' => $now,
                'cycle' => (int) $state->cycle + 1, 'version' => (int) $state->version + 1])->save();
            $this->event($state, $actor->id, 'outcome', $previous, $status, $note, $deadline);

            return $state->fresh();
        }, 3);
    }

    public function markOpened(int $id, User $actor): SalesChatLeadWork
    {
        $actor = $this->staff($actor);
        $this->installed();

        return DB::transaction(function () use ($id, $actor): SalesChatLeadWork {
            [$lead] = $this->lockedLead($id);
            $state = $this->lockedState($lead);
            if ($actor->isAdmin() || $lead->order_id !== null) {
                return $state;
            }
            // An old administrative preview must not claim the operator's opening.
            $openedByAdmin = $state->opened_at !== null && $state->opened_by !== null
                && User::find($state->opened_by)?->isAdmin();
            if (in_array($this->status($lead, $state), ['closed', 'cancelled'], true)
                || ($state->opened_at !== null && ! $openedByAdmin)) {
                return $state;
            }
            $state->fill(['opened_by' => $actor->id, 'opened_at' => now(), 'version' => (int) $state->version + 1])->save();
            $this->event($state, $actor->id, 'opened', $state->status, $state->status, __('chat_lead_work.events.opened'));

            return $state->fresh();
        }, 3);
    }

    /** Requeue the same inquiry; never create, complete or modify an Order. */
    public function requeueDue(): int
    {
        if (! $this->available()) {
            return 0;
        }
        $now = CarbonImmutable::now(config('app.timezone', 'UTC'));
        $count = 0;
        $candidates = SalesChatLeadWork::query()->whereIn('status', ['noanswer', 'calllater'])
            ->whereNotNull('followup_at')->where('followup_at', '<=', $now)
            ->whereHas('lead', fn (Builder $lead) => $lead->where('page', 'sales-chat')->whereNull('order_id')->whereIn('status', ['new', 'called']))
            ->whereExists(function ($conversation): void {
                $conversation->selectRaw('1')->from('sales_chat_conversations')
                    ->whereColumn('sales_chat_conversations.callback_request_id', SalesChatLeadWork::TABLE.'.callback_request_id')
                    ->whereNotNull('sales_chat_conversations.contact_consent_at');
            })
            ->select(['id', 'callback_request_id']);
        foreach ($candidates->lazyById(100) as $candidate) {
            try {
                $done = DB::transaction(function () use ($candidate, $now): bool {
                    [$lead] = $this->lockedLead((int) $candidate->callback_request_id);
                    if ($lead->order_id !== null || ! in_array($lead->status, [CallbackRequest::NEW, CallbackRequest::CALLED], true)) {
                        return false;
                    }
                    $state = $this->lockedState($lead);
                    if (! in_array($state->status, ['noanswer', 'calllater'], true) || $state->followup_at === null || $state->followup_at->gt($now)) {
                        return false;
                    }
                    $previous = $state->status;
                    $state->fill(['status' => 'new', 'followup_at' => null, 'queue_at' => $now, 'requeued_from' => $previous,
                        'opened_by' => null, 'opened_at' => null, 'cycle' => (int) $state->cycle + 1,
                        'version' => (int) $state->version + 1])->save();
                    $this->event($state, null, 'requeued', $previous, 'new', __('chat_lead_work.events.requeued', [], 'ka'));

                    return true;
                }, 3);
            } catch (ModelNotFoundException) {
                // Conversion/deletion/withdrawn contact consent can race a scheduled read.
                $done = false;
            }
            $count += (int) $done;
        }

        return $count;
    }

    private function lockedLead(int $id): array
    {
        // Match the existing real-order conversion's lock order: conversation, then inquiry.
        $conversation = SalesChatConversation::query()->where('callback_request_id', $id)
            ->whereNotNull('contact_consent_at')->lockForUpdate()->firstOrFail();
        $lead = CallbackRequest::query()->whereKey($id)->where('page', 'sales-chat')->lockForUpdate()->firstOrFail();

        return [$lead, $conversation];
    }

    private function lockedState(CallbackRequest $lead): SalesChatLeadWork
    {
        return SalesChatLeadWork::query()->where('callback_request_id', $lead->id)->lockForUpdate()->first()
            ?? new SalesChatLeadWork(['callback_request_id' => $lead->id, 'status' => $this->status($lead, null),
                'queue_at' => $lead->created_at, 'cycle' => 0, 'version' => 0]);
    }

    private function status(CallbackRequest $lead, ?SalesChatLeadWork $state): string
    {
        if ($lead->status === CallbackRequest::CLOSED) {
            return 'closed';
        }

        $openedOnly = $state?->status === 'new' && $state->outcome_at === null && $state->requeued_from === null;

        return ($openedOnly ? null : $state?->status) ?? match ($lead->status) {
            CallbackRequest::NEW => 'new', CallbackRequest::CALLED => 'viewed', default => 'closed',
        };
    }

    private function event(SalesChatLeadWork $state, ?int $actor, string $type, ?string $from, string $to, ?string $note, ?CarbonInterface $dueAt = null): void
    {
        SalesChatLeadEvent::create(['callback_request_id' => $state->callback_request_id, 'work_state_id' => $state->id,
            'user_id' => $actor, 'type' => $type, 'from' => $from, 'to' => $to, 'cycle' => $state->cycle,
            'due_at' => $dueAt, 'note' => $note, 'created_at' => now()]);
    }

    private function unconverted(CallbackRequest $lead): void
    {
        if ($lead->order_id !== null) {
            $this->invalid('lead', 'converted');
        }
    }

    private function staff(User $actor): User
    {
        $fresh = User::find($actor->getKey());
        if (! $fresh?->isStaff()) {
            throw new AuthorizationException;
        }

        return $fresh;
    }

    private function installed(): void
    {
        if (! $this->available()) {
            $this->invalid('lead', 'unavailable');
        }
    }

    private function invalid(string $field, string $key): never
    {
        throw ValidationException::withMessages([$field => __('chat_lead_work.'.$key)]);
    }
}
