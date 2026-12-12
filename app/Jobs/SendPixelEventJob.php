<?php

namespace App\Jobs;

use App\Models\Order;
use App\Models\OrderPixelData;
use App\Services\Facebook\Pixel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SendPixelEventJob implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'meta-retry-v2';

    public int $tries = 5;

    public int $timeout = 20;

    public ?int $purchaseSnapshotId = null;

    public function __construct(public string $event, public array $payload, ?int $purchaseSnapshotId = null)
    {
        $this->purchaseSnapshotId = $purchaseSnapshotId;
        $this->onQueue(self::QUEUE);
    }

    public function backoff(): array
    {
        return [30, 120, 300, 900];
    }

    public function handle(Pixel $pixel): void
    {
        // The owner explicitly chose to retain, not replay, legacy jobs.
        // A dedicated worker only consumes newly generated retries.
        if ($this->queue !== self::QUEUE) {
            $this->release(86400);

            return;
        }

        $eventId = $this->payload['event_id'] ?? null;
        $eventTime = $this->payload['event_time'] ?? null;
        $source = $this->payload['action_source'] ?? null;
        if (! is_string($eventId) || $eventId === '' || ! is_int($eventTime)
            || $eventTime > time() + 60 || $eventTime < time() - 172800
            || ($this->payload['event_name'] ?? null) !== $this->event
            || ! in_array($source, ['website', 'phone_call', 'chat', 'physical_store', 'other'], true)) {
            $this->fail(new RuntimeException('Meta retry has invalid or expired original event identity.'));

            return;
        }

        if (! $this->purchaseSnapshotId) {
            if ($this->event === 'Purchase') {
                $this->fail(new RuntimeException('Purchase retry has no saved order snapshot.'));

                return;
            }

            if (! $pixel->deliver($this->event, $this->payload)) {
                throw new RuntimeException('Meta event delivery failed; retry with the same event identity.');
            }

            return;
        }

        DB::transaction(function () use ($pixel, $eventId, $eventTime) {
            $snapshot = OrderPixelData::whereKey($this->purchaseSnapshotId)->lockForUpdate()->first();
            if ($snapshot?->alreadySent()) {
                return;
            }

            $order = $snapshot?->order;
            if ($this->event !== 'Purchase' || ! $snapshot || ! $order || ! $order->is_paid || ! $order->paid_at
                || $order->status === Order::CANCELLED || ! $snapshot->occurred_at
                || $snapshot->event_id !== $eventId || $snapshot->occurred_at->getTimestamp() !== $eventTime
                || $snapshot->custom_data != ($this->payload['custom_data'] ?? null)) {
                $this->fail(new RuntimeException('Purchase retry no longer matches a real paid order.'));

                return;
            }

            if (! $pixel->deliver($this->event, $this->payload)) {
                throw new RuntimeException('Meta purchase delivery failed; retry with the same event identity.');
            }

            $snapshot->markSent();
        });
    }
}
