<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Sem FK: o registro sobrevive à revogação do token.
            $table->unsignedBigInteger('token_id')->nullable();
            $table->string('token_name')->nullable();
            $table->string('operation', 100);
            $table->string('target', 100)->nullable();
            $table->unsignedSmallInteger('http_status');
            $table->json('counts')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
        });

        Schema::create('agent_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('sha256', 64);
            $table->string('original_name');
            $table->string('type', 10);
            $table->unsignedInteger('size');
            $table->string('storage_path');
            $table->timestamps();

            $table->unique(['user_id', 'sha256']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_documents');
        Schema::dropIfExists('agent_operations');
    }
};
