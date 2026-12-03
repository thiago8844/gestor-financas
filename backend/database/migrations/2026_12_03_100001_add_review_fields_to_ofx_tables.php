<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ofx_imports', function (Blueprint $table) {
            // Sobe a cada mudança no rascunho: quem confirma com versão antiga é recusado.
            $table->unsignedInteger('versao')->default(1)->after('status');
            $table->timestamp('analisada_at')->nullable()->after('versao');
            $table->string('codigo_efetivacao_hash', 64)->nullable()->after('analisada_at');
        });

        Schema::table('ofx_import_items', function (Blueprint $table) {
            $table->boolean('revisar')->default(false)->after('selecionada');
            $table->string('motivo_revisao', 40)->nullable()->after('revisar');
            $table->json('candidatos')->nullable()->after('motivo_revisao');
            $table->timestamp('editado_pelo_usuario_at')->nullable()->after('candidatos');
        });
    }

    public function down(): void
    {
        Schema::table('ofx_import_items', function (Blueprint $table) {
            $table->dropColumn(['revisar', 'motivo_revisao', 'candidatos', 'editado_pelo_usuario_at']);
        });

        Schema::table('ofx_imports', function (Blueprint $table) {
            $table->dropColumn(['versao', 'analisada_at', 'codigo_efetivacao_hash']);
        });
    }
};
