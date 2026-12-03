<?php

namespace Tests\Feature;

use App\Models\Conta;
use App\Models\Transacao;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class ContaErroInternoTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function falha_ao_criar_conta_nao_expoe_a_mensagem_da_excecao(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);
        Transacao::creating(fn () => throw new RuntimeException('SQLSTATE detalhe interno'));

        $this->postJson('/api/contas/criar', [
            'name' => 'Nova', 'type' => 'INCOME', 'currency' => 'BRL',
        ])->assertStatus(500)
            ->assertJsonPath('message', 'Não foi possível salvar a conta.');

        $this->assertSame(0, Conta::count());
    }
}
