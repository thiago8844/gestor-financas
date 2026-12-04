import PageLayout from "../../layouts/PageLayout";
import { useForm, Controller } from "react-hook-form";
import InputMoeda from "../../components/InputMoeda";
import { zodResolver } from "@hookform/resolvers/zod";
import { FieldError } from "../../components/FieldError";
import { useMutation } from "@tanstack/react-query";
import { defaultFormErrorHandler } from "../../utils/formErrorHandlers";
import type { AxiosError } from "axios";

import type { Conta } from "../../types/conta";
import { criarTransacao, criarTransacaoParcelada } from "../../api/transacoes";
import { useNavigate } from "react-router-dom";
import { useState } from "react";
import { CategoriaAutocomplete } from "../Contas/components/CategoriaAutocomplete";
import { useFormularioTransacao } from "../../hooks/useFormularioDespesa";
import { ReceitaFormSchema, type ReceitaForm } from "../../schemas/receita";
import { agoraParaInput, convertCurrencyMaskToNumber } from "../../utils";
import { ParcelamentoFormSchema } from "../../schemas/parcelamento";
import { useParcelamento } from "../../hooks/useParcelamento";
import { CampoDataCompetencia } from "../../components/Listagens/CampoDataCompetencia";
import { ParcelamentoCampos } from "../../components/Parcelamento/ParcelamentoCampos";
import { toast } from "../../utils/toast";
import { CamposRecebimento } from "../../components/Receita/CamposRecebimento";

export function CadastrarReceita() {
  const { contas, orcamentos, isLoading, isError } = useFormularioTransacao();
  const [actionType, setActionType] = useState<"save" | "saveAndNew" | null>(
    null
  );
  const [formKey, setFormKey] = useState(0); // ✅ KEY PARA FORÇAR RE-RENDER
  const [isParcelado, setIsParcelado] = useState(false);
  const parcelamento = useParcelamento();

  const navigate = useNavigate();

  const {
    register,
    handleSubmit,
    setError,
    control,
    setValue,
    getValues,
    reset,
    unregister, // ✅ ADICIONA UNREGISTER
    watch,
    formState: { errors },
  } = useForm<ReceitaForm>({
    // @ts-expect-error TS não entende Zod transform string->number
    resolver: zodResolver(ReceitaFormSchema),
    defaultValues: {
      date: new Date().toISOString().slice(0, 16),
      status: 'PAID',
      type: 'INCOME'
    },
  });

  const { mutate, isPending } = useMutation({
    mutationFn: (data: ReceitaForm) => criarTransacao(data),
    onSuccess: () => {
      if (actionType === "save") {
        // Salvar e voltar para receitas
        toast.success("Receita criada com sucesso!");
        navigate("/receitas");
      } else if (actionType === "saveAndNew") {
        // Salvar e criar outra
        const keepFormChecked = (
          document.getElementById("keepForm") as HTMLInputElement
        )?.checked;

        if (keepFormChecked) {
          toast.success("Despesa criada! Dados mantidos para nova despesa.");

          unregister("amount");
          unregister("category_name");
          unregister("category_id");
          unregister("description");

          setTimeout(() => {
            setValue("description", "");
            setValue("category_name", "");
            setValue("category_id", null);
          }, 50);
        } else {
          toast.success("Despesa criada! Formulário limpo para nova despesa.");

          // 🔥 STEP 1: REMOVE OS CAMPOS PROBLEMÁTICOS
          unregister("amount");
          unregister("category_name");
          unregister("category_id");

          // 🔥 STEP 2: FORÇA RE-RENDER
          setFormKey((prev) => prev + 1);

          // 🔥 STEP 3: RESET APÓS RE-RENDER
          setTimeout(() => {
            reset({
              date: new Date().toISOString().slice(0, 16),
              account_id: "",
              description: "",
              budget_id: "",
              due_date: "",
              status: "PAID",
            });
          }, 100);
        }
      }

      // ✅ LIMPA O ESTADO DA AÇÃO
      setActionType(null);
    },
    onError: (error: AxiosError) => {
      setActionType(null); // ✅ LIMPA ESTADO EM CASO DE ERRO
      defaultFormErrorHandler(error, setError);
    },
  });

  // ✅ FUNÇÃO PARA SUBMETER COM AÇÃO ESPECÍFICA
  const onSubmitWithAction = (action: "save" | "saveAndNew") => {
    return handleSubmit((data) => {
      console.log("📋 Dados da despesa:", data);
      console.log("🎯 Ação:", action);

      setActionType(action); // ✅ DEFINE QUAL AÇÃO EXECUTAR
      mutate(data as unknown as ReceitaForm);
    });
  };

  const { mutate: mutateParcelado, isPending: isPendingParcelado } = useMutation({
    mutationFn: (data: ReturnType<typeof ParcelamentoFormSchema.parse>) =>
      criarTransacaoParcelada(data),
    onSuccess: () => {
      if (actionType === "save") {
        toast.success("Receita parcelada criada com sucesso!");
        navigate("/receitas");
      } else if (actionType === "saveAndNew") {
        toast.success("Receita parcelada criada! Preencha os dados da próxima.");
        setValue("description", "");
        setValue("category_name", "");
        setValue("category_id", null);
        parcelamento.reset();
      }

      setActionType(null);
    },
    onError: (error: AxiosError) => {
      setActionType(null);
      defaultFormErrorHandler(error, setError);
    },
  });

  const onSubmitParceladoWithAction = (action: "save" | "saveAndNew") => {
    return () => {
      const descricaoAtual = getValues("description");
      const accountIdAtual = getValues("account_id");
      const categoryIdAtual = getValues("category_id");
      const categoryNameAtual = getValues("category_name");

      let valido = true;

      if (!descricaoAtual) {
        setError("description", { message: "Descrição é obrigatória" });
        valido = false;
      }

      if (!accountIdAtual) {
        setError("account_id", { message: "Conta é obrigatória" });
        valido = false;
      }

      if (!valido) return;

      const resultado = ParcelamentoFormSchema.safeParse({
        description: descricaoAtual,
        account_id: accountIdAtual,
        category_id: categoryIdAtual,
        category_name: categoryNameAtual,
        type: "INCOME",
        accrual_date: getValues("accrual_date") || null,
        amount: convertCurrencyMaskToNumber(parcelamento.valorTotal) ?? undefined,
        installment_total: parcelamento.installmentTotal,
        parcelas: parcelamento.parcelas,
      });

      if (!resultado.success) {
        toast.warning("Confira os dados informados", { message: resultado.error.issues.map((issue) => issue.message).join("\n") });
        return;
      }

      setActionType(action);
      mutateParcelado(resultado.data);
    };
  };

  const handleSalvar = (action: "save" | "saveAndNew") => {
    if (isParcelado) {
      onSubmitParceladoWithAction(action)();
    } else {
      onSubmitWithAction(action)();
    }
  };

  if (isError) {
    return (
      <PageLayout title="Cadastrar Despesa" backTo="/despesas">
        <div className="alert alert-danger">
          Erro ao carregar dados necessários.
        </div>
      </PageLayout>
    );
  }

  const recebida = watch("status") !== "PENDING";

  return (
    <PageLayout
      loading={isLoading}
      title="Cadastrar Receita"
      backTo="/receitas"
    >
      <div className="container-fluid">
        <form key={formKey} className="container mt-4">
          {/* ✅ KEY PARA FORÇAR RE-RENDER COMPLETO */}
          {errors.root && (
            <div className="alert alert-danger">{errors.root.message}</div>
          )}

          <div className="row">
            {/* ✅ PRIMEIRA COLUNA */}
            <div className="col-lg-6">
              {/* Descrição */}
              <div className="mb-3">
                <label htmlFor="description" className="form-label">
                  Descrição <span className="text-danger">*</span>
                </label>
                <input
                  type="text"
                  id="description"
                  className="form-control"
                  placeholder="Descrição"
                  {...register("description")}
                />
                <FieldError>{errors.description?.message}</FieldError>
              </div>

              {/* Conta */}
              {/* Achar select com pesquisa */}
              <div className="mb-3">
                <label htmlFor="account_id" className="form-label">
                  Conta <span className="text-danger">*</span>
                </label>
                <select
                  id="account_id"
                  className="form-select"
                  {...register("account_id")}
                >
                  <option value="">Selecione uma conta</option>
                  {contas.map((conta: Conta) => (
                    <option key={conta.id} value={conta.id}>
                      {conta.name}
                    </option>
                  ))}
                </select>
                <FieldError>{errors.account_id?.message}</FieldError>
              </div>

              {/* Parcelar */}
              <div className="mb-3">
                <div className="form-check form-switch">
                  <input
                    id="isParcelado"
                    type="checkbox"
                    role="switch"
                    className="form-check-input"
                    checked={isParcelado}
                    onChange={(e) => setIsParcelado(e.target.checked)}
                  />
                  <label htmlFor="isParcelado" className="form-check-label">
                    Parcelar essa receita?
                  </label>
                </div>
              </div>

              <CampoDataCompetencia
                registro={register("accrual_date")}
                rotulo="Data de competência"
                mensagemErro={errors.accrual_date?.message}
              />

              {!isParcelado && (
                <>
                  {/* Valor */}
                  <div className="mb-3">
                    <label htmlFor="amount" className="form-label">
                      Valor <span className="text-danger">*</span>
                    </label>
                    <Controller
                      name="amount"
                      control={control}
                      render={({ field }) => (
                        <InputMoeda {...field} placeholder="0,00" />
                      )}
                    />
                    <FieldError>{errors.amount?.message}</FieldError>
                  </div>

                  <CamposRecebimento
                    recebida={recebida}
                    onChangeRecebida={(marcada) => {
                      setValue("status", marcada ? "PAID" : "PENDING");
                      setValue("date", marcada ? agoraParaInput() : "");
                    }}
                    registroData={register("date")}
                    registroVencimento={register("due_date")}
                    erroData={errors.date?.message}
                    erroVencimento={errors.due_date?.message}
                  />
                </>
              )}
            </div>
            <div className="col-lg-6">
              {/* Categoria */}
              <div className="mb-3">
                <label htmlFor="category_name" className="form-label">
                  Categoria
                </label>
                <Controller
                  name="category_name"
                  control={control}
                  render={({ field }) => (
                    <CategoriaAutocomplete
                      value={field.value || ""}
                      onChange={(categoryName, categoryId) => {
                        // ✅ ATUALIZA O NOME DA CATEGORIA NO FORM
                        field.onChange(categoryName);

                        // ✅ ATUALIZA O ID DA CATEGORIA SE EXISTIR
                        if (categoryId) {
                          // Se categoria existe, usa o ID
                          setValue("category_id", categoryId.toString());
                        } else {
                          // Se é nova categoria, limpa o ID
                          setValue("category_id", null);
                        }
                      }}
                      placeholder="Digite ou selecione uma categoria..."
                    />
                  )}
                />
                <FieldError>{errors.category_name?.message}</FieldError>
              </div>

              {/* Orçamento */}
              <div className="mb-3">
                <label htmlFor="budget_id" className="form-label">
                  Orçamento
                </label>
                <select id="budget_id" className="form-select" {...register("budget_id")}>
                  <option value="">Sem orçamento</option>
                  {orcamentos.map((orcamento) => (
                    <option key={orcamento.id} value={orcamento.id}>
                      {orcamento.name}
                    </option>
                  ))}
                </select>
                <FieldError>{errors.budget_id?.message}</FieldError>
              </div>

              {/* ACHAR OUTRO LUGAR PARA ESSAS DICAS 
              INFOS
              <div className="alert alert-info">
                <h6 className="alert-heading">
                  <i className="bi bi-info-circle me-2"></i>
                  Dicas
                </h6>
                <ul className="mb-0 small">
                  <li>Use descrições claras para facilitar a busca</li>
                  <li>Categorias ajudam na organização dos gastos</li>
                  <li>Orçamentos controlam seus limites mensais</li>
                </ul>
              </div>
              */}
            </div>
          </div>

          {isParcelado && (
            <div className="row">
              <div className="col-12">
                <ParcelamentoCampos parcelamento={parcelamento} />
              </div>
            </div>
          )}

          {/* ✅ BOTÕES DE AÇÃO */}
          <div className="row mt-4">
            <div className="col-12 mb-3">
              <div className="d-flex justify-content-end">
                <div className="form-check">
                  <input
                    type="checkbox"
                    name="keepForm"
                    id="keepForm"
                    className="form-check-input"
                  />
                  <label htmlFor="keepForm" className="form-check-label">
                    Manter dados da receita antiga preenchidos ao criar uma nova
                  </label>
                </div>
              </div>
            </div>
            <div className="col-12">
              <div className="d-flex gap-2 justify-content-end">
                <button
                  type="button"
                  className="btn btn-secondary text-white"
                  onClick={() => navigate("/despesas")}
                  disabled={isPending || isPendingParcelado}
                >
                  <i className="bi bi-x-circle me-2"></i>
                  Cancelar
                </button>

                {/* ✅ SALVAR E CRIAR OUTRA */}
                <button
                  type="button"
                  className="btn btn-primary"
                  onClick={() => handleSalvar("saveAndNew")}
                  disabled={isPending || isPendingParcelado}
                >
                  {(isPending || isPendingParcelado) && actionType === "saveAndNew" ? (
                    <>
                      <span className="spinner-border spinner-border-sm me-2"></span>
                      Salvando...
                    </>
                  ) : (
                    <>
                      <i className="bi bi-copy me-2"></i>
                      Salvar e Criar outra
                    </>
                  )}
                </button>

                {/* ✅ SALVAR E VOLTAR */}
                <button
                  type="button"
                  className="btn btn-success"
                  onClick={() => handleSalvar("save")}
                  disabled={isPending || isPendingParcelado}
                >
                  {(isPending || isPendingParcelado) && actionType === "save" ? (
                    <>
                      <span className="spinner-border spinner-border-sm me-2"></span>
                      Salvando...
                    </>
                  ) : (
                    <>
                      <i className="bi bi-check-circle me-2"></i>
                      Salvar Receita
                    </>
                  )}
                </button>
              </div>
            </div>
          </div>
        </form>
      </div>
    </PageLayout>
  );
}
