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
        Schema::create('usuario_huellas', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('usuario_id')->constrained('usuarios_sistema')->cascadeOnDelete();
            $table->unsignedTinyInteger('indice');
            $table->string('estacion', 80);
            $table->uuid('identidad');
            $table->unsignedTinyInteger('dedo');
            $table->unique(['usuario_id', 'indice']);
            $table->unique(['estacion', 'identidad']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('usuario_huellas');
    }
};
