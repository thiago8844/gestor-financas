<?php

namespace Tests\Feature;

use App\Actions\Notificacoes\GerarNotificacoes;
use App\Enums\TransactionStatus;
use App\Models\Conta;
use App\Models\Transacao;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReceitaPendenteTest extends TestCase
{
    use RefreshDatabase;

    private function payload(Conta $conta, array $extra = []): array
    {
        return [
            'account_id' => $conta->id,
            'type' => 'INCOME',
            'description' => 'Freela',
            'amount' => 300,
            'status' => 'PENDING',
            'date' => '',
            'due_date' => now()->addDays(5)->format('Y-m-d\TH:i'),
            ...$extra,
        ];
    }

    #[Test]
    public function lanca_receita_pendente_e_avisa_so_depois_da_data_prevista(): void
    {
        $conta = Conta::factory()->create();

        $this->actingAs(User::find($conta->user_id))
            ->postJson('/api/transacoes/criar', $this->payload($conta))
            ->assertCreated();

        $receita = Transacao::where('description', 'Freela')->firstOrFail();
        $this->assertSame(TransactionStatus::PENDING, $receita->status);
        $this->assertNull($receita->date);

        (new GerarNotificacoes())->executar();
        $this->assertDatabaseMissing('notifications', ['type' => 'receita_atrasada']);

        $this->travel(6)->days();
        (new GerarNotificacoes())->executar();
        $this->assertDatabaseHas('notifications', [
            'type' => 'receita_atrasada',
            'action_url' => "/receitas/editar/{$receita->id}",
        ]);
    }

    #[Test]
    public function receita_pendente_exige_data_prevista(): void
    {
        $conta = Conta::factory()->create();

        $this->actingAs(User::find($conta->user_id))
            ->postJson('/api/transacoes/criar', $this->payload($conta, ['due_date' => '']))
            ->assertJsonValidationErrors('due_date');
    }

    #[Test]
    public function receita_marcada_como_recebida_para_de_avisar(): void
    {
        $conta = Conta::factory()->create();
        $usuario = User::find($conta->user_id);
        $atrasada = $this->payload($conta, ['due_date' => now()->subDays(2)->format('Y-m-d\TH:i')]);

        $this->actingAs($usuario)->postJson('/api/transacoes/criar', $atrasada)->assertCreated();
        $receita = Transacao::where('description', 'Freela')->firstOrFail();

        $this->actingAs($usuario)
            ->putJson("/api/transacoes/atualizar/{$receita->id}", [
                ...$atrasada,
                'status' => 'PAID',
                'date' => now()->format('Y-m-d\TH:i'),
            ])
            ->assertOk();

        (new GerarNotificacoes())->executar();

        $this->assertSame(TransactionStatus::PAID, $receita->fresh()->status);
        $this->assertDatabaseMissing('notifications', ['type' => 'receita_atrasada']);
    }
}
