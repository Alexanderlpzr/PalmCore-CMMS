<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El motivo de un ajuste suelto de la reproyección («el cliente pidió un camión más»).
 * Las correcciones del original ya traían el suyo, en annual_plan_corrections.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('annual_plan_changes', function (Blueprint $table) {
            $table->string('reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('annual_plan_changes', function (Blueprint $table) {
            $table->dropColumn('reason');
        });
    }
};
