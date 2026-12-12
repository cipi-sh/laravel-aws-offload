<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A queued job's trip: dispatched by a request (often on Lambda), run
     * by the server's queue worker, which sends the mail through SES.
     */
    public function up(): void
    {
        Schema::create('job_runs', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 32);
            $table->string('recipient_hint', 64)->nullable();
            $table->string('dispatched_on', 64);
            $table->string('processed_on', 64)->nullable();
            $table->string('status', 16)->default('queued');
            $table->text('error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_runs');
    }
};
