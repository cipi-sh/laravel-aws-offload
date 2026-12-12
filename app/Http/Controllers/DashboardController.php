<?php

namespace App\Http\Controllers;

use App\Models\Export;
use App\Models\Invoice;
use App\Models\JobRun;
use App\Models\PdfRender;
use App\Models\WebhookEvent;
use App\Support\Backends;
use App\Support\Runtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

/**
 * On the server, under nginx and PHP-FPM, as always: offload mode leaves
 * every route that is not under a Lambda prefix where it was.
 */
class DashboardController extends Controller
{
    public function index(): View
    {
        $invoices = Invoice::query()->with('customer')->latest('id')->limit(15)->get();

        // Relative signed URLs: the signature covers path and query, and is
        // checked on Lambda with the APP_KEY Cipi put in SSM.
        $links = $invoices->mapWithKeys(fn (Invoice $invoice) => [$invoice->id => [
            'pdf' => URL::temporarySignedRoute('pdf.invoice', now()->addHour(), ['invoice' => $invoice->id], absolute: false),
            'heavy' => URL::temporarySignedRoute('pdf.invoice', now()->addHour(), ['invoice' => $invoice->id, 'annex' => 30, 'fresh' => 1], absolute: false),
        ]]);

        return view('dashboard', [
            'runtime' => Runtime::describe(),
            'backends' => Backends::describe(),
            'invoices' => $invoices,
            'links' => $links,
            'exportUrl' => URL::temporarySignedRoute('exports.invoices', now()->addHour(), absolute: false),
            'heavyUrl' => URL::temporarySignedRoute('exports.heavy', now()->addHour(), ['seconds' => 40], absolute: false),
            'renders' => PdfRender::query()->with('invoice')->latest('id')->limit(10)->get(),
            'rendersByRuntime' => PdfRender::query()
                ->select('runtime', DB::raw('count(*) as total'), DB::raw('avg(duration_ms) as avg_ms'))
                ->groupBy('runtime')
                ->get()
                ->keyBy('runtime'),
            'exports' => Export::query()->latest('id')->limit(6)->get(),
            'webhooks' => [
                'received' => WebhookEvent::query()->count(),
                'processed' => WebhookEvent::query()->whereNotNull('processed_at')->count(),
                'onLambda' => WebhookEvent::query()->where('received_on', 'like', 'lambda:%')->count(),
                'instances' => WebhookEvent::query()->where('received_on', 'like', 'lambda:%')->distinct()->count('received_on'),
                'latest' => WebhookEvent::query()->latest('id')->limit(6)->get(),
            ],
            'paid' => Invoice::query()->where('status', 'paid')->count(),
            'open' => Invoice::query()->where('status', 'open')->count(),
            'jobRuns' => JobRun::query()->latest('id')->limit(5)->get(),
            'scheduler' => Cache::get('demo:scheduler'),
            'stores' => [
                'Sessions' => config('session.driver'),
                'Cache' => config('cache.default'),
                'Queue' => config('queue.default'),
                'Files' => config('filesystems.default'),
                'Mail' => config('mail.default'),
                'Database' => config('database.default'),
            ],
        ]);
    }

    /**
     * /runtime answers from the server, /pdf/runtime from Lambda: where the
     * request ran, and where the state it reaches lives.
     */
    public function runtime(): JsonResponse
    {
        return response()->json(Runtime::describe() + ['state' => Backends::describe()]);
    }
}
