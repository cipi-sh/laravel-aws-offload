<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Support\InvoicePdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Under /pdf/: on AWS Lambda (serverless.offload.routes in cipi.yml).
 *
 * The link is a signed URL made on the server: checking it here proves the
 * function has the same APP_KEY, which Cipi moved to SSM Parameter Store.
 */
class PdfController extends Controller
{
    public function invoice(Request $request, Invoice $invoice, InvoicePdf $pdf): Response
    {
        $pages = min(max((int) $request->query('annex', 0), 0), 50);

        ['path' => $path] = $pdf->ensure($invoice, fresh: $request->boolean('fresh'), annexPages: $pages);

        // A PDF can be larger than the ~6 MB an answer from Lambda may carry:
        // the browser fetches it from S3 with a signed URL instead.
        try {
            $url = Storage::temporaryUrl($path, now()->addMinutes(10));
        } catch (Throwable) {
            return response(Storage::get($path), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$invoice->number.'.pdf"',
            ]);
        }

        return redirect()->away($url);
    }
}
