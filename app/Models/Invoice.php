<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    protected $fillable = [
        'customer_id',
        'number',
        'issued_on',
        'due_on',
        'currency',
        'lines',
        'total_cents',
        'status',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'issued_on' => 'date',
            'due_on' => 'date',
            'lines' => 'array',
            'paid_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function renders(): HasMany
    {
        return $this->hasMany(PdfRender::class);
    }

    /**
     * Where its PDF is kept, on the default disk (the app's S3 bucket once
     * `sudo cipi aws storage billing on` has run). invoices/ is private.
     */
    public function pdfPath(): string
    {
        return 'invoices/'.$this->number.'.pdf';
    }

    public static function money(int $cents, string $currency = 'EUR'): string
    {
        return $currency.' '.number_format($cents / 100, 2, '.', ',');
    }
}
