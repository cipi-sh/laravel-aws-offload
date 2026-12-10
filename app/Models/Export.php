<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Export extends Model
{
    protected $fillable = [
        'kind',
        'runtime',
        'instance',
        'rows',
        'duration_ms',
        'bytes',
        'disk',
        'path',
    ];
}
