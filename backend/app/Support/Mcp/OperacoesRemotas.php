<?php

namespace App\Support\Mcp;

use App\Models\User;

/** O que cada ferramenta remota faz. Espelha mcp/src/ferramentas.ts, sem o que lê arquivos. */
final class OperacoesRemotas
{
    private const CODIGOS = [
        401 => ['TOKEN_INVALIDO', 'Acesso inválido, vencido ou revogado. Reconecte o aplicativo.'],
        403 => ['SEM_PERMISSAO', 'Esta conexão não tem permissão para isso. Efetivar é liberado em Configurações > Acesso de agentes.'],
        404 => ['NAO_ENCONTRADO', 'Registro não encontrado.'],
        429 => ['MUITOS_PEDIDOS', 'Muitos pedidos seguidos. Espere um minuto.'],
    ];

    public function __construct(private readonly User $usuario, private readonly AcessoRemoto $acesso) {}

    public function executar(string $ferramenta, array $args): array
    {
        return match ($ferramenta) {
            'gestor_contexto' => $this->pedir('GET', '/contexto'),
            'gestor_buscar_lancamentos' => $this->buscar($args),
            'gestor_ver_recorrencias' => $this->recorrencias($args),
            'gestor_ver_emprestimos' => $this->emprestimos($args),
            'gestor_simular_emprestimo' => $this->pedir('POST', '/emprestimos/simular', json: $args),
            'gestor_analisar_ofx' => $this->pedir('POST', $this->caminho($args, 'ofx') . '/analisar'),
            'gestor_iniciar_conciliacao' => $this->pedir('POST', '/conciliacoes', json: ['conciliacao_id' => $args['conciliacao_id'] ?? null]),
            'gestor_abrir_lote' => $this->abrirLote($args),
            'gestor_ver_lote' => $this->ver($args),
            'gestor_salvar_itens' => $this->salvarItens($args),
            'gestor_salvar_regra' => $this->pedir('POST', $this->caminho($args, 'ofx') . '/regras', json: $this->sem($args, 'alvo')),
            'gestor_criar_categoria' => $this->pedir('POST', '/categorias', json: $args),
            'gestor_previa_efetivacao' => $this->pedir('POST', $this->caminho($args) . '/previa'),
            'gestor_efetivar' => $this->pedir('POST', $this->caminho($args) . '/efetivar', json: $this->sem($args, 'alvo')),
            'gestor_desfazer' => $this->pedir('POST', $this->caminho($args, 'lote') . '/desfazer'),
            default => throw new ErroRemoto('DADOS_INVALIDOS', 'Ferramenta desconhecida.'),
        };
    }

    private function buscar(array $args): array
    {
        $consulta = $this->sem($args, 'pagina');
        $consulta['page'] = $args['pagina'] ?? null;

        return $this->pedir('GET', '/lancamentos', $consulta);
    }

    private function recorrencias(array $args): array
    {
        return isset($args['recorrencia_id'])
            ? $this->pedir('GET', '/recorrencias/' . $this->numero($args, 'recorrencia_id'), ['busca' => $args['busca'] ?? null])
            : $this->pedir('GET', '/recorrencias', [
                'ativa' => isset($args['ativa']) ? (int) (bool) $args['ativa'] : null, 'natureza' => $args['natureza'] ?? null,
            ]);
    }

    private function emprestimos(array $args): array
    {
        return isset($args['emprestimo_id'])
            ? $this->pedir('GET', '/emprestimos/' . $this->numero($args, 'emprestimo_id'))
            : $this->pedir('GET', '/emprestimos', ['direcao' => $args['direcao'] ?? null, 'situacao' => $args['situacao'] ?? null]);
    }

    /** O número entra no caminho da chamada: só inteiro positivo. */
    private function numero(array $args, string $chave): int
    {
        $valor = filter_var($args[$chave], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $valor ?: throw new ErroRemoto('DADOS_INVALIDOS', "{$chave} inválido.");
    }

    private function abrirLote(array $args): array
    {
        $daFatura = array_intersect_key($args, array_flip(['cartao_id', 'mes_referencia', 'total_informado_centavos']));
        $completo = ($args['tipo'] ?? null) === 'FATURA' ? count($daFatura) === 3 : $daFatura === [];

        if (!$completo) {
            throw new ErroRemoto('DADOS_INVALIDOS', 'cartao_id, mes_referencia e total_informado_centavos vão juntos, e só com tipo "FATURA".');
        }

        // Sem arquivo no remoto: documento_id não é aceito.
        return $this->pedir('POST', '/lotes', json: $this->sem($args, 'documento_id'));
    }

    private function ver(array $args): array
    {
        if (isset($args['alvo'])) {
            return $this->pedir('GET', $this->caminho($args), ['filtro' => $args['filtro'] ?? null, 'page' => $args['pagina'] ?? null]);
        }

        return [
            'extratos' => $this->pedir('GET', '/ofx')['data'],
            'lotes' => $this->pedir('GET', '/lotes')['data'],
            'conciliacoes' => $this->pedir('GET', '/conciliacoes')['data'],
        ];
    }

    private function salvarItens(array $args): array
    {
        $caminho = $this->caminho($args);
        $lote = str_starts_with($caminho, '/lotes/');
        $itens = $args['itens'] ?? null;
        $cabecalho = array_intersect_key($args, array_flip(['total_informado_centavos', 'justificativa', 'finalizar']));

        if (!$itens && $cabecalho === []) {
            throw new ErroRemoto('DADOS_INVALIDOS', 'Informe itens, total_informado_centavos, justificativa ou finalizar.');
        }

        if ($cabecalho !== [] && !$lote) {
            throw new ErroRemoto('DADOS_INVALIDOS', 'Total, justificativa e finalizar só existem em lote.');
        }

        $chave = $lote ? 'ref' : 'id';

        foreach ((array) $itens as $item) {
            if (!isset($item[$chave])) {
                throw new ErroRemoto('DADOS_INVALIDOS', "Em {$args['alvo']}, cada item precisa de \"{$chave}\".");
            }
        }

        return $this->pedir($lote ? 'PUT' : 'PATCH', "{$caminho}/itens", json: $this->sem($args, 'alvo'));
    }

    /** "lote:12" vira "/lotes/12". Só aceita esse formato: o alvo entra no caminho da chamada. */
    private function caminho(array $args, ?string $tipo = null): string
    {
        $tipos = $tipo ?? 'ofx|lote';

        if (!is_string($args['alvo'] ?? null) || !preg_match("/^({$tipos}):([1-9]\d{0,17})$/D", $args['alvo'], $partes)) {
            throw new ErroRemoto('DADOS_INVALIDOS', 'alvo inválido: use o valor devolvido pelo Gestor.');
        }

        return ($partes[1] === 'lote' ? '/lotes/' : '/ofx/') . $partes[2];
    }

    private function sem(array $args, string $chave): array
    {
        unset($args[$chave]);

        return $args;
    }

    private function pedir(string $metodo, string $caminho, array $consulta = [], ?array $json = null): array
    {
        [$status, $corpo] = ApiInterna::pedir($this->usuario, $this->acesso, $metodo, $caminho, $consulta, $json);

        if ($status < 300 && is_array($corpo)) {
            return $corpo;
        }

        $corpo = is_array($corpo) ? $corpo : [];

        if (is_string($corpo['codigo'] ?? null)) {
            $dados = array_diff_key($corpo, array_flip(['codigo', 'message', 'errors']));

            throw new ErroRemoto($corpo['codigo'], (string) ($corpo['message'] ?? 'Pedido recusado.'), $dados);
        }

        if ($status === 422) {
            throw new ErroRemoto('DADOS_INVALIDOS', (string) ($corpo['message'] ?? 'Dados inválidos.'), ['erros' => $corpo['errors'] ?? null]);
        }

        throw new ErroRemoto(...(self::CODIGOS[$status] ?? ['ERRO_SERVIDOR', "O Gestor respondeu {$status}."]));
    }
}
