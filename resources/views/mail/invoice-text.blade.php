Invoice {{ $invoice->number }}: {{ \App\Models\Invoice::money($invoice->total_cents, $invoice->currency) }}, due {{ $invoice->due_on->toFormattedDateString() }}. The PDF is attached.

1. Queued by {{ $run->dispatched_on }}.
2. Run by {{ $run->processed_on }}, the queue worker Cipi keeps on the server.
3. The PDF read from the app's S3 bucket, where Lambda rendered it.
4. Sent through Amazon SES, with the app's own identity.

A demo of Cipi Serverless — https://cipi.sh/guides/laravel-lambda-offload-routes
