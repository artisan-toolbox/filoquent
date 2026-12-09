<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('filoquent_quarantine', function (Blueprint $table): void {
            $table->char('id', 64)->primary();
            $table->char('route', 64);
            $table->uuid('upload');
            $table->string('disk');
            $table->text('path');
            $table->text('proof');
            $table->dateTime('first_absent_at');
            $table->date('last_absent_on');
            $table->unsignedInteger('checks');
            $table->date('next_check_on');
            $table->boolean('authorized')->default(false);
            $table->dateTime('updated_at');
            $table->index(['route', 'next_check_on', 'id'], 'filoquent_quarantine_due');
            $table->index(['route', 'last_absent_on', 'checks', 'first_absent_at', 'id'], 'filoquent_quarantine_prune');
        });

        Schema::create('filoquent_assetless', function (Blueprint $table): void {
            $table->char('id', 64)->primary();
            $table->char('route', 64);
            $table->text('owner');
            $table->string('variant');
            $table->string('disk');
            $table->text('path');
            $table->dateTime('first_seen_at');
            $table->dateTime('last_seen_at');
            $table->dateTime('acknowledged_at')->nullable();
            $table->index(['acknowledged_at', 'id'], 'filoquent_assetless_open');
            $table->index(['route', 'id'], 'filoquent_assetless_route');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('filoquent_assetless');
        Schema::dropIfExists('filoquent_quarantine');
    }
};
