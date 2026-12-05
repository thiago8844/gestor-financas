<?php


use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\ContaController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;


// Token limitado (agente) não entra aqui: ver SomenteSessaoCompleta.
Route::middleware(['auth:sanctum', \App\Http\Middleware\SomenteSessaoCompleta::class])->group(function () {

    Route::post('/logout', [\App\Http\Controllers\Auth\AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');

    Route::get('/user', function (Request $request) {
        //sleep(2);
        $user = $request->user();
        return response()->json(['user' => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
        ]], 200);
    });

    //DASHBOARD
    Route::prefix('dashboard')->group(function () {
        Route::get('/indicadores',          [\App\Http\Controllers\DashboardController::class, 'indicadores']);
        Route::get('/saldo-contas',         [\App\Http\Controllers\DashboardController::class, 'saldoContas']);
        Route::get('/transacoes-categoria', [\App\Http\Controllers\DashboardController::class, 'transacoesCategoria']);
        Route::get('/fatura-atual', [\App\Http\Controllers\DashboardController::class, 'faturaAtual']);
        Route::get('/despesas-futuras',     [\App\Http\Controllers\DashboardController::class, 'despesasFuturas']);
    });


    //RELATORIOS
    Route::get('/relatorios/fluxo-de-caixa', [\App\Http\Controllers\RelatorioController::class, 'fluxoCaixa']);
    Route::get('/relatorios/resultado-financeiro', [\App\Http\Controllers\RelatorioController::class, 'resultadoFinanceiro']);
    Route::get('/relatorios/analise-gastos', [\App\Http\Controllers\RelatorioController::class, 'analiseGastos']);
    Route::get('/relatorios/compromissos-futuros', [\App\Http\Controllers\RelatorioController::class, 'compromissosFuturos']);
    // POST: o cenário (ajustes e eventos hipotéticos) é um JSON aninhado; nada é gravado.
    Route::post('/relatorios/simulador-financeiro', [\App\Http\Controllers\RelatorioController::class, 'simuladorFinanceiro']);
    Route::get('/relatorios/simulador-financeiro/cenarios', [\App\Http\Controllers\CenarioSimuladorController::class, 'index']);
    Route::post('/relatorios/simulador-financeiro/cenarios', [\App\Http\Controllers\CenarioSimuladorController::class, 'store']);
    Route::put('/relatorios/simulador-financeiro/cenarios/{cenario}', [\App\Http\Controllers\CenarioSimuladorController::class, 'update']);
    Route::delete('/relatorios/simulador-financeiro/cenarios/{cenario}', [\App\Http\Controllers\CenarioSimuladorController::class, 'destroy']);

    //CONTAS
    Route::get('/contas', [ContaController::class, 'index']);
    Route::get('/contas/{conta}', [ContaController::class, 'show']);
    Route::post('/contas/criar', [ContaController::class, 'store']);
    Route::put('/contas/atualizar/{conta}', [ContaController::class, 'update']);
    Route::delete('/contas/deletar/{conta}', [ContaController::class, 'destroy']);

    //TRANSFERENCIAS
    Route::get('/transferencias', [\App\Http\Controllers\TransferenciaController::class, 'index']);
    Route::get('/transferencias/{transferencia}', [\App\Http\Controllers\TransferenciaController::class, 'show']);
    Route::post('/transferencias/criar', [\App\Http\Controllers\TransferenciaController::class, 'store']);
    Route::put('/transferencias/atualizar/{transferencia}', [\App\Http\Controllers\TransferenciaController::class, 'update']);
    Route::delete('/transferencias/deletar/{transferencia}', [\App\Http\Controllers\TransferenciaController::class, 'destroy']);

    //CARTOES
    Route::get('/cartoes', [\App\Http\Controllers\CartaoController::class, 'index']);
    Route::get('/cartoes/{cartao}', [\App\Http\Controllers\CartaoController::class, 'show']);
    Route::post('/cartoes/criar', [\App\Http\Controllers\CartaoController::class, 'store']);
    Route::put('/cartoes/atualizar/{cartao}', [\App\Http\Controllers\CartaoController::class, 'update']);
    Route::delete('/cartoes/deletar/{cartao}', [\App\Http\Controllers\CartaoController::class, 'destroy']);
    Route::get('/cartoes/{cartao}/faturas', [\App\Http\Controllers\FaturaController::class, 'porCartao']);

    //FATURAS
    Route::post('/faturas/{fatura}/pagar', [\App\Http\Controllers\FaturaController::class, 'pagar']);
    Route::put('/faturas/{fatura}/fechamento', [\App\Http\Controllers\FaturaController::class, 'ajustarFechamento']);
    Route::post('/faturas/{fatura}/reverter', [\App\Http\Controllers\FaturaController::class, 'reverter']);
    Route::post('/faturas/{fatura}/lancamentos', [\App\Http\Controllers\FaturaController::class, 'lancar']);
    Route::get('/faturas/{fatura}/auditorias', [\App\Http\Controllers\FaturaController::class, 'auditorias']);
    Route::post('/faturas/{fatura}/auditorias', [\App\Http\Controllers\FaturaController::class, 'auditar']);

    //TRANSACOES
    Route::get('/transacoes', [\App\Http\Controllers\TransacaoController::class, 'index']);
    Route::get('/transacoes/grupos-parcelados', [\App\Http\Controllers\TransacaoController::class, 'gruposParcelados']);
    Route::get('/transacoes/{id}', [\App\Http\Controllers\TransacaoController::class, 'show']);
    Route::post('/transacoes/criar', [\App\Http\Controllers\TransacaoController::class, 'store']);
    Route::post('/transacoes/parceladas', [\App\Http\Controllers\TransacaoController::class, 'storeParcelado']);
    Route::post('/transacoes/cartao', [\App\Http\Controllers\TransacaoController::class, 'storeCartao']);
    Route::put('/transacoes/atualizar/{transacao}', [\App\Http\Controllers\TransacaoController::class, 'update']);
    Route::put('/transacoes/{transacao}/valor', [\App\Http\Controllers\TransacaoController::class, 'atualizarValor']);
    Route::delete('/transacoes/deletar-multiplas', [\App\Http\Controllers\TransacaoController::class, 'destroyMultiplas']);
    Route::get('/transacoes/grupos/{grupo}', [\App\Http\Controllers\ParcelaController::class, 'show']);
    Route::put('/transacoes/grupos/{grupo}', [\App\Http\Controllers\ParcelaController::class, 'update']);
    Route::delete('/transacoes/grupos/{grupo}', [\App\Http\Controllers\ParcelaController::class, 'destroy']);
    Route::delete('/transacoes/deletar/{transacao}', [\App\Http\Controllers\TransacaoController::class, 'destroy']);

    //Despesas
    Route::get('/despesas', [\App\Http\Controllers\TransacaoController::class, 'index']);
    //Receitas
    Route::get('/receitas', [\App\Http\Controllers\TransacaoController::class, 'index']);

    //RECORRENCIAS
    Route::get('/recorrencias', [\App\Http\Controllers\RecorrenciaTransacaoController::class, 'index']);
    Route::get('/recorrencias/{id}', [\App\Http\Controllers\RecorrenciaTransacaoController::class, 'show']);
    Route::post('/recorrencias/criar', [\App\Http\Controllers\RecorrenciaTransacaoController::class, 'store']);
    Route::put('/recorrencias/atualizar/{id}', [\App\Http\Controllers\RecorrenciaTransacaoController::class, 'update']);
    Route::patch('/recorrencias/{id}/alternar-ativo', [\App\Http\Controllers\RecorrenciaTransacaoController::class, 'alternarAtivo']);
    Route::get('/recorrencias/{recorrencia}/lancamentos-candidatos', [\App\Http\Controllers\RecorrenciaTransacaoController::class, 'lancamentosCandidatos']);
    Route::get('/recorrencias/{recorrencia}/lancamentos', [\App\Http\Controllers\RecorrenciaTransacaoController::class, 'lancamentosVinculados']);
    Route::post('/recorrencias/{recorrencia}/lancamentos', [\App\Http\Controllers\RecorrenciaTransacaoController::class, 'vincularLancamentos']);
    Route::delete('/recorrencias/{recorrencia}/lancamentos/{transacao}', [\App\Http\Controllers\RecorrenciaTransacaoController::class, 'desvincularLancamento']);
    Route::delete('/recorrencias/deletar/{recorrencia}', [\App\Http\Controllers\RecorrenciaTransacaoController::class, 'destroy']);

    //EMPRESTIMOS
    Route::get('/emprestimos', [\App\Http\Controllers\EmprestimoController::class, 'index']);
    Route::get('/emprestimos/resumo', [\App\Http\Controllers\EmprestimoController::class, 'resumo']);
    Route::post('/emprestimos/previa', [\App\Http\Controllers\EmprestimoController::class, 'previa']);
    Route::post('/emprestimos/criar', [\App\Http\Controllers\EmprestimoController::class, 'store']);
    Route::get('/emprestimos/{emprestimo}', [\App\Http\Controllers\EmprestimoController::class, 'show']);
    Route::put('/emprestimos/atualizar/{emprestimo}', [\App\Http\Controllers\EmprestimoController::class, 'update']);
    Route::put('/emprestimos/{emprestimo}/contrato', [\App\Http\Controllers\EmprestimoController::class, 'refazer']);
    Route::delete('/emprestimos/deletar/{emprestimo}', [\App\Http\Controllers\EmprestimoController::class, 'destroy']);
    Route::get('/emprestimos/{emprestimo}/historico', [\App\Http\Controllers\EmprestimoController::class, 'historico']);
    Route::post('/emprestimos/{emprestimo}/encerrar', [\App\Http\Controllers\EmprestimoController::class, 'encerrar']);
    Route::post('/emprestimos/{emprestimo}/cancelar', [\App\Http\Controllers\EmprestimoController::class, 'cancelar']);
    Route::get('/emprestimos/{emprestimo}/lancamentos', [\App\Http\Controllers\EmprestimoController::class, 'lancamentos']);
    Route::post('/emprestimos/{emprestimo}/ajustes/simular', [\App\Http\Controllers\EmprestimoController::class, 'simularAjuste']);
    Route::post('/emprestimos/{emprestimo}/ajustes', [\App\Http\Controllers\EmprestimoController::class, 'ajustar']);
    Route::post('/emprestimos/{emprestimo}/parcelas/{parcela}/baixar', [\App\Http\Controllers\EmprestimoController::class, 'baixar']);
    Route::post('/emprestimos/{emprestimo}/parcelas/{parcela}/reverter', [\App\Http\Controllers\EmprestimoController::class, 'reverter']);
    Route::post('/emprestimos/{emprestimo}/parcelas/{parcela}/nao-paga', [\App\Http\Controllers\EmprestimoController::class, 'naoPaga']);

    //ORCAMENTOS
    Route::get('/orcamentos', [\App\Http\Controllers\OrcamentoController::class, 'index']);
    Route::get('/orcamentos/{id}', [\App\Http\Controllers\OrcamentoController::class, 'show']);
    Route::post('/orcamentos/criar', [\App\Http\Controllers\OrcamentoController::class, 'store']);
    Route::put('/orcamentos/atualizar/{id}', [\App\Http\Controllers\OrcamentoController::class, 'update']);
    Route::patch('/orcamentos/{id}/alternar-ativo', [\App\Http\Controllers\OrcamentoController::class, 'alternarAtivo']);
    Route::delete('/orcamentos/deletar/{orcamento}', [\App\Http\Controllers\OrcamentoController::class, 'destroy']);

    //IMPORTACAO OFX
    Route::get('/importacoes-ofx', [\App\Http\Controllers\ImportacaoOfxController::class, 'index']);
    Route::post('/importacoes-ofx', [\App\Http\Controllers\ImportacaoOfxController::class, 'store']);
    Route::get('/importacoes-ofx/{id}', [\App\Http\Controllers\ImportacaoOfxController::class, 'show']);
    Route::post('/importacoes-ofx/{id}/confirmar', [\App\Http\Controllers\ImportacaoOfxController::class, 'confirmar']);
    Route::post('/importacoes-ofx/{id}/desfazer', [\App\Http\Controllers\ImportacaoOfxController::class, 'desfazer']);
    Route::post('/importacoes-ofx/{id}/reabrir', [\App\Http\Controllers\ImportacaoOfxController::class, 'reabrir']);
    Route::delete('/importacoes-ofx/{id}/cancelar', [\App\Http\Controllers\ImportacaoOfxController::class, 'cancelar']);
    Route::patch('/importacoes-ofx/{importacao}/itens/em-massa', [\App\Http\Controllers\ImportacaoOfxController::class, 'atualizarItensEmMassa']);
    Route::patch('/importacoes-ofx/{importacao}/itens/{item}', [\App\Http\Controllers\ImportacaoOfxController::class, 'atualizarItem']);

    //CONCILIACAO BANCARIA
    Route::prefix('conciliacoes')->controller(\App\Http\Controllers\ConciliacaoController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('/painel', 'painel');
        Route::post('/', 'store');
        Route::get('/{conciliacao}', 'show');
        Route::delete('/{conciliacao}', 'destroy');
        Route::post('/{conciliacao}/reconferir', 'reconferir');
        Route::post('/{conciliacao}/aceitar-sugestoes', 'aceitarSugestoes');
        Route::post('/{conciliacao}/finalizar', 'finalizar');
        Route::post('/{conciliacao}/reabrir', 'reabrir');
        Route::post('/{conciliacao}/so-no-app/manter', 'manterSoNoApp');
        Route::post('/{conciliacao}/so-no-app/pendente', 'soNoAppPendente');
        Route::post('/{conciliacao}/itens/{item}/vincular', 'vincular');
        Route::post('/{conciliacao}/itens/{item}/lancar', 'lancar');
        Route::post('/{conciliacao}/itens/{item}/pagamento-fatura', 'pagamentoFatura');
        Route::post('/{conciliacao}/itens/{item}/transferencia', 'transferencia');
        Route::post('/{conciliacao}/itens/{item}/adiar', 'adiar');
        Route::post('/{conciliacao}/itens/{item}/ignorar', 'ignorar');
        Route::post('/{conciliacao}/itens/{item}/desfazer', 'desfazer');
    });

    //REGRAS DE IMPORTACAO OFX
    Route::get('/regras-importacao-ofx', [\App\Http\Controllers\RegraImportacaoOfxController::class, 'index']);
    Route::post('/regras-importacao-ofx/criar', [\App\Http\Controllers\RegraImportacaoOfxController::class, 'store']);
    Route::post('/regras-importacao-ofx/{id}/aplicar', [\App\Http\Controllers\RegraImportacaoOfxController::class, 'aplicar']);
    Route::patch('/regras-importacao-ofx/{id}/alternar-ativo', [\App\Http\Controllers\RegraImportacaoOfxController::class, 'alternarAtivo']);
    Route::delete('/regras-importacao-ofx/deletar/{id}', [\App\Http\Controllers\RegraImportacaoOfxController::class, 'destroy']);

    //NOTIFICACOES
    Route::get('/notificacoes', [\App\Http\Controllers\NotificacaoController::class, 'index']);
    Route::patch('/notificacoes/marcar-todas-lidas', [\App\Http\Controllers\NotificacaoController::class, 'marcarTodasComoLidas']);
    Route::patch('/notificacoes/{id}/marcar-lida', [\App\Http\Controllers\NotificacaoController::class, 'marcarComoLida']);

    //PUSH (Web Push do PWA)
    Route::get('/push/chave-publica', [\App\Http\Controllers\PushSubscriptionController::class, 'chavePublica']);
    Route::post('/push/inscricoes', [\App\Http\Controllers\PushSubscriptionController::class, 'store']);
    Route::delete('/push/inscricoes', [\App\Http\Controllers\PushSubscriptionController::class, 'destroy']);

    //CONFIGURACOES
    Route::get('/configuracoes', [\App\Http\Controllers\ConfiguracaoController::class, 'show']);
    Route::put('/configuracoes', [\App\Http\Controllers\ConfiguracaoController::class, 'update']);

    //CATEGORIAS
    Route::get('/categorias', [\App\Http\Controllers\CategoriaController::class, 'index']);
    Route::post('/categorias/criar', [\App\Http\Controllers\CategoriaController::class, 'store']);
    Route::patch('/categorias/editar/{id}', [\App\Http\Controllers\CategoriaController::class, 'update']);
    Route::delete('/categorias/delete/{id}', [\App\Http\Controllers\CategoriaController::class, 'destroy']);

    //TOKENS DE AGENTE (criados e revogados só pela tela)
    Route::get('/tokens-agente', [\App\Http\Controllers\TokenAgenteController::class, 'index']);
    Route::post('/tokens-agente', [\App\Http\Controllers\TokenAgenteController::class, 'store']);
    Route::delete('/tokens-agente/{id}', [\App\Http\Controllers\TokenAgenteController::class, 'destroy'])->whereNumber('id');

    //APLICATIVOS REMOTOS autorizados pelo login OAuth (claude.ai, ChatGPT)
    Route::get('/conexoes-agente', [\App\Http\Controllers\ConexaoAgenteController::class, 'index']);
    Route::patch('/conexoes-agente/{id}', [\App\Http\Controllers\ConexaoAgenteController::class, 'update'])->whereNumber('id');
    Route::delete('/conexoes-agente/{id}', [\App\Http\Controllers\ConexaoAgenteController::class, 'destroy'])->whereNumber('id');

    //LOTES DE LANÇAMENTOS (preparados por agentes, revisados aqui)
    Route::prefix('lotes')->controller(\App\Http\Controllers\LoteAgenteController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('/{id}', 'show')->whereNumber('id');
        Route::get('/{id}/documento', 'documento')->whereNumber('id');
        Route::patch('/{id}', 'atualizar')->whereNumber('id');
        Route::patch('/{id}/itens/{item}', 'atualizarItem')->whereNumber(['id', 'item']);
        Route::post('/{id}/efetivar', 'efetivar')->whereNumber('id');
        Route::post('/{id}/desfazer', 'desfazer')->whereNumber('id');
        Route::delete('/{id}', 'descartar')->whereNumber('id');
    });

    //CHATBOT
    Route::post('/chatbot', [\App\Http\Controllers\ChatbotController::class, 'chat']);
    Route::get('/prompt', \App\Http\Controllers\PromptController::class);
    Route::get('/chatbot/permission', [\App\Http\Controllers\ChatbotController::class, 'permission']);
});


// API DE AGENTE (MCP): cada rota exige uma habilidade. Escrita é sempre rascunho; só `efetivar` grava dinheiro.
Route::prefix('agente/v1')
    ->name('agente.')
    ->middleware(['auth:sanctum', 'throttle:agente', \App\Http\Middleware\RegistrarOperacaoAgente::class])
    ->group(function () {
        $ofx = \App\Http\Controllers\Agente\OfxController::class;
        $lotes = \App\Http\Controllers\Agente\LoteController::class;

        Route::middleware('ability:' . \App\Support\Agente\Habilidades::LER)->group(function () use ($ofx, $lotes) {
            Route::get('/contexto', \App\Http\Controllers\Agente\ContextoController::class)->name('contexto');
            Route::get('/lancamentos', [\App\Http\Controllers\Agente\LancamentoController::class, 'index'])->name('lancamentos');
            $recorrencias = \App\Http\Controllers\Agente\RecorrenciaController::class;
            $emprestimos = \App\Http\Controllers\Agente\EmprestimoController::class;
            Route::get('/recorrencias', [$recorrencias, 'index'])->name('recorrencias.listar');
            Route::get('/recorrencias/{id}', [$recorrencias, 'show'])->whereNumber('id')->name('recorrencias.ver');
            Route::get('/emprestimos', [$emprestimos, 'index'])->name('emprestimos.listar');
            Route::get('/emprestimos/{id}', [$emprestimos, 'show'])->whereNumber('id')->name('emprestimos.ver');
            // Calcular não grava: basta poder ler.
            Route::post('/emprestimos/simular', [$emprestimos, 'simular'])->name('emprestimos.simular');
            Route::get('/ofx', [$ofx, 'index'])->name('ofx.listar');
            Route::get('/ofx/{id}', [$ofx, 'show'])->whereNumber('id')->name('ofx.ver');
            Route::get('/lotes', [$lotes, 'index'])->name('lotes.listar');
            Route::get('/lotes/{id}', [$lotes, 'show'])->whereNumber('id')->name('lotes.ver');
            Route::get('/conciliacoes', [\App\Http\Controllers\Agente\ConciliacaoController::class, 'index'])->name('conciliacoes.listar');
            Route::get('/conciliacoes/{id}', [\App\Http\Controllers\Agente\ConciliacaoController::class, 'show'])->whereNumber('id')->name('conciliacoes.ver');
        });

        Route::middleware('ability:' . \App\Support\Agente\Habilidades::RASCUNHO)->group(function () use ($ofx, $lotes) {
            Route::post('/ofx', [$ofx, 'store'])->name('ofx.importar');
            Route::post('/ofx/{id}/analisar', [$ofx, 'analisar'])->whereNumber('id')->name('ofx.analisar');
            Route::patch('/ofx/{id}/itens', [$ofx, 'salvarItens'])->whereNumber('id')->name('ofx.itens');
            Route::post('/ofx/{id}/regras', [$ofx, 'salvarRegra'])->whereNumber('id')->name('ofx.regra');
            Route::post('/ofx/{id}/previa', [$ofx, 'previa'])->whereNumber('id')->name('ofx.previa');
            Route::post('/categorias', [\App\Http\Controllers\Agente\CategoriaController::class, 'store'])->name('categorias.criar');
            Route::post('/documentos', [\App\Http\Controllers\Agente\DocumentoController::class, 'store'])->name('documentos.enviar');
            Route::post('/lotes', [$lotes, 'store'])->name('lotes.abrir');
            Route::post('/conciliacoes', [\App\Http\Controllers\Agente\ConciliacaoController::class, 'store'])->name('conciliacoes.abrir');
            Route::put('/lotes/{id}/itens', [$lotes, 'salvarItens'])->whereNumber('id')->name('lotes.itens');
            Route::delete('/lotes/{id}', [$lotes, 'descartar'])->whereNumber('id')->name('lotes.descartar');
            Route::post('/lotes/{id}/previa', [$lotes, 'previa'])->whereNumber('id')->name('lotes.previa');
        });

        Route::middleware('ability:' . \App\Support\Agente\Habilidades::EFETIVAR)->group(function () use ($ofx, $lotes) {
            Route::post('/ofx/{id}/efetivar', [$ofx, 'efetivar'])->whereNumber('id')->name('ofx.efetivar');
            Route::post('/lotes/{id}/efetivar', [$lotes, 'efetivar'])->whereNumber('id')->name('lotes.efetivar');
            Route::post('/lotes/{id}/desfazer', [$lotes, 'desfazer'])->whereNumber('id')->name('lotes.desfazer');
        });
    });

Route::post('/login', [\App\Http\Controllers\Auth\AuthenticatedSessionController::class, 'store'])
    ->name('login');
Route::post('/cadastro', [RegisteredUserController::class, 'store'])
    ->name('register');
