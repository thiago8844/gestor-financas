import type { UseFormRegisterReturn } from "react-hook-form";
import { FieldError } from "../FieldError";

interface CamposRecebimentoProps {
  /** Prefixo dos ids, para vários formulários na mesma tela. */
  idPrefixo?: string;
  recebida: boolean;
  onChangeRecebida: (recebida: boolean) => void;
  registroData: UseFormRegisterReturn;
  registroVencimento: UseFormRegisterReturn;
  erroData?: string;
  erroVencimento?: string;
  /** Crédito de cartão: a situação segue a fatura. */
  travado?: boolean;
}

// Situação da receita: recebida pede a data em que o dinheiro entrou; pendente, a data prevista.
export function CamposRecebimento({
  idPrefixo = "",
  recebida,
  onChangeRecebida,
  registroData,
  registroVencimento,
  erroData,
  erroVencimento,
  travado = false,
}: CamposRecebimentoProps) {
  const idSituacao = `${idPrefixo}recebida`;
  const idData = `${idPrefixo}date`;
  const idVencimento = `${idPrefixo}due_date`;

  return (
    <>
      <div className="mb-3">
        <div className="form-check form-switch">
          <input
            id={idSituacao}
            type="checkbox"
            role="switch"
            className="form-check-input"
            checked={recebida}
            disabled={travado}
            onChange={(e) => onChangeRecebida(e.target.checked)}
          />
          <label htmlFor={idSituacao} className="form-check-label">
            Recebida?
          </label>
        </div>
        {travado && <div className="form-text">A situação deste crédito segue a fatura do cartão.</div>}
      </div>

      {/* As duas datas ficam montadas: esconder em vez de remover preserva o valor no formulário. */}
      <div className={`mb-3 ${recebida ? "" : "d-none"}`}>
        <label htmlFor={idData} className="form-label">
          Data do recebimento <span className="text-danger">*</span>
        </label>
        <input type="datetime-local" id={idData} className="form-control" {...registroData} />
        <FieldError>{erroData}</FieldError>
      </div>

      <div className={`mb-3 ${recebida ? "d-none" : ""}`}>
        <label htmlFor={idVencimento} className="form-label">
          Data prevista para receber <span className="text-danger">*</span>
        </label>
        <input type="datetime-local" id={idVencimento} className="form-control" {...registroVencimento} />
        <div className="form-text">Se passar dessa data sem você marcar como recebida, você será notificado.</div>
        <FieldError>{erroVencimento}</FieldError>
      </div>
    </>
  );
}
