import { Offcanvas } from "react-bootstrap";
import "../styles/components/sidebar.scss";
import { NavLink } from "react-router-dom";

export default function Sidebar({
  show,
  handleClose,
}: {
  show: boolean;
  handleClose: () => void;
}) {
  const linkClass = ({ isActive }: { isActive: boolean }) =>
    `nav-link rounded ${isActive ? "active" : ""}`;

  return (
    <Offcanvas show={show} onHide={handleClose} id="main-sidebar">
      <Offcanvas.Header closeButton>
        <Offcanvas.Title>
          <span className="fw-bold">Gestor Finanças</span>
        </Offcanvas.Title>
      </Offcanvas.Header>

      <Offcanvas.Body>
        <nav className="nav flex-column gap-1">
          <NavLink to="/" end onClick={handleClose} className={linkClass}>
            <i className="bi bi-house"></i> Dashboard
          </NavLink>

          <NavLink to="/contas" onClick={handleClose} className={linkClass}>
            <i className="bi bi-wallet2"></i> Contas
          </NavLink>

          <NavLink to="/cartoes" onClick={handleClose} className={linkClass}>
            <i className="bi bi-credit-card"></i> Cartões
          </NavLink>

          <NavLink to="/despesas" onClick={handleClose} className={linkClass}>
            <i className="bi bi-arrow-down-circle"></i> Despesas
          </NavLink>

          <NavLink to="/receitas" onClick={handleClose} className={linkClass}>
            <i className="bi bi-arrow-up-circle"></i> Receitas
          </NavLink>

          <NavLink to="/transferencias" onClick={handleClose} className={linkClass}>
            <i className="bi bi-arrow-left-right"></i> Transferências
          </NavLink>

          <NavLink to="/recorrencias" onClick={handleClose} className={linkClass}>
            <i className="bi bi-arrow-repeat"></i> Recorrências
          </NavLink>

          <NavLink to="/emprestimos" onClick={handleClose} className={linkClass}>
            <i className="bi bi-cash-coin"></i> Empréstimos
          </NavLink>

          <NavLink to="/consultor" onClick={handleClose} className={linkClass}>
            <i className="bi bi-chat-text"></i> Consultor IA
          </NavLink>

          <NavLink to="/categorias" onClick={handleClose} className={linkClass}>
            <i className="bi bi-tags"></i> Categorias
          </NavLink>

          <NavLink to="/orcamentos" onClick={handleClose} className={linkClass}>
            <i className="bi bi-pie-chart"></i> Orçamentos
          </NavLink>

          <NavLink to="/importacoes-ofx" onClick={handleClose} className={linkClass}>
            <i className="bi bi-file-earmark-arrow-up"></i> Importar Extrato
          </NavLink>

          <NavLink to="/lotes" onClick={handleClose} className={linkClass}>
            <i className="bi bi-robot"></i> Lançamentos do Agente
          </NavLink>

          <NavLink to="/conciliacao" onClick={handleClose} className={linkClass}>
            <i className="bi bi-shield-check"></i> Conciliação
          </NavLink>

          <NavLink to="/relatorios" onClick={handleClose} className={linkClass}>
            <i className="bi bi-bar-chart"></i> Relatórios
          </NavLink>
        </nav>
      </Offcanvas.Body>
    </Offcanvas>
  );
}
