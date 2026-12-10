<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Recordatorios que programa MANTIA IA (ver App\Services\Recordatorios). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recordatorios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('titulo', 120);
            $table->text('descripcion')->nullable();
            $table->string('tipo', 30)->default('general'); // medicion_gas, registro_usuario, inspeccion, general
            $table->string('enlace', 120)->nullable();      // pantalla a la que lleva
            $table->timestamp('programado_para');
            $table->string('estado', 15)->default('pendiente'); // pendiente, enviado, cancelado
            $table->timestamps();

            $table->index(['estado', 'programado_para']);
            $table->index(['user_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recordatorios');
    }
};
