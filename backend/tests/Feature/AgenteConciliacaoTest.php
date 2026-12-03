<?php

namespace Tests\Feature;

use App\Enums\StatusConciliacao;
use App\Enums\StatusItemConciliacao;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\Cartao;
use App\Models\Categoria;
use App\Models\Conciliacao;
use App\Models\ConciliacaoItem;
use App\Models\Conta;
use App\Models\Fatura;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Models\Transacao;
use App\Support\Agente\Habilidades;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AgenteConciliacaoTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/agente/v1';

    private Conta $conta;
    private Categoria $categoria;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-09-25 12:00:00');
        Storage::fake('local');
        $this->conta = Conta::factory()->create(['role' => 'conta corrente']);
        $this->categoria = Categoria::create(['user_id' => $this->conta->user_id, 'name' => 'MERCADO']);
        $this->comoAgente();
    }

    private function comoAgente(): void
    {
        Sanctum::actingAs($this->conta->user, [Habilidades::LER, Habilidades::RASCUNHO, Habilidades::EFETIVAR]);
    }

    /** @param array<int, array{0: string, 1: float, 2: string}> $linhas [data, valor (negativo = saída), nome] */
    private function ofx(array $linhas, ?float $saldo = null): UploadedFile
    {
        $trns = '';

        foreach ($linhas as $i => [$data, $valor, $nome]) {
            $trns .= "<STMTTRN>\n<TRNTYPE>" . ($valor < 0 ? 'DEBIT' : 'CREDIT') . "\n<DTPOSTED>" . str_replace('-', '', $data) . "120000\n"
                . '<TRNAMT>' . number_format($valor, 2, '.', '') . "\n<FITID>F{$i}-" . str_replace('-', '', $data) . "\n<NAME>{$nome}\n</STMTTRN>\n";
        }

        $ledger = $saldo === null ? '' : "<LEDGERBAL>\n<BALAMT>" . number_format($saldo, 2, '.', '') . "\n<DTASOF>20260831\n</LEDGERBAL>\n";

        return UploadedFile::fake()->createWithContent('extrato.ofx', "OFXHEADER:100\nDATA:OFXSGML\nVERSION:102\nSECURITY:NONE\nENCODING:USASCII\n"
            . "CHARSET:1252\nCOMPRESSION:NONE\nOLDFILEUID:NONE\nNEWFILEUID:NONE\n\n<OFX>\n<BANKMSGSRSV1>\n<STMTTRNRS>\n<TRNUID>1\n"
            . "<STATUS>\n<CODE>0\n<SEVERITY>INFO\n</STATUS>\n<STMTRS>\n<CURDEF>BRL\n<BANKACCTFROM>\n<BANKID>0077\n<ACCTID>99887-6\n"
            . "<ACCTTYPE>CHECKING\n</BANKACCTFROM>\n<BANKTRANLIST>\n<DTSTART>20260801\n<DTEND>20260831\n{$trns}</BANKTRANLIST>\n{$ledger}"
            . "</STMTRS>\n</STMTTRNRS>\n</BANKMSGSRSV1>\n</OFX>\n");
    }

    private function abrir(array $linhas, ?float $saldo = null): array
    {
        return $this->post(self::BASE . '/conciliacoes', [
            'arquivo' => $this->ofx($linhas, $saldo), 'conta_id' => $this->conta->id, 'mes' => '2026-08',
        ], ['Accept' => 'application/json'])->assertSuccessful()->json();
    }

    private function salvar(int $id, array $itens, array $extra = [])
    {
        return $this->putJson(self::BASE . "/lotes/{$id}/itens", [
            'versao' => LoteAgente::find($id)->versao, 'itens' => $itens, ...$extra,
        ]);
    }

    private function previa(int $id): array
    {
        return $this->postJson(self::BASE . "/lotes/{$id}/previa")->assertOk()->json();
    }

    private function efetivar(int $id, ?array $previa = null)
    {
        $previa ??= $this->previa($id);

        return $this->postJson(self::BASE . "/lotes/{$id}/efetivar", [
            'versao' => $previa['versao'], 'codigo_confirmacao' => $previa['codigo_confirmacao'] ?? 'nenhum',
        ]);
    }

    private function linha(string $descricao): ConciliacaoItem
    {
        return ConciliacaoItem::where('description', 'like', "{$descricao}%")->orderBy('id')->firstOrFail();
    }

    private function item(string $ref): ItemLoteAgente
    {
        return ItemLoteAgente::where('ref', $ref)->firstOrFail();
    }

    private function lancamento(float $valor, string $data, string $descricao, array $extra = []): Transacao
    {
        return Transacao::create([
            'user_id' => $this->conta->user_id, 'account_id' => $this->conta->id, 'type' => TransactionType::EXPENSE,
            'amount' => $valor, 'description' => $descricao, 'status' => TransactionStatus::PAID, 'date' => $data, 'due_date' => $data,
            ...$extra,
        ]);
    }

    private function fatura(float ...$compras): Fatura
    {
        $cartao = Cartao::create([
            'user_id' => $this->conta->user_id, 'account_id' => $this->conta->id,
            'name' => 'Cartão', 'closing_day' => 30, 'due_day' => 10, 'active' => true,
        ]);
        $fatura = Fatura::create([
            'user_id' => $this->conta->user_id, 'card_id' => $cartao->id, 'reference_month' => '2026-08-01',
            'closing_date' => '2026-07-30', 'due_date' => '2026-08-10',
        ]);

        foreach ($compras as $valor) {
            $this->lancamento($valor, '2026-07-10', 'Compra', [
                'card_id' => $cartao->id, 'invoice_id' => $fatura->id, 'status' => TransactionStatus::PENDING,
                'date' => null, 'accrual_date' => '2026-07-10', 'due_date' => '2026-08-10',
            ]);
        }

        return $fatura;
    }

    private function lancar(string $ref, ConciliacaoItem $linha, array $extra = []): array
    {
        return ['ref' => $ref, 'acao' => 'LANCAR', 'linha_id' => $linha->id, 'category_id' => $this->categoria->id, ...$extra];
    }

    #[Test]
    public function abrir_vincula_o_que_e_seguro_devolve_a_revisao_e_reaproveita_o_rascunho(): void
    {
        $this->lancamento(80, '2026-08-05', 'Mercado');

        $aberto = $this->abrir([['2026-08-05', -80, 'Mercado'], ['2026-08-07', -25.5, 'Padaria']]);

        $this->assertSame('CONCILIACAO', $aberto['data']['tipo']);
        $this->assertSame(1, $aberto['conciliacao']['resumo']['conciliadas']);
        $this->assertSame([2550], array_column($aberto['conciliacao']['linhas_em_aberto'], 'valor_centavos'));

        $retomado = $this->postJson(self::BASE . '/conciliacoes', ['conciliacao_id' => $aberto['conciliacao']['id']])->assertOk();
        $retomado->assertJsonPath('data.id', $aberto['data']['id']);
        $this->assertSame(1, LoteAgente::count());
        $this->getJson(self::BASE . "/lotes/{$aberto['data']['id']}")->assertOk()->assertJsonPath('conciliacao.id', $aberto['conciliacao']['id']);
        $this->getJson(self::BASE . '/conciliacoes')->assertOk()->assertJsonCount(1, 'data');
    }

    #[Test]
    public function proposta_nao_grava_antes_de_efetivar_e_repetir_nao_duplica(): void
    {
        $id = $this->abrir([['2026-08-07', -25.5, 'Padaria']])['data']['id'];
        $this->salvar($id, [$this->lancar('p', $this->linha('Padaria'))])->assertOk()->assertJson(['refs_para_revisar' => []]);

        $previa = $this->previa($id);
        $this->assertTrue($previa['resolucoes'][0]['ok']);
        $this->assertSame(1, $previa['antes']['pendentes']);
        $this->assertSame(0, $previa['depois']['pendentes']);
        $this->assertSame(-2550, $previa['contas'][0]['saldo_depois_centavos']);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertSame(StatusItemConciliacao::PENDENTE, $this->linha('Padaria')->status);

        $this->efetivar($id, $previa)->assertOk()->assertJson(['lancamentos' => 1, 'finalizada' => false]);
        $this->efetivar($id, $previa)->assertOk();
        $this->assertDatabaseCount('transactions', 1);
        $this->assertSame(StatusItemConciliacao::CONCILIADO, $this->linha('Padaria')->status);
        $this->assertSame($this->item('p')->id, (int) Transacao::sole()->agent_batch_item_id);
        $this->postJson(self::BASE . "/lotes/{$id}/desfazer")->assertStatus(409)->assertJson(['codigo' => 'DESFAZER_PELA_TELA']);
    }

    #[Test]
    public function debito_da_fatura_paga_a_fatura_uma_vez_sem_despesa_nova(): void
    {
        $fatura = $this->fatura(100, 2.5);
        $id = $this->abrir([['2026-08-10', -102.5, 'PAGAMENTO FATURA CARTAO']])['data']['id'];
        $linha = $this->linha('PAGAMENTO');

        // Como despesa nova, o pagamento é barrado e o agente não consegue forçar.
        $this->salvar($id, [$this->lancar('x', $linha)])->assertOk()->assertJson(['refs_para_revisar' => ['x']]);
        $this->assertSame('PAGAMENTO_DE_FATURA', $this->item('x')->motivo_revisao);
        $this->salvar($id, [['ref' => 'x', 'decisao' => 'IMPORTAR']])->assertStatus(422)->assertJson(['codigo' => 'PAGAMENTO_DE_FATURA']);

        $this->salvar($id, [['ref' => 'x', 'acao' => 'PAGAR_FATURA', 'linha_id' => $linha->id, 'fatura_id' => $fatura->id, 'category_id' => null]])
            ->assertOk()->assertJson(['refs_para_revisar' => []]);
        $previa = $this->previa($id);
        $this->assertSame('Fatura paga e conciliada.', $previa['resolucoes'][0]['texto']);
        $this->assertFalse($fatura->fresh()->resumoValores()['paga']);

        $this->efetivar($id, $previa)->assertOk()->assertJson(['lancamentos' => 0]);
        $this->assertTrue($fatura->fresh()->resumoValores()['paga']);
        $this->assertDatabaseCount('transactions', 2);
    }

    #[Test]
    public function pagamento_com_valor_diferente_mostra_o_ajuste_antes_de_gravar(): void
    {
        $fatura = $this->fatura(100);
        $id = $this->abrir([['2026-08-10', -102.5, 'DEB AUTOMATICO']])['data']['id'];

        $this->salvar($id, [['ref' => 'f', 'acao' => 'PAGAR_FATURA', 'linha_id' => $this->linha('DEB')->id, 'fatura_id' => $fatura->id]])
            ->assertOk()->assertJson(['refs_para_revisar' => ['f']]);
        $this->assertSame('AJUSTE_NA_FATURA', $this->item('f')->motivo_revisao);
        $this->assertStringContainsString('R$ 2,50', $this->item('f')->candidatos[0]['descricao']);
        $this->assertNull($this->previa($id)['codigo_confirmacao']);

        $this->salvar($id, [['ref' => 'f', 'decisao' => 'IMPORTAR']])->assertOk();
        $this->efetivar($id)->assertOk()->assertJson(['lancamentos' => 1]);
        $this->assertSame(102.5, $fatura->fresh()->resumoValores()['total']);
        $this->assertSame('Ajuste da conciliação (faltava na fatura do app)', Transacao::where('amount', 2.5)->sole()->description);
    }

    #[Test]
    public function pagamento_parcial_pede_decisao(): void
    {
        $fatura = $this->fatura(100);
        $id = $this->abrir([['2026-08-10', -40, 'DEB AUTOMATICO']])['data']['id'];

        $this->salvar($id, [['ref' => 'f', 'acao' => 'PAGAR_FATURA', 'linha_id' => $this->linha('DEB')->id, 'fatura_id' => $fatura->id]])->assertOk();

        $this->assertSame('PAGAMENTO_PARCIAL', $this->item('f')->motivo_revisao);
        $this->assertDatabaseCount('invoices', 1);
    }

    #[Test]
    public function lancar_o_que_ja_esta_no_app_vira_duvida_com_a_chave_para_vincular(): void
    {
        $existente = $this->lancamento(60, '2026-08-10', 'Farmácia do centro');
        $id = $this->abrir([['2026-08-13', -60, 'COMPRA DROGARIA']])['data']['id'];
        $linha = $this->linha('COMPRA');

        $this->salvar($id, [$this->lancar('l', $linha)])->assertOk();
        $this->assertSame('POSSIVEL_DUPLICATA', $this->item('l')->motivo_revisao);
        $this->assertFalse($this->item('l')->selecionada);

        $this->salvar($id, [['ref' => 'l', 'acao' => 'VINCULAR', 'linha_id' => $linha->id, 'chave' => "t:{$existente->id}"]])
            ->assertOk()->assertJson(['refs_para_revisar' => []]);
        $this->salvar($id, [['ref' => 'l', 'decisao' => 'IMPORTAR']])->assertOk();
        $this->efetivar($id)->assertOk();
        $this->assertDatabaseCount('transactions', 1);
        $this->assertSame($linha->id, (int) $existente->fresh()->reconciliation_item_id);
    }

    #[Test]
    public function vincular_valor_diferente_so_com_ajuste_visivel(): void
    {
        $existente = $this->lancamento(59, '2026-08-10', 'Farmácia');
        $id = $this->abrir([['2026-08-10', -60, 'Farmácia']])['data']['id'];
        $proposta = ['ref' => 'v', 'acao' => 'VINCULAR', 'linha_id' => $this->linha('Farm')->id, 'chave' => "t:{$existente->id}"];

        $this->salvar($id, [$proposta])->assertOk();
        $this->assertSame('PROPOSTA_INVALIDA', $this->item('v')->motivo_revisao);

        $this->salvar($id, [[...$proposta, 'ajustar_valor' => true]])->assertOk();
        $this->assertSame('ALTERA_LANCAMENTO', $this->item('v')->motivo_revisao);
        $this->assertSame(59.0, (float) $existente->fresh()->amount);

        $this->salvar($id, [['ref' => 'v', 'decisao' => 'IMPORTAR']])->assertOk();
        $this->efetivar($id)->assertOk();
        $this->assertSame(60.0, (float) $existente->fresh()->amount);
    }

    #[Test]
    public function linhas_iguais_sao_duas_propostas_e_a_mesma_linha_duas_vezes_e_repeticao(): void
    {
        $id = $this->abrir([['2026-08-07', -10, 'PIX'], ['2026-08-07', -10, 'PIX']])['data']['id'];
        [$a, $b] = ConciliacaoItem::orderBy('id')->get()->all();

        $this->salvar($id, [$this->lancar('a', $a), $this->lancar('b', $b)])->assertOk()->assertJson(['refs_para_revisar' => []]);
        $this->salvar($id, [$this->lancar('c', $a)])->assertOk()->assertJson(['refs_para_revisar' => ['c']]);
        $this->assertSame('REPETIDO_NO_LOTE', $this->item('c')->motivo_revisao);
    }

    #[Test]
    public function linha_resolvida_na_tela_depois_da_previa_reabre_a_proposta(): void
    {
        $id = $this->abrir([['2026-08-07', -25.5, 'Padaria']])['data']['id'];
        $this->salvar($id, [$this->lancar('p', $this->linha('Padaria'))])->assertOk();
        $previa = $this->previa($id);
        $this->linha('Padaria')->update(['status' => StatusItemConciliacao::IGNORADO]);

        $this->efetivar($id, $previa)->assertStatus(409)->assertJson(['codigo' => 'HA_ITENS_PARA_REVISAR']);
        $this->assertSame('LINHA_JA_RESOLVIDA', $this->item('p')->motivo_revisao);
        $this->assertDatabaseCount('transactions', 0);
    }

    #[Test]
    public function diferenca_de_saldo_mantem_a_conciliacao_aberta_e_nada_e_gravado(): void
    {
        $id = $this->abrir([['2026-08-07', -25.5, 'Padaria']], saldo: -30)['data']['id'];
        $this->salvar($id, [$this->lancar('p', $this->linha('Padaria'))], ['finalizar' => true])->assertOk();

        $previa = $this->previa($id);
        $this->assertFalse($previa['pode_finalizar']);
        $this->assertSame(-450, $previa['depois']['diferenca_centavos']);
        $this->assertNull($previa['codigo_confirmacao']);
        $this->assertStringContainsString('observação', $previa['impedimento_finalizar']);

        // Mesmo com um código válido emitido antes de pedir o fechamento, o servidor recusa tudo.
        Sanctum::actingAs($this->conta->user, ['*']);
        $this->postJson("/api/lotes/{$id}/efetivar", ['versao' => LoteAgente::find($id)->versao])
            ->assertStatus(409)->assertJson(['codigo' => 'NAO_PODE_FINALIZAR']);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertSame(StatusConciliacao::ABERTA, Conciliacao::sole()->status);
    }

    #[Test]
    public function com_tudo_resolvido_e_saldo_batendo_finaliza_o_mes(): void
    {
        $so = $this->lancamento(15, '2026-08-20', 'Só no app');
        $outra = Conta::factory()->create(['user_id' => $this->conta->user_id]);
        $id = $this->abrir(
            [['2026-08-07', -25.5, 'Padaria'], ['2026-08-08', -100, 'TED POUPANCA'], ['2026-08-09', -3, 'TARIFA']],
            saldo: -140.5
        )['data']['id'];

        $this->salvar($id, [
            $this->lancar('p', $this->linha('Padaria')),
            ['ref' => 't', 'acao' => 'TRANSFERIR', 'linha_id' => $this->linha('TED')->id, 'conta_destino_id' => $outra->id],
            ['ref' => 'i', 'acao' => 'IGNORAR_LINHA', 'linha_id' => $this->linha('TARIFA')->id, 'nota' => 'Contestada no banco'],
            ['ref' => 'm', 'acao' => 'MANTER_SO_APP', 'chave' => "t:{$so->id}", 'nota' => 'Banco posta em setembro'],
        ], ['finalizar' => true])->assertOk()->assertJson(['refs_para_revisar' => []]);

        $previa = $this->previa($id);
        $this->assertTrue($previa['pode_finalizar'], (string) $previa['impedimento_finalizar']);
        $this->assertSame([], $previa['bloqueios']);
        $this->assertSame(StatusConciliacao::ABERTA, Conciliacao::sole()->status);

        $this->efetivar($id, $previa)->assertOk()->assertJson(['finalizada' => true, 'lancamentos' => 3]);
        $this->assertSame(StatusConciliacao::FINALIZADA, Conciliacao::sole()->status);
        $this->postJson(self::BASE . '/conciliacoes', ['conciliacao_id' => Conciliacao::sole()->id])
            ->assertStatus(409)->assertJson(['codigo' => 'CONCILIACAO_FINALIZADA']);
    }

    #[Test]
    public function ignorar_exige_motivo_e_ids_alheios_sao_recusados(): void
    {
        $id = $this->abrir([['2026-08-07', -25.5, 'Padaria']])['data']['id'];
        $linha = $this->linha('Padaria');
        $alheia = Conta::factory()->create();

        $this->salvar($id, [['ref' => 'i', 'acao' => 'IGNORAR_LINHA', 'linha_id' => $linha->id]])->assertStatus(422)->assertJson(['codigo' => 'ITEM_INVALIDO']);
        $this->salvar($id, [['ref' => 't', 'acao' => 'TRANSFERIR', 'linha_id' => $linha->id, 'conta_destino_id' => $alheia->id]])->assertStatus(422);
        $this->salvar($id, [['ref' => 'f', 'acao' => 'PAGAR_FATURA', 'linha_id' => $linha->id, 'fatura_id' => 999]])->assertStatus(422);
        $this->salvar($id, [['ref' => 'd', 'acao' => 'DESPESA', 'linha_id' => $linha->id]])->assertStatus(422);
        $this->salvar($id, [], ['justificativa' => 'x', 'finalizar' => true])->assertStatus(422);

        Sanctum::actingAs($alheia->user, [Habilidades::LER, Habilidades::RASCUNHO]);
        $this->getJson(self::BASE . '/conciliacoes/' . Conciliacao::sole()->id)->assertNotFound();
        $this->postJson(self::BASE . '/conciliacoes', ['conciliacao_id' => Conciliacao::sole()->id])->assertNotFound();
    }

    #[Test]
    public function a_tela_ve_o_ensaio_marca_finalizar_e_efetiva(): void
    {
        $id = $this->abrir([['2026-08-07', -25.5, 'Padaria']])['data']['id'];
        $this->salvar($id, [$this->lancar('p', $this->linha('Padaria'))])->assertOk();
        Sanctum::actingAs($this->conta->user, ['*']);

        $this->getJson("/api/lotes/{$id}")->assertOk()->assertJsonPath('efeito.resolucoes.0.ok', true);
        $this->assertDatabaseCount('transactions', 0);

        $this->patchJson("/api/lotes/{$id}/itens/{$this->item('p')->id}", ['descricao' => 'Pão da esquina'])
            ->assertOk()->assertJsonPath('itens.0.descricao', 'Pão da esquina');
        $versao = LoteAgente::find($id)->versao;
        $this->patchJson("/api/lotes/{$id}", ['versao' => $versao, 'finalizar' => true])->assertOk()->assertJsonPath('data.finalizar', true);
        $this->postJson("/api/lotes/{$id}/efetivar", ['versao' => $versao + 1])->assertOk()->assertJson(['finalizada' => true]);
        $this->assertSame('Pão da esquina', Transacao::sole()->description);
    }
}
