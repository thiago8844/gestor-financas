import { describe, expect, it } from "vitest";
import { ReceitaFormSchema } from "./receita";

const base = { description: "Freela", account_id: "1", amount: "300,00" };

describe("ReceitaFormSchema", () => {
  it("aceita receita pendente sem data de recebimento", () => {
    const r = ReceitaFormSchema.safeParse({ ...base, status: "PENDING", date: "", due_date: "2026-12-10T10:00" });

    expect(r.success).toBe(true);
    expect(r.data?.status).toBe("PENDING");
  });

  it("exige data prevista na receita pendente", () => {
    const r = ReceitaFormSchema.safeParse({ ...base, status: "PENDING", due_date: "" });

    expect(r.error?.issues.map((i) => i.path[0])).toEqual(["due_date"]);
  });

  it("exige data de recebimento na receita recebida", () => {
    const r = ReceitaFormSchema.safeParse({ ...base, status: "PAID", date: "" });

    expect(r.error?.issues.map((i) => i.path[0])).toEqual(["date"]);
  });
});
