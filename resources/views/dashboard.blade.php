@extends('layouts.app', ['title' => 'Offload routes to AWS Lambda — Cipi Serverless demo'])

@php
    $fmt = fn ($v) => is_bool($v) ? ($v ? 'yes' : 'no') : ($v === null || $v === '' ? '—' : $v);
    $ready = [
        'Sessions' => in_array($stores['Sessions'], ['database', 'redis', 'cookie'], true),
        'Cache' => in_array($stores['Cache'], ['database', 'redis'], true),
        'Queue' => in_array($stores['Queue'], ['database', 'redis', 'sqs'], true),
        'Files' => $stores['Files'] === 's3',
        'Database' => $stores['Database'] !== 'sqlite',
    ];
@endphp

@section('content')
    <header>
        <p class="text-sm font-medium uppercase tracking-wide text-stone-500">Cipi Serverless · offload mode</p>
        <h1 class="mt-1 text-3xl font-semibold">Heavy routes on AWS Lambda, the rest on the server</h1>
        <p class="mt-2 max-w-3xl text-stone-600">
            This page comes from the Cipi server, under nginx and PHP-FPM. <code class="rounded bg-stone-100 px-1">/pdf/</code>,
            <code class="rounded bg-stone-100 px-1">/exports/</code> and <code class="rounded bg-stone-100 px-1">/webhooks/</code>
            go from nginx to AWS Lambda: each request gets a function instance of its own, the server's PHP-FPM pool never fills up.
            Same release, deployed once; the database, the cache and the jobs on RDS, ElastiCache and SQS, which both sides reach.
        </p>
    </header>

    @if (session('status'))
        <div class="mt-6 rounded-lg bg-emerald-50 px-4 py-3 text-emerald-900 ring-1 ring-emerald-200">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="mt-6 rounded-lg bg-rose-50 px-4 py-3 text-rose-900 ring-1 ring-rose-200">
            @foreach ($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <section class="mt-8 grid gap-6 lg:grid-cols-3">
        <div class="rounded-xl bg-sky-50 p-5 ring-1 ring-sky-200">
            <h2 class="font-semibold text-sky-900">This page: the Cipi server</h2>
            <p class="mt-1 text-sm text-sky-900/70">Compare <a class="underline" href="{{ route('runtime') }}">/runtime</a> (here) with <a class="underline" href="{{ route('pdf.runtime') }}">/pdf/runtime</a> (Lambda).</p>
            <dl class="mt-4 space-y-1 text-sm">
                @foreach ($runtime as $key => $value)
                    <div class="flex justify-between gap-4">
                        <dt class="text-sky-900/70">{{ str_replace('_', ' ', $key) }}</dt>
                        <dd class="truncate font-mono">{{ $fmt($value) }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>

        <div class="rounded-xl bg-white p-5 ring-1 ring-stone-200">
            <h2 class="font-semibold">PDFs rendered</h2>
            <p class="mt-1 text-sm text-stone-500">Dompdf, under <code>/pdf/</code>. Where, and how long on average.</p>
            <dl class="mt-4 space-y-3 text-sm">
                @foreach (['lambda' => 'On Lambda', 'server' => 'On the server (worker, or before enable)'] as $where => $label)
                    <div>
                        <dt class="text-stone-500">{{ $label }}</dt>
                        <dd class="font-mono">
                            {{ $rendersByRuntime[$where]->total ?? 0 }} PDFs
                            @isset($rendersByRuntime[$where])
                                · {{ (int) $rendersByRuntime[$where]->avg_ms }} ms on average
                            @endisset
                        </dd>
                    </div>
                @endforeach
                <div>
                    <dt class="text-stone-500">Scheduler heartbeat (the server's cron)</dt>
                    <dd class="font-mono">
                        @if ($scheduler)
                            {{ $scheduler['where'] }} · {{ \Illuminate\Support\Carbon::parse($scheduler['at'])->diffForHumans() }}
                        @else
                            not yet
                        @endif
                    </dd>
                </div>
            </dl>
        </div>

        <div class="rounded-xl bg-white p-5 ring-1 ring-stone-200">
            <h2 class="font-semibold">Where the state lives</h2>
            <p class="mt-1 text-sm text-stone-500">
                <code>aws.database</code>, <code>aws.cache</code> and <code>aws.queues</code> in cipi.yml move it to RDS, ElastiCache and SQS.
                The server and the Lambda routes reach the same.
            </p>
            <ul class="mt-4 space-y-2 text-sm">
                @foreach ($backends as $name => $backend)
                    <li class="flex items-start justify-between gap-3">
                        <span class="text-stone-500">{{ ucfirst($name) }}</span>
                        <span class="text-right">
                            <span @class([
                                'rounded px-1.5 py-0.5 text-xs font-medium',
                                'bg-amber-100 text-amber-900' => $backend['on_aws'],
                                'bg-sky-100 text-sky-900' => ! $backend['on_aws'],
                            ])>{{ $backend['on_aws'] ? 'AWS' : 'server' }}</span>
                            {{ $backend['service'] }}
                            @if ($backend['detail'] && $name === 'queue' && $backend['on_aws'])
                                <span class="block font-mono text-xs text-stone-500">default{{ config('queue.connections.sqs.suffix') }} · webhooks{{ config('queue.connections.sqs.suffix') }}</span>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
            @php($notReady = collect($ready)->reject()->keys())
            @if ($notReady->isNotEmpty())
                <p class="mt-3 text-xs text-rose-700">Not ready for Lambda yet: {{ $notReady->implode(', ') }}. <code>sudo cipi serverless doctor billing</code></p>
            @endif
        </div>
    </section>

    <section class="mt-6 rounded-xl bg-white p-5 ring-1 ring-stone-200">
        <div class="flex flex-wrap items-baseline justify-between gap-4">
            <h2 class="font-semibold">Invoices</h2>
            <span class="text-sm text-stone-500">{{ $open }} open · {{ $paid }} paid by webhook</span>
        </div>
        <p class="mt-1 text-sm text-stone-500">
            <em>PDF</em> and <em>30-page PDF</em> are signed links into <code>/pdf/</code>: Lambda checks the signature with the
            APP_KEY Cipi put in SSM, renders, writes to S3 and redirects to a signed S3 URL.
            <em>Email</em> queues a job for the server's worker, which attaches the PDF from S3 and sends it through SES.
        </p>
        @if ($invoices->isEmpty())
            <p class="mt-4 text-sm">No invoices yet: <code>sudo cipi app artisan billing demo:seed</code></p>
        @else
            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-stone-500">
                        <tr>
                            <th class="py-1 pr-4 font-normal">number</th>
                            <th class="py-1 pr-4 font-normal">customer</th>
                            <th class="py-1 pr-4 font-normal">total</th>
                            <th class="py-1 pr-4 font-normal">status</th>
                            <th class="py-1 pr-4 font-normal">on Lambda</th>
                            <th class="py-1 font-normal">email it to</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($invoices as $invoice)
                            <tr class="border-t border-stone-100">
                                <td class="py-2 pr-4 font-mono">{{ $invoice->number }}</td>
                                <td class="py-2 pr-4">{{ $invoice->customer?->name }}</td>
                                <td class="py-2 pr-4 font-mono">{{ \App\Models\Invoice::money($invoice->total_cents, $invoice->currency) }}</td>
                                <td class="py-2 pr-4">{{ $invoice->status }}</td>
                                <td class="py-2 pr-4 whitespace-nowrap">
                                    <a class="underline" href="{{ $links[$invoice->id]['pdf'] }}">PDF</a> ·
                                    <a class="underline" href="{{ $links[$invoice->id]['heavy'] }}">30-page PDF</a>
                                </td>
                                <td class="py-2">
                                    <form class="flex gap-2" method="post" action="{{ route('invoices.email', $invoice) }}">
                                        @csrf
                                        <input class="w-48 rounded border border-stone-300 px-2 py-1 text-sm" type="email" name="email" placeholder="you@example.com" required>
                                        <button class="rounded bg-stone-900 px-3 py-1 text-sm text-white">Email</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="mt-6 grid gap-6 lg:grid-cols-2">
        <div class="rounded-xl bg-white p-5 ring-1 ring-stone-200">
            <h2 class="font-semibold">Last PDFs</h2>
            <ul class="mt-3 divide-y divide-stone-100 font-mono text-xs">
                @forelse ($renders as $render)
                    <li class="flex justify-between gap-4 py-1.5">
                        <span>{{ $render->invoice?->number }} · {{ number_format($render->bytes / 1024) }} KB</span>
                        <span class="text-stone-500">
                            {{ $render->runtime }}{{ $render->function_version ? ' v'.$render->function_version : '' }}
                            · {{ $render->instance }}{{ $render->cold_start ? ' · cold' : '' }}
                            · {{ $render->duration_ms }} ms{{ $render->memory_mb ? ' · '.$render->memory_mb.' MB' : '' }}
                        </span>
                    </li>
                @empty
                    <li class="py-1.5 text-stone-500">None yet.</li>
                @endforelse
            </ul>
        </div>

        <div class="rounded-xl bg-white p-5 ring-1 ring-stone-200">
            <h2 class="font-semibold">Exports and long work</h2>
            <ul class="mt-3 space-y-2 text-sm">
                <li><a class="underline" href="{{ $exportUrl }}">/exports/invoices.csv</a> — every invoice as CSV, written to S3 by Lambda.</li>
                <li><a class="underline" href="{{ $heavyUrl }}">/exports/heavy?seconds=40</a> — 40 seconds of CPU: longer than API Gateway would allow, fine in offload mode (timeout 120 s).</li>
            </ul>
            <ul class="mt-3 divide-y divide-stone-100 font-mono text-xs">
                @foreach ($exports as $export)
                    <li class="flex justify-between gap-4 py-1.5">
                        <span>{{ $export->kind }}{{ $export->rows ? ' · '.$export->rows.' rows' : '' }}</span>
                        <span class="text-stone-500">{{ $export->runtime }} · {{ $export->instance }} · {{ number_format($export->duration_ms) }} ms</span>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>

    <section class="mt-6 grid gap-6 lg:grid-cols-2">
        <div class="rounded-xl bg-white p-5 ring-1 ring-stone-200">
            <h2 class="font-semibold">Webhooks: received on Lambda, queued on {{ $backends['queue']['service'] }}, processed on the server</h2>
            <p class="mt-1 text-sm text-stone-500">
                Fire a burst: <code>sudo cipi app artisan billing demo:webhook-storm --count=200 --concurrency=50</code>
            </p>
            <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
                <div><dt class="text-stone-500">Received</dt><dd class="text-2xl font-semibold">{{ $webhooks['received'] }}</dd></div>
                <div><dt class="text-stone-500">Processed by the worker</dt><dd class="text-2xl font-semibold">{{ $webhooks['processed'] }}</dd></div>
                <div><dt class="text-stone-500">Received on Lambda</dt><dd class="text-2xl font-semibold">{{ $webhooks['onLambda'] }}</dd></div>
                <div><dt class="text-stone-500">Lambda instances seen</dt><dd class="text-2xl font-semibold">{{ $webhooks['instances'] }}</dd></div>
            </dl>
            <ul class="mt-4 divide-y divide-stone-100 font-mono text-xs">
                @foreach ($webhooks['latest'] as $event)
                    <li class="py-1.5">
                        {{ $event->invoice_number ?? '—' }} · {{ $event->received_on }} → {{ $event->processed_on ?? '…' }}
                    </li>
                @endforeach
            </ul>
        </div>

        <div class="rounded-xl bg-white p-5 ring-1 ring-stone-200">
            <h2 class="font-semibold">Mail through SES, from the server's queue</h2>
            <p class="mt-1 text-sm text-stone-500">While the AWS account is in the SES sandbox, only verified addresses receive mail.</p>
            <ul class="mt-3 divide-y divide-stone-100 text-sm">
                @forelse ($jobRuns as $run)
                    <li class="py-2">
                        <div class="flex justify-between gap-4">
                            <span>#{{ $run->id }} to {{ $run->recipient_hint }}</span>
                            <span @class([
                                'font-medium',
                                'text-emerald-700' => $run->status === 'sent',
                                'text-rose-700' => $run->status === 'failed',
                                'text-stone-500' => ! in_array($run->status, ['sent', 'failed'], true),
                            ])>{{ $run->status }}</span>
                        </div>
                        <div class="font-mono text-xs text-stone-500">queued by {{ $run->dispatched_on }} → run by {{ $run->processed_on ?? '…' }}</div>
                        @if ($run->error)
                            <div class="text-xs text-rose-700">{{ $run->error }}</div>
                        @endif
                    </li>
                @empty
                    <li class="py-2 text-stone-500">No mail yet.</li>
                @endforelse
            </ul>
        </div>
    </section>
@endsection
