<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('horarios_profesionales', function (Blueprint $table) {
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales_inventario')->restrictOnDelete();
            $table->foreignId('consultorio_id')->nullable()->constrained('consultorios')->restrictOnDelete();
            $table->string('consultorio', 150)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('horarios_profesionales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('consultorio_id');
            $table->dropConstrainedForeignId('sucursal_id');
        });
    }
};
