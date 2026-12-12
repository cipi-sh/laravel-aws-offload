<?php

namespace Tests\Feature;

use App\Jobs\EmailInvoice;
use App\Jobs\ProcessPaymentEvent;
use App\Mail\InvoiceMail;
use App\Models\Invoice;
use App\Models\JobRun;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class BillingTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['demo.webhook_secret' => self::SECRET]);
        $this->artisan('demo:seed', ['--customers' => 3, '--invoices' => 6])->assertSuccessful();
    }

    public function test_the_dashboard_lists_the_invoices_and_says_where_it_ran(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('Heavy routes on AWS Lambda')
            ->assertSee(Invoice::query()->first()->number);

        $this->assertStringStartsWith('server;', $response->headers->get('X-Cipi-Runtime'));
    }

    public function test_the_seeder_creates_open_invoices(): void
    {
        $this->assertSame(6, Invoice::query()->where('status', 'open')->count());
    }

    public function test_a_pdf_link_needs_a_signature(): void
    {
        $this->get('/pdf/invoices/'.Invoice::query()->first()->id)->assertForbidden();
    }

    public function test_a_signed_pdf_link_renders_and_keeps_the_pdf(): void
    {
        $invoice = Invoice::query()->first();
        $url = URL::temporarySignedRoute('pdf.invoice', now()->addHour(), ['invoice' => $invoice->id], absolute: false);

        $response = $this->get($url);

        $this->assertContains($response->status(), [200, 302]);
        Storage::disk('local')->assertExists($invoice->pdfPath());
        $this->assertDatabaseHas('pdf_renders', ['invoice_id' => $invoice->id, 'runtime' => 'server']);
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($invoice->pdfPath()));
    }

    public function test_the_csv_export_is_written_to_the_disk(): void
    {
        $response = $this->get(URL::temporarySignedRoute('exports.invoices', now()->addHour(), absolute: false));

        $this->assertContains($response->status(), [200, 302]);
        $this->assertDatabaseHas('exports', ['kind' => 'invoices.csv', 'rows' => 6]);
        $this->assertCount(1, Storage::disk('local')->files('exports'));
    }

    public function test_the_heavy_report_answers_json(): void
    {
        $this->getJson(URL::temporarySignedRoute('exports.heavy', now()->addHour(), ['seconds' => 1], absolute: false))
            ->assertOk()
            ->assertJsonPath('seconds', 1)
            ->assertJsonPath('runtime.where', 'server');
    }

    public function test_a_webhook_with_a_bad_signature_is_refused(): void
    {
        $this->webhook(['id' => 'evt_1', 'type' => 'payment.succeeded'], 'sha256=nope')
            ->assertStatus(401);

        $this->assertDatabaseCount('webhook_events', 0);
    }

    public function test_a_webhook_is_stored_once_and_queued_for_the_server(): void
    {
        Queue::fake();
        $number = Invoice::query()->first()->number;
        $payload = ['id' => 'evt_abc', 'type' => 'payment.succeeded', 'data' => ['invoice' => $number]];

        $this->webhook($payload)->assertStatus(202)->assertJsonPath('duplicate', false);
        $this->webhook($payload)->assertStatus(202)->assertJsonPath('duplicate', true);

        $this->assertDatabaseCount('webhook_events', 1);
        Queue::assertPushed(ProcessPaymentEvent::class, 1);
    }

    public function test_without_a_secret_webhooks_are_refused(): void
    {
        config(['demo.webhook_secret' => null]);

        $this->webhook(['id' => 'evt_1', 'type' => 'payment.succeeded'], 'sha256=x')->assertStatus(503);
    }

    public function test_the_worker_marks_the_invoice_paid(): void
    {
        $invoice = Invoice::query()->first();
        $event = WebhookEvent::create([
            'event_id' => 'evt_paid',
            'type' => 'payment.succeeded',
            'invoice_number' => $invoice->number,
            'payload' => [],
            'received_on' => 'lambda:abcd1234',
        ]);

        (new ProcessPaymentEvent($event->id))->handle();

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertNotNull($event->fresh()->processed_at);
    }

    public function test_emailing_an_invoice_is_queued_then_sent_with_the_pdf(): void
    {
        Queue::fake();
        $invoice = Invoice::query()->first();

        $this->post(route('invoices.email', $invoice), ['email' => 'andrea@example.com'])->assertRedirect('/');

        Queue::assertPushed(EmailInvoice::class);
        $run = JobRun::query()->sole();

        Mail::fake();
        app()->call([new EmailInvoice($run->id, $invoice->id, 'andrea@example.com'), 'handle']);

        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $mail) => $mail->hasTo('andrea@example.com'));
        $this->assertSame('sent', $run->fresh()->status);
        Storage::disk('local')->assertExists($invoice->pdfPath());
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function webhook(array $payload, ?string $signature = null): TestResponse
    {
        $body = (string) json_encode($payload);

        return $this->call('POST', '/webhooks/payments', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SIGNATURE' => $signature ?? 'sha256='.hash_hmac('sha256', $body, self::SECRET),
        ], $body);
    }
}
