<?php

namespace App\Http\Controllers;

use App\Jobs\EmailInvoice;
use App\Models\Invoice;
use App\Models\JobRun;
use App\Support\Runtime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * On the server. The job runs on the server's queue worker: it takes the
 * PDF Lambda left in S3 (or renders it, if it is not there yet) and sends
 * it through SES with the app's own identity.
 */
class InvoiceMailController extends Controller
{
    public function store(Request $request, Invoice $invoice): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:254'],
        ]);

        $run = JobRun::create([
            'kind' => 'invoice-mail',
            'recipient_hint' => JobRun::mask($data['email']),
            'dispatched_on' => Runtime::where().':'.Runtime::instance()['id'],
            'status' => 'queued',
        ]);

        EmailInvoice::dispatch($run->id, $invoice->id, $data['email']);

        return redirect()->route('dashboard')
            ->with('status', "Invoice {$invoice->number} queued for {$run->recipient_hint} (job #{$run->id}).");
    }
}
