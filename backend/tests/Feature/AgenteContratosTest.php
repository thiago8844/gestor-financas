<?php

namespace Tests\Feature;

use App\Models\Cartao;
use App\Models\Conta;
use App\Models\Emprestimo;
use App\Models\EmprestimoParcela;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Models\RecorrenciaTransacao;
use App\Models\Transacao;
use App\Models\User;
use App\Support\Agente\Habilidades;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AgenteContratosTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/agente/v1';

    private Conta $conta;
    private int $lotes = 0;
    private int $linhas = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-10-25 12:00:00');
        $this->conta = Conta::factory()->create();
        $this->comoAgente();
    }

    private function comoAgente(): void
    {
        Sanctum::actingAs($this->conta->user, [Habilidades::LER, Habilidades::RASCUNHO, Habilidades::EFETIVAR]);
    }

    private function abrir(): int
    {
        return $this->postJson(self::BASE . '/lotes', ['ref_cliente' => 'contratos-' . ++$this->lotes, 'tipo' => 'CONTRATOS'])
            ->assertCreated()->json('data.id');
    }

    private function salvar(int $lote, array ...$itens)
    {
        $itens = array_map(fn (array $i) => ['ref' => 'i' . ++$this->linhas, ...$i], $itens);

        return $this->putJson(self::BASE . "/lotes/{$lote}/itens", ['versao' => LoteAgente::find($lote)->versao, 'itens' => $itens]);
    }

    private function previa(int $lote): array
    {
        return $this->postJson(self::BASE . "/lotes/{$lote}/previa")->assertOk()->json();
    }

    private function efetivar(int $lote)
    {
        $previa = $this->previa($lote);
        $this->assertSame([], $previa['bloqueios']);

        return $this->postJson(self::BASE . "/lotes/{$lote}/efetivar", [
            'versao' => $previa['versao'], 'codigo_confirmacao' => $previa['codigo_confirmacao'],
        ]);
    }

    private function aplicar(array ...$itens): int
    {
        $lote = $this->abrir();
        $this->salvar($lote, ...$itens)->assertOk();
        $this->efetivar($lote)->assertOk();

        return $lote;
    }

    private function desfazer(int $lote)
    {
        return $this->postJson(self::BASE . "/lotes/{$lote}/desfazer");
    }

    private function aluguel(array $extra = []): array
    {
        return [
            'acao' => 'CRIAR_RECORRENCIA', 'descricao' => 'Aluguel', 'natureza' => 'DESPESA', 'valor_centavos' => 150000,
            'conta_id' => $this->conta->id, 'pago' => false, 'frequencia' => 'MENSAL', 'data' => '2026-11-05', ...$extra,
        ];
    }

    private function price(array $extra = []): array
    {
        return [
            'acao' => 'CRIAR_EMPRESTIMO', 'direcao' => 'TOMADO', 'contraparte' => 'Banco X', 'valor_centavos' => 1200000,
            'data' => '2026-10-20', 'tipo_juros' => 'COMPOSTO', 'taxa' => 2, 'modalidade' => 'PRICE', 'parcelas' => 12,
            'primeiro_vencimento' => '2026-11-20', 'conta_id' => $this->conta->id, 'movimentar_conta' => true, ...$extra,
        ];
    }

    private function juros(array $extra = []): array
    {
        return $this->price(['modalidade' => 'SAC', 'tipo_juros' => 'SEM_JUROS', 'taxa' => null, 'movimentar_conta' => false, ...$extra]);
    }

    #[Test]
    public function nomes_das_acoes_cabem_na_coluna(): void
    {
        foreach (ItemLoteAgente::ACOES_CONTRATOS as $acao) {
            $this->assertLessThanOrEqual(20, strlen($acao), $acao);
        }
    }

    #[Test]
    public function cria_recorrencia_com_previa_que_nao_grava_e_desfaz(): void
    {
        $lote = $this->abrir();
        $this->salvar($lote, $this->aluguel())->assertOk()->assertJsonPath('refs_para_revisar', []);

        $previa = $this->previa($lote);
        $this->assertTrue($previa['operacoes'][0]['ok']);
        $this->assertSame(['2026-11-05', '2026-12-05'], array_slice($previa['operacoes'][0]['proximas_ocorrencias'], 0, 2));
        $this->assertSame(0, RecorrenciaTransacao::count());

        $this->efetivar($lote)->assertOk()->assertJsonStructure(['operacoes' => [['ref', 'recorrencia_id', 'texto']]]);
        $recorrencia = RecorrenciaTransacao::sole();
        $this->assertSame(5, $recorrencia->day_of_month);
        $this->assertSame('2026-11-05', $recorrencia->next_run_date->toDateString());
        $this->assertSame(0, Transacao::count());

        $this->desfazer($lote)->assertOk();
        $this->assertSame(0, RecorrenciaTransacao::count());
    }

    #[Test]
    public function inicio_no_passado_exige_decidir_sobre_as_atrasadas(): void
    {
        $lote = $this->abrir();
        $this->salvar($lote, $this->aluguel(['data' => '2026-08-05']))
            ->assertStatus(422)->assertJsonPath('codigo', 'ITEM_INVALIDO')->assertJsonStructure(['erros' => ['retroativo']]);

        $this->salvar($lote, $this->aluguel(['data' => '2026-08-05', 'retroativo' => false]))->assertOk();
        $this->efetivar($lote)->assertOk()->assertJsonPath('lancamentos', 0);

        $this->assertSame('2026-11-05', RecorrenciaTransacao::sole()->next_run_date->toDateString());
    }

    #[Test]
    public function retroativo_lanca_as_atrasadas_e_desfazer_apaga_tudo(): void
    {
        $lote = $this->abrir();
        $this->salvar($lote, $this->aluguel(['data' => '2026-08-05', 'retroativo' => true, 'pago' => true]))->assertOk();

        $previa = $this->previa($lote);
        $this->assertSame(3, $previa['lancamentos_criados']);
        $this->assertSame(-450000, $previa['contas'][0]['saldo_depois_centavos'] - $previa['contas'][0]['saldo_atual_centavos']);
        $this->assertSame(0, Transacao::count());

        $this->efetivar($lote)->assertOk()->assertJsonPath('lancamentos', 3);
        $this->assertSame(3, Transacao::whereNotNull('agent_batch_item_id')->count());
        $this->assertSame('2026-11-05', RecorrenciaTransacao::sole()->next_run_date->toDateString());

        $this->assertDatabaseHas('notifications', ['type' => 'recorrencia_lancada']);

        $this->desfazer($lote)->assertOk()->assertJsonPath('removidos', 3);
        $this->assertDatabaseMissing('notifications', ['type' => 'recorrencia_lancada']);
        $this->assertSame(0, Transacao::count());
        $this->assertSame(0, RecorrenciaTransacao::count());
    }

    #[Test]
    public function atrasada_ja_lancada_a_mao_vira_duvida_e_vincular_evita_a_copia(): void
    {
        $manual = Transacao::create([
            'user_id' => $this->conta->user_id, 'account_id' => $this->conta->id, 'type' => 'EXPENSE', 'status' => 'PAID',
            'amount' => 1500, 'description' => 'aluguel agosto', 'date' => '2026-08-06',
        ]);
        $lote = $this->abrir();
        $this->salvar($lote, $this->aluguel(['data' => '2026-08-05', 'retroativo' => true]))
            ->assertOk()->assertJsonCount(1, 'refs_para_revisar');
        $item = ItemLoteAgente::sole();
        $this->assertSame('POSSIVEL_DUPLICATA', $item->motivo_revisao);
        $this->assertSame($manual->id, $item->candidatos[0]['id']);

        $this->salvar($lote, ['ref' => $item->ref, 'lancamento_ids' => [$manual->id]])->assertOk()->assertJsonPath('refs_para_revisar', []);
        $this->efetivar($lote)->assertOk()->assertJsonPath('lancamentos', 2);
        $this->assertSame(RecorrenciaTransacao::sole()->id, $manual->fresh()->recurring_transaction_id);

        // Desfazer solta o que só foi vinculado e apaga o que foi gerado.
        $this->desfazer($lote)->assertOk()->assertJsonPath('removidos', 2);
        $this->assertNull($manual->fresh()->recurring_transaction_id);
        $this->assertSame(1, Transacao::count());
    }

    #[Test]
    public function recorrencia_no_cartao_lanca_na_fatura(): void
    {
        $cartao = Cartao::create([
            'user_id' => $this->conta->user_id, 'account_id' => $this->conta->id,
            'name' => 'Cartão', 'closing_day' => 30, 'due_day' => 10, 'active' => true,
        ]);
        $item = $this->aluguel(['conta_id' => null, 'pago' => null, 'cartao_id' => $cartao->id, 'data' => '2026-10-10', 'retroativo' => true]);

        $lote = $this->abrir();
        $this->salvar($lote, $item)->assertOk();
        $previa = $this->previa($lote);
        $this->assertSame('2026-11', $previa['cartoes'][0]['fatura']);
        $this->assertSame([], $previa['contas']);

        $this->efetivar($lote)->assertOk()->assertJsonPath('lancamentos', 1);
        $this->assertNotNull(Transacao::sole()->invoice_id);
        $this->desfazer($lote)->assertOk();
        $this->assertSame(0, Transacao::count());
    }

    #[Test]
    public function edita_pausa_reativa_e_desfaz_na_ordem(): void
    {
        $this->aplicar($this->aluguel());
        $r = RecorrenciaTransacao::sole();

        $edicao = $this->aplicar(['acao' => 'EDITAR_RECORRENCIA', 'recorrencia_id' => $r->id, 'valor_centavos' => 160000, 'dia_mes' => 10]);
        $this->assertEquals(1600, $r->fresh()->amount);
        $this->assertSame('Aluguel', $r->fresh()->description);
        $this->assertSame('2026-11-10', $r->fresh()->next_run_date->toDateString());

        $pausa = $this->aplicar(['acao' => 'PAUSAR_RECORRENCIA', 'recorrencia_id' => $r->id]);
        $this->assertFalse($r->fresh()->active);

        // A edição não é mais a última mudança.
        $this->desfazer($edicao)->assertStatus(409)->assertJsonPath('codigo', 'LANCAMENTO_ALTERADO');
        $this->desfazer($pausa)->assertOk();
        $this->assertTrue($r->fresh()->active);
        $this->desfazer($edicao)->assertOk();
        $this->assertEquals(1500, $r->fresh()->amount);
        $this->assertSame('2026-11-05', $r->fresh()->next_run_date->toDateString());

        $lote = $this->abrir();
        $this->salvar($lote, ['acao' => 'REATIVAR_RECORRENCIA', 'recorrencia_id' => $r->id])->assertOk();
        $previa = $this->previa($lote);
        $this->assertFalse($previa['operacoes'][0]['ok']);
        $this->assertNull($previa['codigo_confirmacao']);
    }

    #[Test]
    public function lanca_as_ocorrencias_vencidas_de_uma_recorrencia_e_desfaz(): void
    {
        $this->aplicar($this->aluguel());
        $id = RecorrenciaTransacao::sole()->id;
        // A rotina diária não rodou: duas ocorrências ficaram para trás.
        $this->travelTo('2026-12-10 12:00:00');
        $this->getJson(self::BASE . '/recorrencias')->assertOk()->assertJsonPath('data.0.a_lancar', 2);

        $lote = $this->aplicar(['acao' => 'LANCAR_RECORRENCIA', 'recorrencia_id' => $id]);
        $this->assertSame(['2026-11-05', '2026-12-05'], Transacao::orderBy('id')->get()->map(fn ($t) => $t->due_date->toDateString())->all());
        $this->assertSame('2027-01-05', RecorrenciaTransacao::sole()->next_run_date->toDateString());
        $this->assertDatabaseMissing('notifications', ['type' => 'recorrencia_lancada']);

        $this->desfazer($lote)->assertOk()->assertJsonPath('removidos', 2);
        $this->assertSame(0, Transacao::count());
        $this->assertSame('2026-11-05', RecorrenciaTransacao::sole()->next_run_date->toDateString());
    }

    #[Test]
    public function adianta_a_proxima_ocorrencia_com_valor_e_situacao(): void
    {
        $this->aplicar($this->aluguel(['pago' => true]));
        $id = RecorrenciaTransacao::sole()->id;
        $item = ['acao' => 'LANCAR_RECORRENCIA', 'recorrencia_id' => $id];
        $recusa = function (array $extra, string $trecho) use ($item) {
            $lote = $this->abrir();
            $this->salvar($lote, [...$item, ...$extra])->assertOk();
            $this->assertStringContainsString($trecho, $this->previa($lote)['operacoes'][0]['texto']);
        };

        $recusa([], 'a próxima é em 05/11/2026');
        $recusa(['data' => '2026-11-05'], 'informe pago');
        $recusa(['data' => '2026-12-05', 'pago' => false], 'uma ocorrência por vez');

        $this->aplicar([...$item, 'data' => '2026-11-05', 'pago' => true, 'valor_centavos' => 155000]);
        $lancamento = Transacao::sole();
        $this->assertSame(
            ['PAID', '2026-10-25', '2026-11-05'],
            [$lancamento->status->value, $lancamento->date->toDateString(), $lancamento->due_date->toDateString()],
        );
        $this->assertEquals(1550, $lancamento->amount);
        $this->assertEquals(1500, RecorrenciaTransacao::sole()->amount);
        $this->assertSame('2026-12-05', RecorrenciaTransacao::sole()->next_run_date->toDateString());
    }

    #[Test]
    public function lancar_ocorrencia_ja_paga_a_mao_vira_duvida(): void
    {
        $this->aplicar($this->aluguel());
        Transacao::create([
            'user_id' => $this->conta->user_id, 'account_id' => $this->conta->id, 'type' => 'EXPENSE', 'status' => 'PAID',
            'amount' => 1500, 'description' => 'aluguel', 'date' => '2026-11-04',
        ]);

        $lote = $this->abrir();
        $this->salvar($lote, ['acao' => 'LANCAR_RECORRENCIA', 'recorrencia_id' => RecorrenciaTransacao::sole()->id, 'data' => '2026-11-05'])
            ->assertOk()->assertJsonCount(1, 'refs_para_revisar');
    }

    #[Test]
    public function registra_emprestimo_com_o_cronograma_da_tela_e_desfaz(): void
    {
        $simulado = $this->postJson(self::BASE . '/emprestimos/simular', array_diff_key($this->price(), array_flip(['acao', 'contraparte', 'direcao'])))
            ->assertOk()->json();
        $this->assertCount(12, $simulado['parcelas']);
        $this->assertSame(0, Emprestimo::count());

        $lote = $this->abrir();
        $this->salvar($lote, $this->price())->assertOk();
        $previa = $this->previa($lote);
        $this->assertSame(1200000, $previa['contas'][0]['entradas_centavos']);
        $this->assertSame($simulado['total_a_pagar_centavos'], $previa['operacoes'][0]['cronograma']['a_pagar_centavos']);
        $this->assertSame(0, Emprestimo::count());

        $this->efetivar($lote)->assertOk()->assertJsonPath('lancamentos', 1);
        $this->assertSame(12, EmprestimoParcela::count());
        $this->desfazer($lote)->assertOk();
        $this->assertSame([0, 0, 0], [Emprestimo::count(), EmprestimoParcela::count(), Transacao::count()]);
    }

    #[Test]
    public function contrato_antigo_entra_com_parcelas_ja_pagas(): void
    {
        $this->aplicar($this->juros(['data' => '2026-06-20', 'primeiro_vencimento' => '2026-07-20', 'parcelas_pagas' => 3]));

        $this->assertSame(3, EmprestimoParcela::where('status', 'PAGA')->count());
        $this->assertSame(['2026-07-20', '2026-08-20', '2026-09-20'], Transacao::orderBy('id')->get()->map(fn ($t) => $t->date->toDateString())->all());

        $lote = $this->abrir();
        $this->salvar($lote, $this->juros(['contraparte' => 'Outro', 'parcelas_pagas' => 1]))->assertStatus(422);
    }

    #[Test]
    public function emprestimo_repetido_e_pagamento_ja_no_extrato_viram_duvida(): void
    {
        $this->aplicar($this->price(['movimentar_conta' => false]));

        $lote = $this->abrir();
        $this->salvar($lote, $this->price(['movimentar_conta' => false]))->assertOk()->assertJsonCount(1, 'refs_para_revisar');
        $this->assertFalse(ItemLoteAgente::latest('id')->first()->selecionada);

        $parcela = EmprestimoParcela::where('number', 1)->first();
        Transacao::create([
            'user_id' => $this->conta->user_id, 'account_id' => $this->conta->id, 'type' => 'EXPENSE', 'status' => 'PAID',
            'amount' => $parcela->expected_amount, 'description' => 'DEB BANCO X', 'date' => '2026-10-24',
        ]);
        $pagamento = $this->abrir();
        $this->salvar($pagamento, ['acao' => 'BAIXAR_PARCELA', 'emprestimo_id' => $parcela->loan_id, 'parcela' => 1, 'data' => '2026-10-25'])
            ->assertOk()->assertJsonCount(1, 'refs_para_revisar');
    }

    #[Test]
    public function baixa_parcial_total_reversao_e_nao_paga(): void
    {
        $this->aplicar($this->juros());
        $emprestimo = Emprestimo::sole();
        $base = ['emprestimo_id' => $emprestimo->id, 'parcela' => 1];

        $parcial = $this->aplicar(['acao' => 'BAIXAR_PARCELA', 'valor_centavos' => 40000, 'data' => '2026-10-25', ...$base]);
        $this->assertSame('PARCIAL', $emprestimo->parcelas()->first()->status->value);

        // Sem valor: o que falta.
        $resto = $this->aplicar(['acao' => 'BAIXAR_PARCELA', 'data' => '2026-10-25', ...$base]);
        $this->assertSame(60000, ItemLoteAgente::latest('id')->first()->valor_centavos);
        $this->assertSame('PAGA', $emprestimo->parcelas()->first()->status->value);

        $reversao = $this->abrir();
        $this->salvar($reversao, ['acao' => 'REVERTER_BAIXA', ...$base])->assertOk()->assertJsonCount(1, 'refs_para_revisar');
        $ref = ItemLoteAgente::latest('id')->first()->ref;
        $this->salvar($reversao, ['ref' => $ref, 'decisao' => 'IMPORTAR'])->assertOk();
        $this->efetivar($reversao)->assertOk()->assertJsonPath('apagados', 2);
        $this->assertSame(0, Transacao::count());

        // Desfazer a reversão devolve os mesmos lançamentos; depois dá para desfazer as baixas.
        $this->desfazer($reversao)->assertOk();
        $this->assertSame(2, Transacao::whereNotNull('loan_installment_id')->count());
        $this->desfazer($resto)->assertOk();
        $this->desfazer($parcial)->assertOk();
        $this->assertSame(0, Transacao::count());
        $this->assertSame('PREVISTA', $emprestimo->parcelas()->first()->status->value);

        $ocorrencia = $this->aplicar(['acao' => 'PARCELA_NAO_PAGA', 'nota' => 'sem saldo', ...$base]);
        $this->assertTrue($emprestimo->eventos()->where('type', 'parcela_nao_paga')->exists());
        $this->desfazer($ocorrencia)->assertOk();
        $this->assertFalse($emprestimo->eventos()->where('type', 'parcela_nao_paga')->exists());
    }

    #[Test]
    public function amortiza_aumenta_encerra_cancela_e_desfaz(): void
    {
        $this->aplicar($this->price(['modalidade' => 'JUROS_PERIODICOS', 'tipo_juros' => 'SIMPLES', 'parcelas' => null]));
        $emprestimo = Emprestimo::sole();
        $alvo = ['emprestimo_id' => $emprestimo->id];
        $estado = fn () => [
            (string) $emprestimo->fresh()->principal, $emprestimo->fresh()->installments, $emprestimo->fresh()->status->value,
            EmprestimoParcela::orderBy('id')->get()->map(fn ($p) => [$p->id, $p->number, (string) $p->expected_amount, $p->status->value])->all(),
        ];
        $inicial = $estado();

        $this->postJson(self::BASE . '/emprestimos/simular', [...$alvo, 'tipo' => 'AMORTIZAR', 'valor_centavos' => 200000])
            ->assertOk()->assertJsonPath('saldo_depois_centavos', 1000000);
        $this->assertSame($inicial, $estado());

        $lote = $this->abrir();
        $this->salvar(
            $lote,
            ['acao' => 'AMORTIZAR', 'valor_centavos' => 200000, 'data' => '2026-10-25', ...$alvo],
            ['acao' => 'AUMENTAR', 'valor_centavos' => 50000, 'data' => '2026-10-25', 'movimentar_conta' => false, ...$alvo],
            ['acao' => 'ENCERRAR_EMPRESTIMO', 'data' => '2027-03-20', ...$alvo],
            ['acao' => 'CANCELAR_EMPRESTIMO', 'nota' => 'acordo', ...$alvo],
        )->assertOk();
        $this->efetivar($lote)->assertOk();
        $this->assertSame('CANCELADO', $emprestimo->fresh()->status->value);

        $this->desfazer($lote)->assertOk();
        $this->assertSame($inicial, $estado());
        $this->assertSame(1, Transacao::count());
    }

    #[Test]
    public function refaz_condicoes_so_sem_movimentacao(): void
    {
        $this->aplicar($this->price(['movimentar_conta' => false, 'observacoes' => 'contrato 1']));
        $id = Emprestimo::sole()->id;

        $lote = $this->aplicar($this->price(['acao' => 'REFAZER_EMPRESTIMO', 'emprestimo_id' => $id, 'parcelas' => 6, 'conta_id' => null, 'movimentar_conta' => false]));
        $this->assertSame(6, EmprestimoParcela::count());
        $this->assertSame('contrato 1', Emprestimo::sole()->notes);
        $this->desfazer($lote)->assertOk();
        $this->assertSame(12, EmprestimoParcela::count());

        $this->aplicar(['acao' => 'BAIXAR_PARCELA', 'emprestimo_id' => $id, 'parcela' => 1, 'data' => '2026-10-25']);
        $outro = $this->abrir();
        $this->salvar($outro, $this->price(['acao' => 'REFAZER_EMPRESTIMO', 'emprestimo_id' => $id, 'movimentar_conta' => false]))->assertOk();
        $this->assertFalse($this->previa($outro)['operacoes'][0]['ok']);
    }

    #[Test]
    public function recusa_campo_que_nao_se_aplica_e_dados_de_outro_usuario(): void
    {
        $lote = $this->abrir();
        $alheio = User::factory()->create();
        $deles = Conta::factory()->create(['user_id' => $alheio->id]);

        $this->salvar($lote, $this->aluguel(['conta_id' => $deles->id]))->assertStatus(422);
        $this->salvar($lote, $this->aluguel(['budget_id' => 1]))->assertStatus(422);
        $this->salvar($lote, ['acao' => 'DESPESA', 'descricao' => 'x', 'valor_centavos' => 1, 'data' => '2026-10-25'])->assertStatus(422);
        $this->salvar($lote, ['acao' => 'PAUSAR_RECORRENCIA', 'recorrencia_id' => 999])->assertStatus(422);
        $this->salvar($lote, $this->price(['movimentar_conta' => null]))->assertStatus(422);
        $this->salvar($lote, $this->price(['parcelas' => null]))->assertStatus(422);

        $this->aplicar($this->aluguel());
        $id = RecorrenciaTransacao::sole()->id;
        Sanctum::actingAs($alheio, [Habilidades::LER]);
        $this->getJson(self::BASE . "/recorrencias/{$id}")->assertNotFound();
        $this->getJson(self::BASE . '/recorrencias')->assertOk()->assertJsonCount(0, 'data');
    }

    #[Test]
    public function campos_de_contrato_nao_entram_em_lote_avulso(): void
    {
        $id = $this->postJson(self::BASE . '/lotes', ['ref_cliente' => 'avulso'])->assertCreated()->json('data.id');

        $this->salvar($id, [
            'acao' => 'DESPESA', 'descricao' => 'x', 'valor_centavos' => 1, 'data' => '2026-10-25',
            'conta_id' => $this->conta->id, 'pago' => true, 'recorrencia_id' => 1,
        ])->assertStatus(422);
    }

    #[Test]
    public function leitura_do_agente_e_tela_de_revisao(): void
    {
        $this->aplicar($this->aluguel());
        $this->aplicar($this->price(['movimentar_conta' => false]));

        $this->getJson(self::BASE . '/recorrencias')->assertOk()->assertJsonPath('data.0.valor_centavos', 150000);
        $this->getJson(self::BASE . '/recorrencias/' . RecorrenciaTransacao::sole()->id)
            ->assertOk()->assertJsonCount(6, 'proximas_ocorrencias');
        $this->getJson(self::BASE . '/emprestimos')->assertOk()->assertJsonPath('data.0.proxima_parcela.numero', 1);
        $this->getJson(self::BASE . '/emprestimos/' . Emprestimo::sole()->id)->assertOk()->assertJsonCount(12, 'parcelas');

        $lote = $this->abrir();
        $this->salvar($lote, ['acao' => 'BAIXAR_PARCELA', 'emprestimo_id' => Emprestimo::sole()->id, 'parcela' => 1, 'data' => '2026-10-25'])->assertOk();

        Sanctum::actingAs($this->conta->user, ['*']);
        $tela = $this->getJson("/api/lotes/{$lote}")->assertOk()->json();
        $this->assertContains('Parcela nº 1', $tela['itens'][0]['detalhes']);
        $this->assertTrue($tela['efeito']['operacoes'][0]['ok']);

        $this->patchJson("/api/lotes/{$lote}/itens/{$tela['itens'][0]['id']}", ['decisao' => 'IGNORAR'])->assertOk();
        $this->patchJson("/api/lotes/{$lote}/itens/{$tela['itens'][0]['id']}", ['decisao' => 'IMPORTAR'])->assertOk();
        $this->postJson("/api/lotes/{$lote}/efetivar", ['versao' => LoteAgente::find($lote)->versao])->assertOk();
        $this->postJson("/api/lotes/{$lote}/desfazer")->assertOk();
    }
}
