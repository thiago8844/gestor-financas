<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_batches', function (Blueprint $table) {
            $table->foreignId('reconciliation_id')->nullable()->after('card_id')->constrained('reconciliations')->nullOnDelete();
            // Efetivar também fecha o mês (só sem pendências e sem diferença de saldo).
            $table->boolean('finalizar')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('agent_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reconciliation_id');
            $table->dropColumn('finalizar');
        });
    }
};
