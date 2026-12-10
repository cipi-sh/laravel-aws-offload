<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Demo data without Faker (a dev dependency: Cipi deploys with --no-dev).
 *
 *   sudo cipi app artisan billing demo:seed
 *   sudo cipi app artisan billing demo:seed --invoices=200 --fresh
 */
class SeedDemo extends Command
{
    protected $signature = 'demo:seed
        {--customers=10 : How many customers}
        {--invoices=40 : How many invoices}
        {--fresh : Remove the demo data first}';

    protected $description = 'Create demo customers and invoices';

    private const COMPANIES = [
        'Acme', 'Globex', 'Initech', 'Umbrella', 'Hooli', 'Stark Industries', 'Wayne Enterprises',
        'Wonka', 'Soylent', 'Tyrell', 'Cyberdyne', 'Aperture', 'Black Mesa', 'Gringotts', 'Monsters Inc',
    ];

    private const COUNTRIES = ['IT', 'DE', 'FR', 'ES', 'NL', 'IE', 'PT', 'AT', 'BE', 'SE'];

    private const PRODUCTS = [
        ['Cipi Pro support, monthly', 4900],
        ['Server hardening review', 39000],
        ['Laravel upgrade, per day', 64000],
        ['Managed backups, 100 GB', 1500],
        ['Lambda offload setup', 25000],
        ['On-call, weekend', 18000],
    ];

    public function handle(): int
    {
        $customers = max(1, (int) $this->option('customers'));
        $invoices = max(0, (int) $this->option('invoices'));

        DB::transaction(function () use ($customers, $invoices): void {
            if ($this->option('fresh')) {
                Invoice::query()->delete();
                Customer::query()->delete();
            }

            $created = collect(range(1, $customers))->map(function (int $i): Customer {
                $company = self::COMPANIES[($i - 1) % count(self::COMPANIES)];
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '', $company));

                return Customer::create([
                    'name' => $company.($i > count(self::COMPANIES) ? ' '.$i : ''),
                    'email' => "billing+{$i}@{$slug}.example",
                    'country' => self::COUNTRIES[($i - 1) % count(self::COUNTRIES)],
                ]);
            });

            $next = (int) Invoice::query()->max('id') + 1;

            for ($n = 0; $n < $invoices; $n++) {
                $lines = [];
                $count = 1 + ($n % 4);

                for ($l = 0; $l < $count; $l++) {
                    [$item, $price] = self::PRODUCTS[($n + $l) % count(self::PRODUCTS)];
                    $lines[] = ['item' => $item, 'quantity' => 1 + (($n + $l) % 3), 'unit_cents' => $price];
                }

                $issued = now()->subDays(($n * 3) % 120)->startOfDay();

                Invoice::create([
                    'customer_id' => $created[$n % $created->count()]->id,
                    'number' => sprintf('INV-%s-%05d', $issued->format('Y'), $next + $n),
                    'issued_on' => $issued,
                    'due_on' => $issued->copy()->addDays(30),
                    'currency' => 'EUR',
                    'lines' => $lines,
                    'total_cents' => array_sum(array_map(fn ($line) => $line['quantity'] * $line['unit_cents'], $lines)),
                    'status' => 'open',
                ]);
            }
        });

        $this->info("{$customers} customers and {$invoices} invoices created.");

        return self::SUCCESS;
    }
}
