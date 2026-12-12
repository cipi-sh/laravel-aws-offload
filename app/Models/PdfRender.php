<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PdfRender extends Model
{
    protected $fillable = [
        'invoice_id',
        'runtime',
        'instance',
        'cold_start',
        'function_version',
        'memory_mb',
        'duration_ms',
        'peak_memory_kb',
        'bytes',
        'disk',
        'path',
    ];

    protected function casts(): array
    {
        return [
            'cold_start' => 'boolean',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
