<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_batches', function (Blueprint $table) {
            // Só para lotes de fatura. O mês é o de competência da fatura (o do vencimento).
            $table->foreignId('card_id')->nullable()->after('document_id')->constrained('cards')->nullOnDelete();
            $table->date('mes_referencia')->nullable()->after('card_id');
            $table->bigInteger('total_informado_centavos')->nullable()->after('mes_referencia');
            $table->text('justificativa')->nullable()->after('total_informado_centavos');
        });
    }

    public function down(): void
    {
        Schema::table('agent_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('card_id');
            $table->dropColumn(['mes_referencia', 'total_informado_centavos', 'justificativa']);
        });
    }
};
