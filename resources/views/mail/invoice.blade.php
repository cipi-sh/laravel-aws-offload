<!DOCTYPE html>
<html lang="en">
    <body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; color: #1c1917; line-height: 1.5;">
        <h1 style="font-size: 20px;">Invoice {{ $invoice->number }}</h1>
        <p>{{ \App\Models\Invoice::money($invoice->total_cents, $invoice->currency) }}, due {{ $invoice->due_on->toFormattedDateString() }}. The PDF is attached.</p>
        <ol>
            <li>Queued by <strong>{{ $run->dispatched_on }}</strong>.</li>
            <li>Run by <strong>{{ $run->processed_on }}</strong>, the queue worker Cipi keeps on the server.</li>
            <li>The PDF read from the app's S3 bucket, where Lambda rendered it.</li>
            <li>Sent through Amazon SES, with the app's own identity.</li>
        </ol>
        <p style="color: #78716c; font-size: 13px;">
            A demo of Cipi Serverless — <a href="https://cipi.sh/guides/laravel-lambda-offload-routes">cipi.sh/guides/laravel-lambda-offload-routes</a>
        </p>
    </body>
</html>
