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
        Schema::table('servicios', function (Blueprint $table): void {
            $table->decimal('precio_servicio', 12, 2)->nullable();
        });
        Schema::create('procedimiento_insumos', function (Blueprint $table): void {
            $table->foreignId('servicio_id')->constrained('servicios')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('items_inventario')->restrictOnDelete();
            $table->decimal('cantidad', 12, 3);
            $table->decimal('precio_unitario', 12, 2);
            $table->primary(['servicio_id', 'item_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('procedimiento_insumos');
        Schema::table('servicios', function (Blueprint $table): void {
            $table->dropColumn('precio_servicio');
        });
    }
};
