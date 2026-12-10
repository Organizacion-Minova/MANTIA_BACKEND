<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Control de ediciones simultáneas en los formatos (ver App\Services\PrioridadEdicion):
 * cuándo se modificó por última vez el formato y quién lo hizo.
 */
return new class extends Migration
{
    private const TABLAS = ['inspection_format_equipment', 'inspection_format_machine'];

    public function up(): void
    {
        foreach (self::TABLAS as $tabla) {
            Schema::table($tabla, function (Blueprint $table) use ($tabla) {
                if (! Schema::hasColumn($tabla, 'updated_at')) {
                    $table->timestamp('updated_at')->nullable();
                }
                if (! Schema::hasColumn($tabla, 'updated_by')) {
                    $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLAS as $tabla) {
            Schema::table($tabla, function (Blueprint $table) use ($tabla) {
                if (Schema::hasColumn($tabla, 'updated_by')) {
                    $table->dropConstrainedForeignId('updated_by');
                }
                if (Schema::hasColumn($tabla, 'updated_at')) {
                    $table->dropColumn('updated_at');
                }
            });
        }
    }
};
