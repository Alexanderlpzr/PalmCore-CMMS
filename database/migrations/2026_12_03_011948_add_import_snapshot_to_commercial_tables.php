<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que decía el Excel la última vez que se importó, para volver a importarlo sin pisar
 * lo que se corrigió a mano en Fronda: un dato se actualiza solo si nadie lo cambió desde
 * la importación anterior (2026-12-02, al traer el libro cerrado a noviembre).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_dispatches', function (Blueprint $table) {
            $table->json('import_snapshot')->nullable()->after('import_key');
        });

        Schema::table('annual_plans', function (Blueprint $table) {
            $table->json('import_snapshot')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('sales_dispatches', function (Blueprint $table) {
            $table->dropColumn('import_snapshot');
        });

        Schema::table('annual_plans', function (Blueprint $table) {
            $table->dropColumn('import_snapshot');
        });
    }
};
