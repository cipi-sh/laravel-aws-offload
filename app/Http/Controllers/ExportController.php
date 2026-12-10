<?php

namespace App\Http\Controllers;

use App\Models\Export;
use App\Models\Invoice;
use App\Support\Runtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Under /exports/: on AWS Lambda (serverless.offload.routes in cipi.yml),
 * with up to serverless.web.timeout seconds (120 here, 900 at most).
 */
class ExportController extends Controller
{
    /**
     * Every invoice as CSV, written to S3, then a signed link to it.
     */
    public function invoices(): Response
    {
        $start = hrtime(true);
        $disk = (string) config('filesystems.default');
        $path = 'exports/invoices-'.now()->format('Ymd-His').'-'.Runtime::instance()['id'].'.csv';

        $csv = fopen('php://temp', 'w+');
        fputcsv($csv, ['number', 'customer', 'country', 'issued_on', 'due_on', 'currency', 'total', 'status', 'paid_at'], ',', '"', '');
        $rows = 0;

        Invoice::query()->with('customer')->lazyById(500)->each(function (Invoice $invoice) use ($csv, &$rows): void {
            fputcsv($csv, [
                $invoice->number,
                $invoice->customer?->name,
                $invoice->customer?->country,
                $invoice->issued_on->toDateString(),
                $invoice->due_on->toDateString(),
                $invoice->currency,
                number_format($invoice->total_cents / 100, 2, '.', ''),
                $invoice->status,
                $invoice->paid_at?->toIso8601String(),
            ], ',', '"', '');
            $rows++;
        });

        rewind($csv);
        $contents = (string) stream_get_contents($csv);
        fclose($csv);
        $bytes = strlen($contents);

        if (! Storage::disk($disk)->put($path, $contents)) {
            throw new RuntimeException("The export could not be written to the '{$disk}' disk. On Lambda it must be s3: sudo cipi aws storage <app> on.");
        }

        Export::create([
            'kind' => 'invoices.csv',
            'runtime' => Runtime::where(),
            'instance' => Runtime::instance()['id'],
            'rows' => $rows,
            'duration_ms' => (int) round((hrtime(true) - $start) / 1_000_000),
            'bytes' => $bytes,
            'disk' => $disk,
            'path' => $path,
        ]);

        try {
            return redirect()->away(Storage::disk($disk)->temporaryUrl($path, now()->addMinutes(10)));
        } catch (Throwable) {
            return response(Storage::disk($disk)->get($path), 200, ['Content-Type' => 'text/csv; charset=utf-8']);
        }
    }

    /**
     * Burns CPU for ?seconds=N: a report that takes longer than API
     * Gateway's 28 seconds, which offload mode runs up to its timeout.
     */
    public function heavy(Request $request): JsonResponse
    {
        $seconds = min(max((int) $request->query('seconds', 10), 1), (int) config('demo.heavy_max_seconds'));
        $start = hrtime(true);
        $deadline = microtime(true) + $seconds;
        $hash = random_bytes(32);
        $iterations = 0;

        while (microtime(true) < $deadline) {
            for ($i = 0; $i < 10_000; $i++) {
                $hash = hash('sha256', $hash, true);
            }
            $iterations += 10_000;
        }

        $durationMs = (int) round((hrtime(true) - $start) / 1_000_000);

        Export::create([
            'kind' => 'heavy',
            'runtime' => Runtime::where(),
            'instance' => Runtime::instance()['id'],
            'rows' => 0,
            'duration_ms' => $durationMs,
        ]);

        return response()->json([
            'seconds' => $seconds,
            'duration_ms' => $durationMs,
            'sha256_rounds' => $iterations,
            'runtime' => Runtime::describe(),
        ]);
    }
}
