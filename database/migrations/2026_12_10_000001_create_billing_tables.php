<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A small billing app: customers and invoices live in the server's
     * MariaDB. The Lambda routes read and write them on the server's
     * private address, like the server's own PHP-FPM does on 127.0.0.1.
     */
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('country', 2);
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('number', 32)->unique();
            $table->date('issued_on');
            $table->date('due_on');
            $table->string('currency', 3)->default('EUR');
            $table->json('lines');
            $table->unsignedBigInteger('total_cents');
            $table->string('status', 16)->default('open')->index();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });

        // One row per PDF rendered: where, how long, how much memory.
        Schema::create('pdf_renders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->string('runtime', 16)->index();
            $table->string('instance', 16);
            $table->boolean('cold_start')->default(false);
            $table->string('function_version', 32)->nullable();
            $table->unsignedInteger('memory_mb')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->unsignedInteger('peak_memory_kb');
            $table->unsignedBigInteger('bytes');
            $table->string('disk', 32);
            $table->string('path', 512);
            $table->timestamps();
        });

        Schema::create('exports', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 32);
            $table->string('runtime', 16);
            $table->string('instance', 16);
            $table->unsignedInteger('rows')->default(0);
            $table->unsignedInteger('duration_ms');
            $table->unsignedBigInteger('bytes')->default(0);
            $table->string('disk', 32)->nullable();
            $table->string('path', 512)->nullable();
            $table->timestamps();
        });

        // Payment provider notifications: received on Lambda (in bursts),
        // processed by the server's queue worker.
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id', 64)->unique();
            $table->string('type', 64);
            $table->string('invoice_number', 32)->nullable();
            $table->json('payload');
            $table->string('received_on', 64);
            $table->string('processed_on', 64)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('exports');
        Schema::dropIfExists('pdf_renders');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('customers');
    }
};
