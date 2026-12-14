<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('medicamento_componentes', function (Blueprint $t): void {
            $t->foreignId('item_id')->constrained('items_inventario')->cascadeOnDelete();
            $t->unsignedSmallInteger('posicion');
            $t->foreignUuid('familia_id')->constrained('clasificaciones_inventario')->restrictOnDelete();
            $t->string('concentracion', 40);
            $t->string('unidad_concentracion', 40);
            $t->primary(['item_id', 'posicion']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('medicamento_componentes');
    }
};
