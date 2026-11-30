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
        // 1. Tabla de Administrativos Vinculados (relacionada con tb_usuario_general)
        if (!Schema::hasTable('tb_administrativo')) {
            Schema::create('tb_administrativo', function (Blueprint $table) {
                $table->increments('id_administrativo');
                $table->string('id_usuario', 50)->unique();
                $table->string('cargo', 150);
                $table->string('dependencia', 150);
                $table->string('correo_institucional', 150)->nullable();
                $table->string('telefono_extension', 50)->nullable();
                $table->timestamp('fecha_registro')->useCurrent();

                $table->foreign('id_usuario')
                    ->references('id_usuario')
                    ->on('tb_usuario_general')
                    ->onDelete('cascade');
            });
        }

        // 2. Tabla de Nómina Oficial cargada desde Excel / CSV
        if (!Schema::hasTable('tb_nomina_administrativos')) {
            Schema::create('tb_nomina_administrativos', function (Blueprint $table) {
                $table->increments('id_nomina');
                $table->string('numero_documento', 50)->index();
                $table->string('nombres', 100);
                $table->string('apellidos', 100);
                $table->string('cargo', 150);
                $table->string('dependencia', 150);
                $table->string('correo_institucional', 150)->nullable();
                $table->string('telefono_extension', 50)->nullable();
                $table->enum('estado', ['disponible', 'vinculado'])->default('disponible');
                $table->timestamp('fecha_cargue')->useCurrent();
            });
        }

        // 3. Tabla de Solicitudes de Cambio de Rol Administrativo
        if (!Schema::hasTable('tb_solicitudes_administrativo')) {
            Schema::create('tb_solicitudes_administrativo', function (Blueprint $table) {
                $table->increments('id_solicitud');
                $table->string('id_usuario', 50);
                $table->string('numero_documento', 50);
                $table->string('nombres', 100);
                $table->string('apellidos', 100);
                $table->string('correo_solicitante', 150)->nullable();
                $table->enum('estado', ['pendiente', 'aprobada', 'rechazada'])->default('pendiente');
                $table->text('motivo_rechazo')->nullable();
                $table->string('revisado_por', 50)->nullable();
                $table->timestamp('fecha_solicitud')->useCurrent();
                $table->timestamp('fecha_resolucion')->nullable();

                $table->foreign('id_usuario')
                    ->references('id_usuario')
                    ->on('tb_usuario_general')
                    ->onDelete('cascade');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tb_solicitudes_administrativo');
        Schema::dropIfExists('tb_nomina_administrativos');
        Schema::dropIfExists('tb_administrativo');
    }
};
