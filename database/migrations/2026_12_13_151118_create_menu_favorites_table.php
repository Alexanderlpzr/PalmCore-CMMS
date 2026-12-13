<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las pantallas que cada persona marcó con estrella en el menú, por empresa: quien trabaja en
 * dos no hace lo mismo en las dos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_favorites', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('screen', 150);
            $table->timestamps();

            $table->unique(['user_id', 'tenant_id', 'screen']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_favorites');
    }
};
