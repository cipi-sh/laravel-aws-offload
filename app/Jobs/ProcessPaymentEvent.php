<?php

namespace App\Jobs;

use App\Models\Invoice;
use App\Models\WebhookEvent;
use App\Support\Runtime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Dispatched by /webhooks/payments on Lambda, run by the queue worker Cipi
 * keeps on the server (workers.queues in cipi.yml).
 */
class ProcessPaymentEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $eventId) {}

    public function handle(): void
    {
        $event = WebhookEvent::query()->findOrFail($this->eventId);

        if ($event->processed_at !== null) {
            return;
        }

        if ($event->type === 'payment.succeeded' && $event->invoice_number) {
            Invoice::query()
                ->where('number', $event->invoice_number)
                ->where('status', 'open')
                ->update(['status' => 'paid', 'paid_at' => now()]);
        }

        $event->update([
            'processed_on' => Runtime::where().':'.(gethostname() ?: '?'),
            'processed_at' => now(),
        ]);
    }
}
