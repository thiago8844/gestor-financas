<?php

namespace App\Support\Lotes;

use App\Actions\Emprestimos\CriarEmprestimo;
use App\Http\Requests\Emprestimos\EmprestimoRequest;
use App\Http\Requests\RecorrenciaTransacaoRequest;
use App\Models\Emprestimo;
use App\Models\ItemLoteAgente as Acao;
use App\Models\LoteAgente;
use App\Models\RecorrenciaTransacao;
use App\Models\User;
use App\Support\Agente\Dinheiro;
use App\Support\Agente\ErroAgente;
use App\Support\Emprestimos\CalculadoraAjuste;
use App\Support\Emprestimos\ContratoEmprestimo;
use App\Support\Emprestimos\GeradorCronograma;
use App\Support\Emprestimos\RegraVencimento;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * O que cada ação sobre recorrências e empréstimos aceita. O formato é conferido aqui e as regras
 * do contrato são as mesmas dos formulários das telas. O que depende do momento (parcela em aberto,
 * saldo) é visto no ensaio da prévia e de novo ao efetivar.
 */
class RegrasItemContratos
{
    private const CONTRATO_RECORRENCIA = [
        'natureza', 'conta_id', 'cartao_id', 'category_id', 'pago', 'frequencia', 'intervalo', 'dias_semana',
        'dia_mes', 'mes', 'data_fim',
    ];

    private const CONTRATO_EMPRESTIMO = [
        'direcao', 'contraparte', 'tipo_juros', 'taxa', 'periodo_taxa', 'modalidade', 'frequencia',
        'primeiro_vencimento', 'dia_vencimento', 'ajuste_vencimento', 'parcelas', 'carencia', 'parcelas_livres',
        'conta_id', 'category_id', 'movimentar_conta', 'observacoes',
    ];

    /** Campos que cada ação aceita, além dos comuns (ação, descrição, data, origem, leitura_incerta). */
    private const ACEITOS = [
        Acao::CRIAR_RECORRENCIA => [...self::CONTRATO_RECORRENCIA, 'valor_centavos', 'retroativo', 'lancamento_ids'],
        Acao::EDITAR_RECORRENCIA => [
            ...self::CONTRATO_RECORRENCIA, 'recorrencia_id', 'valor_centavos', 'sem_valor', 'nova_descricao',
            'data_inicio', 'sem_data_fim',
        ],
        Acao::PAUSAR_RECORRENCIA => ['recorrencia_id'],
        Acao::REATIVAR_RECORRENCIA => ['recorrencia_id'],
        Acao::VINCULAR_RECORRENCIA => ['recorrencia_id', 'lancamento_ids'],
        Acao::LANCAR_RECORRENCIA => ['recorrencia_id', 'valor_centavos', 'pago'],
        Acao::CRIAR_EMPRESTIMO => [...self::CONTRATO_EMPRESTIMO, 'valor_centavos', 'parcelas_pagas'],
        Acao::REFAZER_EMPRESTIMO => [...self::CONTRATO_EMPRESTIMO, 'emprestimo_id', 'valor_centavos'],
        Acao::EDITAR_EMPRESTIMO => ['emprestimo_id', 'contraparte', 'nova_descricao', 'observacoes', 'conta_id', 'category_id'],
        Acao::BAIXAR_PARCELA => ['emprestimo_id', 'parcela', 'valor_centavos', 'conta_id'],
        Acao::REVERTER_BAIXA => ['emprestimo_id', 'parcela'],
        Acao::PARCELA_NAO_PAGA => ['emprestimo_id', 'parcela', 'nota'],
        Acao::AMORTIZAR => ['emprestimo_id', 'valor_centavos', 'conta_id', 'modo', 'parcelas'],
        Acao::AUMENTAR => ['emprestimo_id', 'valor_centavos', 'conta_id', 'modo', 'parcelas', 'movimentar_conta'],
        Acao::ENCERRAR_EMPRESTIMO => ['emprestimo_id'],
        Acao::CANCELAR_EMPRESTIMO => ['emprestimo_id', 'nota'],
    ];

    private const COMUNS = ['acao', 'descricao', 'data', 'origem', 'leitura_incerta'];

    /** Nestas a data é parte do que o usuário decide; nas outras vale o dia de hoje. */
    private const EXIGEM_DATA = [
        Acao::CRIAR_RECORRENCIA, Acao::CRIAR_EMPRESTIMO, Acao::REFAZER_EMPRESTIMO, Acao::BAIXAR_PARCELA,
        Acao::AMORTIZAR, Acao::AUMENTAR, Acao::ENCERRAR_EMPRESTIMO,
    ];

    /** @return array<string, mixed> */
    public static function colunas(LoteAgente $lote, string $ref, array $entrada): array
    {
        $entrada = array_filter($entrada, fn ($valor) => $valor !== null);
        $acao = $entrada['acao'] ?? null;

        if (!isset(self::ACEITOS[$acao])) {
            self::recusar($ref, ['acao' => ['Num lote de recorrências e empréstimos use: ' . implode(', ', array_keys(self::ACEITOS)) . '.']]);
        }

        $sobrando = array_diff(array_keys($entrada), self::COMUNS, self::ACEITOS[$acao]);

        if ($sobrando) {
            $campo = reset($sobrando);
            self::recusar($ref, [$campo => ["O campo {$campo} não se aplica a {$acao}."]]);
        }

        self::formato($lote, $ref, $acao, $entrada);
        $entrada['data'] ??= now()->toDateString();

        $recorrencia = isset($entrada['recorrencia_id']) ? self::recorrencia($lote, $ref, (int) $entrada['recorrencia_id']) : null;
        $emprestimo = isset($entrada['emprestimo_id']) ? self::emprestimo($lote, $ref, (int) $entrada['emprestimo_id']) : null;

        // Refazer troca as condições; conta e observações continuam se não forem ditas.
        if ($acao === Acao::REFAZER_EMPRESTIMO) {
            $entrada += array_filter([
                'conta_id' => $emprestimo->account_id, 'observacoes' => $emprestimo->notes,
                'descricao' => $emprestimo->description,
            ], fn ($valor) => $valor !== null);
        }

        match ($acao) {
            Acao::CRIAR_RECORRENCIA => self::conferirNovaRecorrencia($lote, $ref, $entrada),
            Acao::EDITAR_RECORRENCIA => self::conferirEdicaoRecorrencia($lote, $ref, $entrada, $recorrencia),
            Acao::CRIAR_EMPRESTIMO, Acao::REFAZER_EMPRESTIMO => self::conferirContrato($lote, $ref, $entrada),
            Acao::LANCAR_RECORRENCIA => self::conferirLancamento($ref, $entrada, $recorrencia),
            Acao::EDITAR_EMPRESTIMO => self::exigirMudanca($ref, $entrada, ['emprestimo_id']),
            default => null,
        };

        // Sem valor informado, a baixa é do que falta; o número fica gravado para o usuário ver.
        if ($acao === Acao::BAIXAR_PARCELA && !isset($entrada['valor_centavos'])) {
            $parcela = $emprestimo->parcelas->firstWhere('number', (int) $entrada['parcela']);

            if (!$parcela?->emAberto()) {
                self::recusar($ref, ['parcela' => ["A parcela {$entrada['parcela']} não está em aberto. Confira o empréstimo."]]);
            }

            $entrada['valor_centavos'] = Dinheiro::centavos($parcela->restante());
        }

        $alvo = $recorrencia?->description ?? $emprestimo?->counterparty;
        $descricao = trim((string) ($entrada['descricao'] ?? '')) ?: self::rotulo($acao, $entrada, $alvo);

        $dados = array_diff_key($entrada, array_flip([
            ...self::COMUNS, 'valor_centavos', 'conta_id', 'cartao_id', 'category_id',
        ]));

        if (!empty($entrada['leitura_incerta'])) {
            $dados['leitura_incerta'] = true;
        }

        ksort($dados);
        $inteiro = fn (string $campo) => isset($entrada[$campo]) ? (int) $entrada[$campo] : null;

        return [
            'acao' => $acao,
            'descricao' => mb_substr($descricao, 0, 255),
            'valor_centavos' => (int) ($entrada['valor_centavos'] ?? 0),
            'data' => $entrada['data'],
            'account_id' => $inteiro('conta_id'),
            'card_id' => $inteiro('cartao_id'),
            'to_account_id' => null,
            'category_id' => $inteiro('category_id'),
            'budget_id' => null,
            'dados' => $dados ?: null,
            'origem' => $entrada['origem'] ?? null,
        ];
    }

    private static function formato(LoteAgente $lote, string $ref, string $acao, array $entrada): void
    {
        $daqui = fn (string $tabela) => Rule::exists($tabela, 'id')->where('user_id', $lote->user_id);
        $e = fn (string ...$acoes) => in_array($acao, $acoes, true);
        $aceita = fn (string $campo) => in_array($campo, self::ACEITOS[$acao], true);
        $data = ['nullable', 'date_format:Y-m-d'];

        $validador = Validator::make($entrada, [
            'descricao' => ['nullable', 'string', 'max:255'],
            'data' => [$e(...self::EXIGEM_DATA) ? 'required' : 'nullable', 'date_format:Y-m-d'],
            'valor_centavos' => [
                $e(Acao::CRIAR_EMPRESTIMO, Acao::REFAZER_EMPRESTIMO, Acao::AMORTIZAR, Acao::AUMENTAR) ? 'required' : 'nullable',
                'integer', 'min:1', 'max:99999999999',
            ],
            'conta_id' => ['nullable', 'integer', $daqui('accounts')],
            'cartao_id' => ['nullable', 'integer', $daqui('cards'), 'prohibits:conta_id'],
            'category_id' => ['nullable', 'integer', $daqui('categories')],
            'recorrencia_id' => [$aceita('recorrencia_id') ? 'required' : 'nullable', 'integer'],
            'emprestimo_id' => [$aceita('emprestimo_id') ? 'required' : 'nullable', 'integer'],
            'natureza' => [$e(Acao::CRIAR_RECORRENCIA) ? 'required' : 'nullable', Rule::in(array_keys(ContratoDoAgente::NATUREZAS))],
            'frequencia' => [
                $e(Acao::CRIAR_RECORRENCIA) ? 'required' : 'nullable',
                $aceita('natureza') ? Rule::in(array_keys(ContratoDoAgente::FREQUENCIAS_RECORRENCIA)) : Rule::in(['MENSAL', 'QUINZENAL', 'SEMANAL', 'ANUAL']),
            ],
            'pago' => ['nullable', 'boolean'],
            'sem_valor' => ['nullable', 'boolean', 'prohibits:valor_centavos'],
            'sem_data_fim' => ['nullable', 'boolean', 'prohibits:data_fim'],
            'intervalo' => ['nullable', 'integer', 'min:1', 'max:999'],
            'dias_semana' => ['nullable', 'array', 'min:1'],
            'dias_semana.*' => ['integer', 'between:0,6'],
            'dia_mes' => ['nullable', 'integer', 'between:1,31'],
            'mes' => ['nullable', 'integer', 'between:1,12'],
            'data_inicio' => $data,
            'data_fim' => $data,
            'retroativo' => ['nullable', 'boolean'],
            'lancamento_ids' => [$e(Acao::VINCULAR_RECORRENCIA) ? 'required' : 'nullable', 'array', 'min:1', 'max:300'],
            'lancamento_ids.*' => ['integer', 'distinct', $daqui('transactions')],
            'nova_descricao' => ['nullable', 'string', 'max:255'],
            'direcao' => ['nullable', 'string'],
            'contraparte' => ['nullable', 'string', 'max:150'],
            'primeiro_vencimento' => $data,
            'ajuste_vencimento' => ['nullable', Rule::in([RegraVencimento::ULTIMO_DIA_MES, RegraVencimento::PROXIMO_DIA, RegraVencimento::ULTIMO_DIA_UTIL])],
            'parcelas' => ['nullable', 'integer', 'min:1', 'max:600'],
            'parcelas_pagas' => ['nullable', 'integer', 'min:0', 'max:600'],
            'parcelas_livres' => ['nullable', 'array', 'min:1', 'max:600'],
            'parcelas_livres.*.vencimento' => ['required', 'date_format:Y-m-d'],
            'parcelas_livres.*.principal_centavos' => ['required', 'integer', 'min:0'],
            'parcelas_livres.*.juros_centavos' => ['nullable', 'integer', 'min:0'],
            'movimentar_conta' => [$e(Acao::CRIAR_EMPRESTIMO, Acao::REFAZER_EMPRESTIMO, Acao::AUMENTAR) ? 'required' : 'nullable', 'boolean'],
            'observacoes' => ['nullable', 'string', 'max:2000'],
            'parcela' => [$aceita('parcela') ? 'required' : 'nullable', 'integer', 'min:1'],
            'modo' => ['nullable', Rule::in([CalculadoraAjuste::MANTER_PRAZO, CalculadoraAjuste::MANTER_PARCELA])],
            'nota' => ['nullable', 'string', 'max:200'],
            'origem' => ['nullable', 'array:pagina,linha'],
        ], [
            'movimentar_conta.required' => 'Diga em movimentar_conta se o valor deve entrar ou sair da conta agora. Pergunte ao usuário.',
            'data.required' => 'Informe a data.',
            'cartao_id.prohibits' => 'Informe conta ou cartão, não os dois.',
        ]);

        if ($validador->fails()) {
            self::recusar($ref, $validador->errors()->toArray());
        }
    }

    private static function conferirNovaRecorrencia(LoteAgente $lote, string $ref, array $entrada): void
    {
        if (empty($entrada['descricao'])) {
            self::recusar($ref, ['descricao' => ['Informe a descrição da recorrência.']]);
        }

        $dominio = self::formulario($lote, $ref, new RecorrenciaTransacaoRequest(), ContratoDoAgente::recorrencia($entrada));
        $atrasadas = AgendaRecorrencia::atrasadas($dominio);

        if (count($atrasadas) > AgendaRecorrencia::MAXIMO_ATRASADAS) {
            self::recusar($ref, ['data' => ['O início está longe demais no passado. Use uma data mais recente.']]);
        }

        if ($atrasadas && !isset($entrada['retroativo'])) {
            $quantas = count($atrasadas);
            self::recusar($ref, ['retroativo' => [
                "Há {$quantas} ocorrência(s) antes de hoje, desde {$atrasadas[0]->format('d/m/Y')}. Pergunte ao usuário: "
                . 'retroativo true lança todas ao efetivar; false começa de hoje em diante.',
            ]]);
        }

        if (!empty($entrada['retroativo']) && empty($dominio['amount']) && $atrasadas) {
            self::recusar($ref, ['retroativo' => ['Sem valor fixo não dá para lançar as ocorrências atrasadas.']]);
        }
    }

    private static function conferirEdicaoRecorrencia(LoteAgente $lote, string $ref, array $entrada, RecorrenciaTransacao $atual): void
    {
        self::exigirMudanca($ref, $entrada, ['recorrencia_id']);
        self::formulario($lote, $ref, new RecorrenciaTransacaoRequest(), ContratoDoAgente::recorrencia($entrada, $atual));
    }

    private static function conferirLancamento(string $ref, array $entrada, RecorrenciaTransacao $recorrencia): void
    {
        if ($recorrencia->card_id && isset($entrada['pago'])) {
            self::recusar($ref, ['pago' => ['No cartão a ocorrência entra na fatura: quem baixa é o pagamento dela.']]);
        }

        if ($entrada['data'] > now()->addYear()->toDateString()) {
            self::recusar($ref, ['data' => ['Dá para antecipar no máximo um ano.']]);
        }
    }

    private static function conferirContrato(LoteAgente $lote, string $ref, array $entrada): void
    {
        $dominio = self::formulario($lote, $ref, new EmprestimoRequest(), ContratoDoAgente::emprestimo($entrada));

        try {
            $contrato = ContratoEmprestimo::dosDados($dominio);
            $parcelas = (new GeradorCronograma())->gerar($contrato);
            CriarEmprestimo::validarParcelasLivres($contrato, $parcelas);
        } catch (InvalidArgumentException $erro) {
            self::recusar($ref, ['contrato' => [$erro->getMessage()]]);
        }

        $pagas = (int) ($entrada['parcelas_pagas'] ?? 0);

        if ($pagas > count($parcelas)) {
            self::recusar($ref, ['parcelas_pagas' => ['Há mais parcelas pagas do que parcelas no contrato.']]);
        }

        if ($pagas > 0 && empty($entrada['conta_id'])) {
            self::recusar($ref, ['conta_id' => ['Informe a conta em que as parcelas já pagas foram lançadas.']]);
        }

        if ($pagas > 0 && $parcelas[$pagas - 1]['vencimento']->gt(now())) {
            self::recusar($ref, ['parcelas_pagas' => ['Parcela ainda não vencida: registre o pagamento com BAIXAR_PARCELA, na data real.']]);
        }
    }

    private static function exigirMudanca(string $ref, array $entrada, array $alvo): void
    {
        if (!array_diff(array_keys($entrada), self::COMUNS, $alvo)) {
            self::recusar($ref, ['acao' => ['Informe ao menos um campo para mudar.']]);
        }
    }

    /** Passa os dados pelas mesmas regras do formulário da tela. */
    private static function formulario(LoteAgente $lote, string $ref, FormRequest $modelo, array $dados): array
    {
        $usuario = User::findOrFail($lote->user_id);
        $pedido = $modelo::create('/', 'POST', $dados);
        $pedido->setUserResolver(fn () => $usuario);
        $pedido->setContainer(app())->setRedirector(app('redirect'));

        try {
            $pedido->validateResolved();
        } catch (ValidationException $erro) {
            self::recusar($ref, $erro->errors());
        }

        return [...$dados, ...$pedido->validated()];
    }

    private static function recorrencia(LoteAgente $lote, string $ref, int $id): RecorrenciaTransacao
    {
        return RecorrenciaTransacao::where('user_id', $lote->user_id)->find($id)
            ?? self::recusar($ref, ['recorrencia_id' => ['Recorrência não encontrada.']]);
    }

    private static function emprestimo(LoteAgente $lote, string $ref, int $id): Emprestimo
    {
        return Emprestimo::with('parcelas')->where('user_id', $lote->user_id)->find($id)
            ?? self::recusar($ref, ['emprestimo_id' => ['Empréstimo não encontrado.']]);
    }

    private static function rotulo(string $acao, array $entrada, ?string $alvo): string
    {
        $parcela = $entrada['parcela'] ?? null;

        return match ($acao) {
            Acao::CRIAR_EMPRESTIMO, Acao::REFAZER_EMPRESTIMO => ($entrada['direcao'] ?? null) === 'CONCEDIDO'
                ? 'Empréstimo para ' . ($entrada['contraparte'] ?? '')
                : 'Empréstimo de ' . ($entrada['contraparte'] ?? ''),
            Acao::EDITAR_RECORRENCIA => "Editar recorrência {$alvo}",
            Acao::PAUSAR_RECORRENCIA => "Pausar recorrência {$alvo}",
            Acao::REATIVAR_RECORRENCIA => "Reativar recorrência {$alvo}",
            Acao::VINCULAR_RECORRENCIA => "Vincular lançamentos a {$alvo}",
            Acao::LANCAR_RECORRENCIA => "Lançar recorrência {$alvo}",
            Acao::EDITAR_EMPRESTIMO => "Editar empréstimo com {$alvo}",
            Acao::BAIXAR_PARCELA => "Baixar parcela {$parcela} - {$alvo}",
            Acao::REVERTER_BAIXA => "Reverter baixa da parcela {$parcela} - {$alvo}",
            Acao::PARCELA_NAO_PAGA => "Parcela {$parcela} não paga - {$alvo}",
            Acao::AMORTIZAR => "Amortizar empréstimo com {$alvo}",
            Acao::AUMENTAR => "Aumentar empréstimo com {$alvo}",
            Acao::ENCERRAR_EMPRESTIMO => "Encerrar empréstimo com {$alvo}",
            Acao::CANCELAR_EMPRESTIMO => "Cancelar empréstimo com {$alvo}",
            default => (string) $alvo,
        };
    }

    private static function recusar(string $ref, array $erros): never
    {
        throw new ErroAgente('ITEM_INVALIDO', "Item {$ref}: " . reset($erros)[0], 422, ['ref' => $ref, 'erros' => $erros]);
    }
}
