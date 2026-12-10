<?php

namespace App\Mail;

use App\Models\Invoice;
use App\Models\JobRun;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class InvoiceMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Invoice $invoice,
        public string $pdfPath,
        public JobRun $run,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Invoice '.$this->invoice->number.' — Cipi Serverless demo',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.invoice',
            text: 'mail.invoice-text',
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        // From the default disk: the app's S3 bucket, where Lambda wrote it.
        return [
            Attachment::fromStorage($this->pdfPath)
                ->as($this->invoice->number.'.pdf')
                ->withMime('application/pdf'),
        ];
    }
}
