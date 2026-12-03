import { createBrowserRouter } from "react-router-dom";
import { DefaultLayout } from "./layouts/DefaultLayout";
import { Dashboard } from "./pages/Dashboard/Dashboard";
import { GuestLayout } from "./layouts/GuestLayout";
import { Login } from "./pages/Login";
import { Cadastro } from "./pages/Cadastro";
import Page404 from "./pages/Page404";
import { ContaRoutes } from "./pages/Contas/ContaRoutes";

import Cadastrar from "./pages/Contas/Cadastrar";
import Editar from "./pages/Contas/Editar";

import { CartaoRoutes } from "./pages/Cartoes/CartaoRoutes";
import { ListagemCartoes } from "./pages/Cartoes/ListagemCartoes";
import CadastrarCartao from "./pages/Cartoes/Cadastrar";
import EditarCartao from "./pages/Cartoes/Editar";

import { EditarDespesa } from "./pages/Despesa/EditarDespesa";
import { EditarGrupoParcelas } from "./pages/Parcelas/EditarGrupoParcelas";
import { DespesaRoute } from "./pages/Despesa/DespesaRoute";
import { ListagemDespesa } from "./pages/Despesa/ListagemDespesa";
import { CadastrarDespesa } from "./pages/Despesa/CadastrarDespesa";
import { EditarMultiplasDespesas } from "./pages/Despesa/EditarMultiplasDespesas";
import { TesteCategoria } from "./pages/Contas/components/CategoriaAutocomplete";
import TesteTabela from "./pages/TesteTabela";
import { ListagemContas } from "./pages/Contas/ListagemContas";
import { ReceitaRoute } from "./pages/Receita/ReceitaRoute";
import { ListagemReceita } from "./pages/Receita/ListagemReceita";
import { CadastrarReceita } from "./pages/Receita/CadastrarReceita";
import { EditarReceita } from "./pages/Receita/EditarReceita";
import { EditarMultiplasReceitas } from "./pages/Receita/EditarMultiplasReceitas";
import { ConsultorPage } from "./pages/Consultor/ConsultorPage";
import { CategoriaRoutes } from "./pages/Categorias/CategoriaRoutes";
import { ListagemCategorias } from "./pages/Categorias/ListagemCategorias";
import Page403 from "./pages/Page403";
import { EmprestimosRoute } from "./pages/Emprestimos/EmprestimosRoute";
import { ListagemEmprestimos } from "./pages/Emprestimos/ListagemEmprestimos";
import { CadastrarEmprestimo } from "./pages/Emprestimos/CadastrarEmprestimo";
import { EditarEmprestimo } from "./pages/Emprestimos/EditarEmprestimo";
import { DetalheEmprestimo } from "./pages/Emprestimos/DetalheEmprestimo";
import { RecorrenciaRoute } from "./pages/Recorrencia/RecorrenciaRoute";
import { ListagemRecorrencia } from "./pages/Recorrencia/ListagemRecorrencia";
import { CadastrarRecorrencia } from "./pages/Recorrencia/CadastrarRecorrencia";
import { EditarRecorrencia } from "./pages/Recorrencia/EditarRecorrencia";
import { OrcamentoRoute } from "./pages/Orcamento/OrcamentoRoute";
import { ListagemOrcamento } from "./pages/Orcamento/ListagemOrcamento";
import { CadastrarOrcamento } from "./pages/Orcamento/CadastrarOrcamento";
import { EditarOrcamento } from "./pages/Orcamento/EditarOrcamento";
import { DetalheOrcamento } from "./pages/Orcamento/DetalheOrcamento";
import { ImportacaoOfxRoute } from "./pages/ImportacaoOfx/ImportacaoOfxRoute";
import { HistoricoImportacoesOfx } from "./pages/ImportacaoOfx/HistoricoImportacoesOfx";
import { UploadOfx } from "./pages/ImportacaoOfx/UploadOfx";
import { RevisarImportacaoOfx } from "./pages/ImportacaoOfx/RevisarImportacaoOfx";
import { RelatoriosRoute } from "./pages/Relatorios/RelatoriosRoute";
import { ListagemRelatorios } from "./pages/Relatorios/ListagemRelatorios";
import { FluxoCaixaPage } from "./pages/Relatorios/FluxoCaixa/FluxoCaixaPage";
import { ResultadoFinanceiroPage } from "./pages/Relatorios/ResultadoFinanceiro/ResultadoFinanceiroPage";
import { AnaliseGastosPage } from "./pages/Relatorios/AnaliseGastos/AnaliseGastosPage";
import { CompromissosFuturosPage } from "./pages/Relatorios/CompromissosFuturos/CompromissosFuturosPage";
import { SimuladorFinanceiroPage } from "./pages/Relatorios/SimuladorFinanceiro/SimuladorFinanceiroPage";
import { TransferenciaRoute } from "./pages/Transferencia/TransferenciaRoute";
import { ListagemTransferencia } from "./pages/Transferencia/ListagemTransferencia";
import { CadastrarTransferencia } from "./pages/Transferencia/CadastrarTransferencia";
import { EditarTransferencia } from "./pages/Transferencia/EditarTransferencia";
import { Configuracoes } from "./pages/Configuracoes/Configuracoes";
import { LotesRoute } from "./pages/Lotes/LotesRoute";
import { ListagemLotes } from "./pages/Lotes/ListagemLotes";
import { RevisarLote } from "./pages/Lotes/RevisarLote";
import { ConciliacaoRoute } from "./pages/Conciliacao/ConciliacaoRoute";
import { PainelFechamento } from "./pages/Conciliacao/PainelFechamento";
import { RevisarConciliacao } from "./pages/Conciliacao/RevisarConciliacao";
import { ToastsDemo } from "./pages/Dev/ToastsDemo";

export const router = createBrowserRouter([
  {
    path: "/",
    element: <DefaultLayout />,
    children: [
      {
        path: "/",
        element: <Dashboard />,
      },
      // Demonstração dos toasts/alertas: só existe em desenvolvimento.
      ...(import.meta.env.DEV ? [{ path: "dev/toasts", element: <ToastsDemo /> }] : []),
      {
        path: "contas",
        element: <ContaRoutes />,
        children: [
          { path: "", element: <ListagemContas /> },
          { path: "cadastrar", element: <Cadastrar /> },
          { path: "editar/:id", element: <Editar /> },
        ],
      },
      {
        path: "cartoes",
        element: <CartaoRoutes />,
        children: [
          { path: "", element: <ListagemCartoes /> },
          { path: "cadastrar", element: <CadastrarCartao /> },
          { path: "editar/:id", element: <EditarCartao /> },
        ],
      },
      {
        path: "despesas",
        element: <DespesaRoute />,
        children: [
          { path: "", element: <ListagemDespesa /> },
          { path: "cadastrar", element: <CadastrarDespesa /> },
          { path: "editar/:id", element: <EditarDespesa /> },
          { path: "grupo/:grupo", element: <EditarGrupoParcelas /> },
          { path: "editar-multiplas", element: <EditarMultiplasDespesas /> },
        ],
      },
      {
        path: "receitas",
        element: <ReceitaRoute />,
        children: [
          { path: "", element: <ListagemReceita /> },
          { path: "cadastrar", element: <CadastrarReceita /> },
          { path: "editar/:id", element: <EditarReceita /> },
          { path: "grupo/:grupo", element: <EditarGrupoParcelas /> },
          { path: "editar-multiplas", element: <EditarMultiplasReceitas /> },
        ],
      },
      {
        path: "transferencias",
        element: <TransferenciaRoute />,
        children: [
          { path: "", element: <ListagemTransferencia /> },
          { path: "cadastrar", element: <CadastrarTransferencia /> },
          { path: "editar/:id", element: <EditarTransferencia /> },
        ],
      },
      {
        path: "categorias",
        element: <CategoriaRoutes />,
        children: [{ path: "", element: <ListagemCategorias /> }],
      },
      {
        path: "recorrencias",
        element: <RecorrenciaRoute />,
        children: [
          { path: "", element: <ListagemRecorrencia /> },
          { path: "cadastrar", element: <CadastrarRecorrencia /> },
          { path: "editar/:id", element: <EditarRecorrencia /> },
        ],
      },
      {
        path: "emprestimos",
        element: <EmprestimosRoute />,
        children: [
          { path: "", element: <ListagemEmprestimos /> },
          { path: "cadastrar", element: <CadastrarEmprestimo /> },
          { path: ":id", element: <DetalheEmprestimo /> },
          { path: ":id/editar", element: <EditarEmprestimo /> },
        ],
      },
      {
        path: "orcamentos",
        element: <OrcamentoRoute />,
        children: [
          { path: "", element: <ListagemOrcamento /> },
          { path: "cadastrar", element: <CadastrarOrcamento /> },
          { path: "editar/:id", element: <EditarOrcamento /> },
          { path: ":id", element: <DetalheOrcamento /> },
        ],
      },
      {
        path: "importacoes-ofx",
        element: <ImportacaoOfxRoute />,
        children: [
          { path: "", element: <HistoricoImportacoesOfx /> },
          { path: "nova", element: <UploadOfx /> },
          { path: ":id", element: <RevisarImportacaoOfx /> },
        ],
      },
      {
        path: "lotes",
        element: <LotesRoute />,
        children: [
          { path: "", element: <ListagemLotes /> },
          { path: ":id", element: <RevisarLote /> },
        ],
      },
      {
        path: "conciliacao",
        element: <ConciliacaoRoute />,
        children: [
          { path: "", element: <PainelFechamento /> },
          { path: ":id", element: <RevisarConciliacao /> },
        ],
      },
      {
        path: "relatorios",
        element: <RelatoriosRoute />,
        children: [
          { path: "", element: <ListagemRelatorios /> },
          { path: "fluxo-de-caixa", element: <FluxoCaixaPage /> },
          { path: "resultado-financeiro", element: <ResultadoFinanceiroPage /> },
          { path: "analise-gastos", element: <AnaliseGastosPage /> },
          { path: "compromissos-futuros", element: <CompromissosFuturosPage /> },
          { path: "simulador-financeiro", element: <SimuladorFinanceiroPage /> },
        ],
      },
      {
        path: "configuracoes",
        element: <Configuracoes />,
      },
      {
        path: "consultor",
        element: <ConsultorPage />,
      },
      {
        path: "/teste-categoria",
        element: <TesteCategoria />,
      },
      {
        path: "/teste-tabela",
        element: <TesteTabela />,
      },
    ],
  },
  {
    path: "/",
    element: <GuestLayout />,
    children: [
      {
        path: "/login",
        element: <Login />,
      },
      {
        path: "/cadastro",
        element: <Cadastro />,
      },
    ],
  },
  {
    path: "*",
    element: <Page404 />,
  },
  {
    path: "/acesso-negado",
    element: <Page403 />,
  },
]);
