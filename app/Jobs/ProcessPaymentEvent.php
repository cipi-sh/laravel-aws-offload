<?php

namespace App\Jobs;

use App\Models\Invoice;
use App\Models\WebhookEvent;
use App\Support\Runtime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Dispatched by /webhooks/payments on Lambda onto the "webhooks" queue —
 * on SQS, webhooks-cipi-billing, once aws.queues has it — and run by the
 * workers Cipi keeps on the server for that queue (workers.queues in
 * cipi.yml). A burst waits on SQS, whatever happens to the server.
 */
class ProcessPaymentEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $eventId)
    {
        $this->onQueue('webhooks');
    }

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
