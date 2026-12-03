<?php

namespace Tests\Feature;

use App\Actions\Cartoes\CriarDespesaCartao;
use App\Actions\CriarRecorrenciaTransacao;
use App\Models\Cartao;
use App\Models\Conta;
use App\Models\Transacao;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DashboardDespesasFuturasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-10 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function separa_pago_e_a_pagar_sem_contar_nada_duas_vezes(): void
    {
        $conta = Conta::factory()->create();
        Sanctum::actingAs($conta->user, ['*']);

        $cartao = Cartao::create([
            'user_id' => $conta->user_id, 'account_id' => $conta->id,
            'name' => 'Nubank', 'closing_day' => 10, 'due_day' => 20, 'active' => true,
        ]);

        // R$ 1.200 em 4x: faturas de 20/10, 20/11, 20/12 e 20/01 (a última fica fora do horizonte).
        CriarDespesaCartao::executar($conta->user_id, $cartao, [
            'description' => 'Notebook', 'amount' => 1200, 'accrual_date' => '2026-10-05', 'installment_total' => 4,
        ]);
        // Compra à vista no cartão.
        CriarDespesaCartao::executar($conta->user_id, $cartao, [
            'description' => 'Mercado', 'amount' => 200, 'accrual_date' => '2026-10-06',
        ]);
        // Avulsa pendente.
        Transacao::create([
            'user_id' => $conta->user_id, 'account_id' => $conta->id, 'type' => 'EXPENSE',
            'amount' => 50, 'status' => 'PENDING', 'due_date' => '2026-10-25', 'description' => 'Dentista',
        ]);
        // Já paga neste mês: entra como "pago".
        Transacao::create([
            'user_id' => $conta->user_id, 'account_id' => $conta->id, 'type' => 'EXPENSE',
            'amount' => 999, 'status' => 'PAID', 'date' => '2026-10-02', 'description' => 'Paga',
        ]);
        // Paga em mês anterior: fora do período.
        Transacao::create([
            'user_id' => $conta->user_id, 'account_id' => $conta->id, 'type' => 'EXPENSE',
            'amount' => 777, 'status' => 'PAID', 'date' => '2026-09-20', 'description' => 'Antiga',
        ]);
        // Receita pendente: não é despesa.
        Transacao::create([
            'user_id' => $conta->user_id, 'account_id' => $conta->id, 'type' => 'INCOME',
            'amount' => 5000, 'status' => 'PENDING', 'due_date' => '2026-10-25', 'description' => 'Salário',
        ]);
        // Aluguel: 15/10, 15/11, 15/12.
        CriarRecorrenciaTransacao::executar($conta->user_id, [
            'account_id' => $conta->id, 'default_status' => 'PENDING', 'type' => 'EXPENSE',
            'description' => 'Aluguel', 'amount' => 1200, 'frequency' => 'MONTHLY',
            'interval' => 1, 'day_of_month' => 15, 'start_date' => '2026-10-15',
        ]);

        $r = $this->getJson('/api/dashboard/despesas-futuras?data_final=2026-12-31')->assertOk();

        $r->assertJsonPath('pago', 999);
        $r->assertJsonPath('a_pagar', 900 + 200 + 50 + 3600);
        $r->assertJsonPath('total', 999 + 900 + 200 + 50 + 3600);
        $r->assertJsonPath('origens.cartao.a_pagar', 1100);
        $r->assertJsonPath('origens.conta.a_pagar', 3650);
        $r->assertJsonPath('origens.conta.recorrentes_a_pagar', 3600);
        $r->assertJsonPath('origens.conta.pago', 999);
        $r->assertJsonCount(3, 'meses');
        $r->assertJsonCount(3, 'faturas');
    }

    #[Test]
    public function fonte_separa_o_ja_lancado_das_recorrencias_ainda_nao_lancadas(): void
    {
        $conta = Conta::factory()->create();
        Sanctum::actingAs($conta->user, ['*']);

        Transacao::create([
            'user_id' => $conta->user_id, 'account_id' => $conta->id, 'type' => 'EXPENSE',
            'amount' => 50, 'status' => 'PENDING', 'due_date' => '2026-10-25', 'description' => 'Dentista',
        ]);
        Transacao::create([
            'user_id' => $conta->user_id, 'account_id' => $conta->id, 'type' => 'EXPENSE',
            'amount' => 999, 'status' => 'PAID', 'date' => '2026-10-02', 'description' => 'Paga',
        ]);
        // Aluguel 15/10 (já gerado e pendente), 15/11 e 15/12 (ainda não lançados).
        CriarRecorrenciaTransacao::executar($conta->user_id, [
            'account_id' => $conta->id, 'default_status' => 'PENDING', 'type' => 'EXPENSE',
            'description' => 'Aluguel', 'amount' => 1200, 'frequency' => 'MONTHLY',
            'interval' => 1, 'day_of_month' => 9, 'start_date' => '2026-10-09',
        ]);
        (new \App\Actions\GerarTransacoesRecorrentes())->executar(Carbon::parse('2026-10-10'));

        $base = '/api/dashboard/despesas-futuras?data_final=2026-12-31';

        // Lançadas: a avulsa + o aluguel de outubro (já gerado) + o que já foi pago. Nenhuma previsão.
        $r = $this->getJson($base . '&fonte=LANCADAS')->assertOk();
        $r->assertJsonPath('a_pagar', 50 + 1200);
        $r->assertJsonPath('pago', 999);

        // Recorrências: só novembro e dezembro, que ainda não foram lançados; outubro NÃO repete.
        $r = $this->getJson($base . '&fonte=RECORRENCIAS')->assertOk();
        $r->assertJsonPath('a_pagar', 2400);
        $r->assertJsonPath('pago', 0);

        // Juntas, fecham com o total sem contar nada duas vezes.
        $r = $this->getJson($base . '&fonte=TODAS')->assertOk();
        $r->assertJsonPath('a_pagar', 50 + 1200 + 2400);
    }

    #[Test]
    public function fatura_paga_vira_pago_e_sai_do_a_pagar(): void
    {
        $conta = Conta::factory()->create();
        Sanctum::actingAs($conta->user, ['*']);

        $cartao = Cartao::create([
            'user_id' => $conta->user_id, 'account_id' => $conta->id,
            'name' => 'Nubank', 'closing_day' => 10, 'due_day' => 20, 'active' => true,
        ]);

        CriarDespesaCartao::executar($conta->user_id, $cartao, [
            'description' => 'Mercado', 'amount' => 200, 'accrual_date' => '2026-10-06',
        ]);

        $faturaId = Transacao::where('description', 'Mercado')->value('invoice_id');
        $this->postJson("/api/faturas/{$faturaId}/pagar", ['date' => '2026-10-09'])->assertOk();

        $r = $this->getJson('/api/dashboard/despesas-futuras?data_final=2026-12-31')->assertOk();

        $r->assertJsonPath('pago', 200);
        $r->assertJsonPath('a_pagar', 0);
        $r->assertJsonPath('origens.cartao.pago', 200);
        $r->assertJsonCount(1, 'faturas');
        $r->assertJsonPath('faturas.0.pago', 200);
        $r->assertJsonPath('faturas.0.a_pagar', 0);
    }

    #[Test]
    public function exige_data_final_futura(): void
    {
        $conta = Conta::factory()->create();
        Sanctum::actingAs($conta->user, ['*']);

        $this->getJson('/api/dashboard/despesas-futuras')->assertStatus(422);
        $this->getJson('/api/dashboard/despesas-futuras?data_final=2026-01-01')->assertStatus(422);
    }
}
