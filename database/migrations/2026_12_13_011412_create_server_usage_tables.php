<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El uso del servidor: una medición cada quince minutos, quién ocupa los archivos y cuánto
 * trabajo le pide cada persona.
 *
 * Son mediciones de la plataforma, no datos de una empresa: no llevan llaves foráneas para
 * que borrar a un usuario o a una empresa no dependa de ellas, ni al revés.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_samples', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->timestamp('measured_at')->index();
            // Entre la medición anterior y esta. Nulos en la primera: no hay contra qué restar.
            $table->unsignedInteger('interval_seconds')->nullable();
            $table->decimal('cpu_percent', 5, 2)->nullable();
            $table->decimal('cpu_seconds', 12, 2)->nullable();
            $table->unsignedBigInteger('memory_total')->nullable();
            $table->unsignedBigInteger('memory_used')->nullable();
            $table->unsignedBigInteger('disk_total')->nullable();
            $table->unsignedBigInteger('disk_used')->nullable();
            $table->jsonb('disk_breakdown');
            $table->jsonb('services');
            $table->jsonb('counters');
        });

        Schema::create('storage_usages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('user_id')->nullable()->index();
            $table->string('kind', 40);
            $table->unsignedBigInteger('bytes');
            $table->unsignedInteger('files');
        });

        Schema::create('user_activities', function (Blueprint $table) {
            // «fecha|empresa|usuario»: la empresa puede faltar (la plataforma), y una llave
            // única con nulos dejaría repetir la fila en vez de sumar en ella.
            $table->string('id', 100)->primary();
            $table->date('date')->index();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('user_id')->index();
            $table->unsignedInteger('requests');
            $table->unsignedBigInteger('cpu_ms');
            $table->timestamp('last_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_activities');
        Schema::dropIfExists('storage_usages');
        Schema::dropIfExists('server_samples');
    }
};
