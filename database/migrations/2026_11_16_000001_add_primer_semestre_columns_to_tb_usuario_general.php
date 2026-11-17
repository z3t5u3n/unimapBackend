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
        Schema::table('tb_usuario_general', function (Blueprint $table) {
            if (!Schema::hasColumn('tb_usuario_general', 'primer_semestre_usado')) {
                $table->boolean('primer_semestre_usado')->default(false)->after('tipo_usuario');
            }
            if (!Schema::hasColumn('tb_usuario_general', 'fecha_limite_primer_semestre')) {
                $table->dateTime('fecha_limite_primer_semestre')->nullable()->after('primer_semestre_usado');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tb_usuario_general', function (Blueprint $table) {
            if (Schema::hasColumn('tb_usuario_general', 'fecha_limite_primer_semestre')) {
                $table->dropColumn('fecha_limite_primer_semestre');
            }
            if (Schema::hasColumn('tb_usuario_general', 'primer_semestre_usado')) {
                $table->dropColumn('primer_semestre_usado');
            }
        });
    }
};
