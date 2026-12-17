<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categorias_inventario', function (Blueprint $table): void {
            $table->string('ambito', 20)->default('GENERAL')->index();
        });
    }

    public function down(): void
    {
        Schema::table('categorias_inventario', function (Blueprint $table): void {
            $table->dropColumn('ambito');
        });
    }
};
