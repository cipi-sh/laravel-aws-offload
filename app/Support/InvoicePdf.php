<?php

namespace App\Support;

use App\Models\Invoice;
use App\Models\PdfRender;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Renders an invoice with Dompdf and keeps it on the default disk.
 *
 * Under /pdf/ this runs on AWS Lambda: CPU and memory of a function
 * instance of its own, not the server's PHP-FPM pool. The file must go to
 * S3, the only place both the function and the server can read it later.
 */
class InvoicePdf
{
    /**
     * The path of the invoice's PDF, rendered now if it is not there yet (or
     * if $fresh). $annexPages adds pages of usage lines: a heavier render.
     *
     * @return array{path: string, render: PdfRender|null}
     */
    public function ensure(Invoice $invoice, bool $fresh = false, int $annexPages = 0): array
    {
        $disk = (string) config('filesystems.default');
        $path = $annexPages > 0
            ? 'invoices/'.$invoice->number.'-annex-'.$annexPages.'.pdf'
            : $invoice->pdfPath();

        if (! $fresh && Storage::disk($disk)->exists($path)) {
            return ['path' => $path, 'render' => null];
        }

        // Dompdf keeps its font cache under storage/: on Lambda that is
        // /tmp/storage (Bref's bridge), which starts empty on each instance.
        if (! is_dir(storage_path('fonts'))) {
            @mkdir(storage_path('fonts'), 0755, true);
        }

        $runtime = Runtime::describe();
        $start = hrtime(true);

        $bytes = Pdf::loadView('pdf.invoice', [
            'invoice' => $invoice->loadMissing('customer'),
            'runtime' => $runtime,
            'annex' => $this->annex($invoice, $annexPages),
        ])->setPaper('a4')->output();

        $durationMs = (int) round((hrtime(true) - $start) / 1_000_000);

        if (! Storage::disk($disk)->put($path, $bytes)) {
            throw new RuntimeException("The PDF could not be written to the '{$disk}' disk. On Lambda it must be s3: sudo cipi aws storage <app> on.");
        }

        $render = PdfRender::create([
            'invoice_id' => $invoice->id,
            'runtime' => $runtime['where'],
            'instance' => (string) $runtime['instance'],
            'cold_start' => (bool) $runtime['cold_start'],
            'function_version' => $runtime['version'] ?? null,
            'memory_mb' => isset($runtime['memory_mb']) ? (int) $runtime['memory_mb'] : null,
            'duration_ms' => $durationMs,
            'peak_memory_kb' => (int) round(memory_get_peak_usage(true) / 1024),
            'bytes' => strlen($bytes),
            'disk' => $disk,
            'path' => $path,
        ]);

        return ['path' => $path, 'render' => $render];
    }

    /**
     * Synthetic usage lines, about 40 per page.
     *
     * @return list<array{day: string, item: string, quantity: int, cents: int}>
     */
    private function annex(Invoice $invoice, int $pages): array
    {
        $items = ['API requests', 'Storage GB-day', 'Build minutes', 'Bandwidth GB', 'Seats'];
        $lines = [];

        for ($i = 0; $i < $pages * 40; $i++) {
            $lines[] = [
                'day' => $invoice->issued_on->copy()->subDays(30 - ($i % 30))->toDateString(),
                'item' => $items[$i % count($items)],
                'quantity' => (($i * 7919) % 97) + 1,
                'cents' => (($i * 104729) % 900) + 100,
            ];
        }

        return $lines;
    }
}
