<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El basurero: nada se borra de verdad.
 *
 * Hasta ahora eliminar un paquete lo borraba de la base, y con él se iban
 * en cascada sus eventos, sus fotos y sus reportes de pago. Un clic de más
 * y no había de dónde sacarlos.
 *
 * Con esto la fila se queda donde está, marcada con la fecha y con quién
 * la borró. Deja de verse en todas las consultas —Eloquent la esconde
 * sola— y se puede devolver entera, con todo lo que le cuelga. Copiarla a
 * otra tabla habría sido duplicar el esquema y perder las relaciones, así
 * que restaurar nunca habría devuelto lo mismo que se borró.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['packages', 'prealerts'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->softDeletes();
                $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['packages', 'prealerts'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->dropConstrainedForeignId('deleted_by');
                $table->dropSoftDeletes();
            });
        }
    }
};
