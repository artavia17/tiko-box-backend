<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un paquete puede existir antes de que el almacén lo pese.
 *
 * El almacén de Miami avisa que la caja llegó mucho antes de que alguien la
 * abra, la pese y le ponga precio. Hasta entonces el paquete existe —el
 * cliente tiene derecho a saber que su compra ya está allá— pero no tiene
 * peso ni monto, así que no es una venta todavía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->timestamp('processed_at')->nullable()->after('received_at');
        });

        // Todo lo que existía se registró a mano con peso y monto, así que
        // ya estaba procesado. Sin esto aparecerían todos como pendientes.
        DB::table('packages')->update(['processed_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn('processed_at');
        });
    }
};
