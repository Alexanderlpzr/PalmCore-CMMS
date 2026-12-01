<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corregir el plan original ya aprobado (pedido por la Directora Administrativa el
 * 2026-12-01): cada corrección lleva su motivo y quién la hizo, y cada celda cambiada —del
 * original o de la reproyección— queda anotada con lo que decía antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('annual_plan_corrections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('annual_plan_id')->constrained('annual_plans')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason');
            // Llevar el mismo cambio a la reproyección donde conserve la cifra del original.
            $table->boolean('mirrors_reprojection')->default(true);
            $table->timestampTz('closed_at')->nullable();
            $table->timestampsTz();
            $table->softDeletesTz();
        });

        Schema::create('annual_plan_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('annual_plan_id')->constrained('annual_plans')->cascadeOnDelete();
            $table->foreignUuid('annual_plan_correction_id')->nullable()->constrained('annual_plan_corrections')->nullOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('label', 220);
            $table->unsignedTinyInteger('month')->nullable();
            $table->decimal('old_value', 12, 2)->nullable();
            $table->decimal('new_value', 12, 2)->nullable();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['annual_plan_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('annual_plan_changes');
        Schema::dropIfExists('annual_plan_corrections');
    }
};
