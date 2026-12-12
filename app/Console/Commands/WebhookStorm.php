<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fires a burst of signed payment notifications at /webhooks/payments, the
 * way a provider does after a sale, and reports what came back: statuses,
 * how many Lambda instances answered, how many cold starts, and the 503s
 * of the concurrency cap.
 *
 *   sudo cipi app artisan billing demo:webhook-storm --count=200 --concurrency=50
 */
class WebhookStorm extends Command
{
    protected $signature = 'demo:webhook-storm
        {--count=100 : How many notifications}
        {--concurrency=25 : How many at once}
        {--duplicates=5 : Percent sent twice (providers do that)}
        {--url= : The endpoint (default: APP_URL/webhooks/payments)}';

    protected $description = 'Send a burst of signed payment webhooks to the app';

    public function handle(): int
    {
        $secret = (string) config('demo.webhook_secret');

        if ($secret === '') {
            $this->error('WEBHOOK_SECRET is not set: sudo cipi app env <app> --set=WEBHOOK_SECRET=…');

            return self::FAILURE;
        }

        $url = (string) ($this->option('url') ?: rtrim((string) config('app.url'), '/').'/webhooks/payments');
        $count = max(1, (int) $this->option('count'));
        $concurrency = max(1, (int) $this->option('concurrency'));
        $duplicates = min(max((int) $this->option('duplicates'), 0), 50);

        $numbers = Invoice::query()->where('status', 'open')->inRandomOrder()->limit($count)->pluck('number')->all();
        $bodies = [];

        for ($i = 0; $i < $count; $i++) {
            $bodies[] = json_encode([
                'id' => 'evt_'.Str::lower(Str::random(24)),
                'type' => 'payment.succeeded',
                'data' => ['invoice' => $numbers[$i % max(1, count($numbers))] ?? null],
            ]);
        }

        foreach (array_slice($bodies, 0, (int) round($count * $duplicates / 100)) as $body) {
            $bodies[] = $body;
        }

        shuffle($bodies);
        $this->info(sprintf('POST %s × %d (%d at once)…', $url, count($bodies), $concurrency));

        $start = microtime(true);
        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (string $body) => $pool->withHeaders(['X-Signature' => 'sha256='.hash_hmac('sha256', $body, $secret)])
                ->withBody($body, 'application/json')
                ->timeout(60)
                ->post($url),
            $bodies,
        ), $concurrency);
        $seconds = microtime(true) - $start;

        $statuses = [];
        $instances = [];
        $cold = 0;
        $duplicate = 0;

        foreach ($responses as $response) {
            $key = $response instanceof Response
                ? (string) $response->status()
                : 'error: '.($response instanceof Throwable ? class_basename($response) : 'no answer');
            $statuses[$key] = ($statuses[$key] ?? 0) + 1;

            if (! $response instanceof Response) {
                continue;
            }

            $header = (string) $response->header('X-Cipi-Runtime');

            if (preg_match('/instance=([0-9a-f]+)/', $header, $m)) {
                $instances[$m[1]] = true;
            }
            if (str_contains($header, 'cold=yes')) {
                $cold++;
            }
            if ($response->json('duplicate') === true) {
                $duplicate++;
            }
        }

        ksort($statuses);
        $this->table(['status', 'answers'], collect($statuses)->map(fn ($n, $s) => [$s, $n])->values()->all());
        $this->line(sprintf(
            '%.1f s · %d Lambda instance(s) answered · %d cold start(s) · %d duplicate(s) recognised',
            $seconds, count($instances), $cold, $duplicate,
        ));

        if (isset($statuses['503'])) {
            $this->warn('503: the function was at its concurrency (serverless.web.concurrency). Providers retry after Retry-After.');
        }

        return self::SUCCESS;
    }
}
