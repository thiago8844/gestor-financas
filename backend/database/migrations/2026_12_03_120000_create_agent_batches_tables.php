<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Identificador escolhido por quem abre o lote: repetir o pedido não abre outro.
            $table->string('ref_cliente', 100);
            $table->string('tipo', 20)->default('AVULSO');
            $table->string('status', 20)->default('RASCUNHO');
            $table->string('titulo')->nullable();
            $table->unsignedInteger('versao')->default(1);
            $table->foreignId('document_id')->nullable()->constrained('agent_documents')->nullOnDelete();
            $table->json('resultado')->nullable();
            $table->string('codigo_efetivacao_hash', 64)->nullable();
            $table->timestamp('efetivado_at')->nullable();
            $table->timestamp('desfeito_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'ref_cliente']);
        });

        Schema::create('agent_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('agent_batches')->cascadeOnDelete();
            $table->string('ref', 100);
            $table->string('acao', 20);
            $table->string('descricao');
            $table->unsignedBigInteger('valor_centavos');
            $table->date('data');
            $table->foreignId('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignId('card_id')->nullable()->constrained('cards')->nullOnDelete();
            $table->foreignId('to_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->foreignId('budget_id')->nullable()->constrained('budgets')->nullOnDelete();
            // Campos que só valem para algumas ações (pagamento, vencimento, parcelas, crédito).
            $table->json('dados')->nullable();
            $table->json('origem')->nullable();
            $table->boolean('selecionada')->default(true);
            $table->boolean('revisar')->default(false);
            $table->string('motivo_revisao', 40)->nullable();
            $table->json('candidatos')->nullable();
            $table->timestamp('editado_pelo_usuario_at')->nullable();
            $table->json('resultado')->nullable();
            $table->timestamps();

            $table->unique(['batch_id', 'ref']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('agent_batch_item_id')->nullable()->constrained('agent_batch_items')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('agent_batch_item_id');
        });

        Schema::dropIfExists('agent_batch_items');
        Schema::dropIfExists('agent_batches');
    }
};
