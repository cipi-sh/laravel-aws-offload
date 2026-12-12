<?php

namespace App\Jobs;

use App\Mail\InvoiceMail;
use App\Models\Invoice;
use App\Models\JobRun;
use App\Support\InvoicePdf;
use App\Support\Runtime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class EmailInvoice implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(
        public int $jobRunId,
        public int $invoiceId,
        public string $email,
    ) {}

    public function handle(InvoicePdf $pdf): void
    {
        $run = JobRun::query()->findOrFail($this->jobRunId);
        $invoice = Invoice::query()->with('customer')->findOrFail($this->invoiceId);

        $run->update([
            'processed_on' => Runtime::where().':'.(gethostname() ?: '?'),
            'status' => 'sending',
        ]);

        // Usually Lambda rendered it already (the dashboard's PDF link): read
        // from S3. If not, the worker renders it here, off the request path.
        ['path' => $path] = $pdf->ensure($invoice);

        Mail::to($this->email)->send(new InvoiceMail($invoice, $path, $run->fresh()));

        $run->update([
            'status' => 'sent',
            'processed_at' => now(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        JobRun::query()->whereKey($this->jobRunId)->update([
            'status' => 'failed',
            'error' => Str::limit((string) $exception?->getMessage(), 500),
        ]);
    }
}
