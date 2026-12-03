import { describe, expect, it } from "vitest";
import { orientacaoMotivo, paraRevisar, rotuloMotivo } from "./revisaoOfx";

describe("revisão de importação OFX", () => {
  it("rotula o motivo e não mostra nada sem motivo", () => {
    expect(rotuloMotivo("PAGAMENTO_DE_FATURA")).toBe("pagamento de fatura");
    expect(rotuloMotivo(null)).toBeNull();
    expect(orientacaoMotivo("JA_CADASTRADA")).toBeNull();
  });

  it("filtra só pendentes com dúvida aberta", () => {
    const itens = [
      { id: 1, status: "PENDENTE" as const, revisar: true },
      { id: 2, status: "PENDENTE" as const, revisar: false },
      { id: 3, status: "DUPLICADA" as const, revisar: true },
    ];

    expect(paraRevisar(itens).map((i) => i.id)).toEqual([1]);
  });
});
