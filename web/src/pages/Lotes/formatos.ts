import { convertNumberToCurrencyMask } from "../../utils";

export const dataBr = (data: string) => data.split("-").reverse().join("/");

export const reais = (centavos: number) => `R$ ${convertNumberToCurrencyMask(centavos / 100)}`;
