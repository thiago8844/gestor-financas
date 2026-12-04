import { z } from "zod";
import { convertCurrencyMaskToNumber } from "../utils";

export const ReceitaFormSchema = z
  .object({
    description: z.string().min(1, "Descrição é obrigatória"),
    account_id: z.string().min(1, "Conta é obrigatória"),
    amount: z
      .string('É preciso definir um valor pra receita')
      .min(1, "Valor é obrigatório")
      .refine((val) => {
        // ✅ VALIDA A STRING ANTES DE TRANSFORMAR
        const numericValue = convertCurrencyMaskToNumber(val) ?? 0;
        return numericValue > 0;
      }, "Valor deve ser maior que zero")
      .transform((val) => convertCurrencyMaskToNumber(val)),
    date: z.string().nullable().optional(),
    due_date: z.string().nullable().optional(),
    accrual_date: z.string().nullable().optional(),
    category_id: z.string().nullable().optional(),
    category_name: z.string().optional(),
    type: z.literal("INCOME").default("INCOME"),
    status: z.enum(["PAID", "PENDING"]).default("PAID"),
    budget_id: z.string().nullable().optional(),
  })
  .refine((data) => data.status !== "PAID" || !!data.date, {
    message: "Informe a data em que a receita foi recebida",
    path: ["date"],
  })
  .refine((data) => data.status !== "PENDING" || !!data.due_date, {
    message: "Informe a data prevista para o recebimento",
    path: ["due_date"],
  });

export type ReceitaForm = z.infer<typeof ReceitaFormSchema>;
