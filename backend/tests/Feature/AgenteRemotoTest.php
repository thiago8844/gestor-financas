<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\ConexaoAgente;
use App\Models\Conta;
use App\Models\LoteAgente;
use App\Models\OperacaoAgente;
use App\Models\Transacao;
use App\Models\User;
use App\Support\Agente\Habilidades;
use phpseclib4\Crypt\RSA;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Acesso remoto (fase 6): OAuth de ponta a ponta e as ferramentas MCP em /mcp. */
class AgenteRemotoTest extends TestCase
{
    use RefreshDatabase;

    private const VOLTA = 'https://claude.ai/api/mcp/auth_callback';

    private Conta $conta;
    private User $usuario;

    private static ?array $chaves = null;

    protected function setUp(): void
    {
        // As rotas do acesso remoto só existem com a chave ligada na inicialização.
        $this->ligar($this->name() === 'desligado_nenhuma_rota_do_acesso_remoto_existe' ? 'false' : 'true');
        parent::setUp();

        $this->travelTo('2026-10-20 12:00:00');
        [$privada, $publica] = self::chaves();
        config(['passport.private_key' => $privada, 'passport.public_key' => $publica]);

        $this->conta = Conta::factory()->create();
        $this->usuario = $this->conta->user;
        $this->usuario->forceFill(['password' => 'senha-de-teste-1'])->save();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('MCP_REMOTO_ATIVO');
        unset($_ENV['MCP_REMOTO_ATIVO'], $_SERVER['MCP_REMOTO_ATIVO']);
    }

    private function ligar(string $valor): void
    {
        putenv("MCP_REMOTO_ATIVO={$valor}");
        $_ENV['MCP_REMOTO_ATIVO'] = $_SERVER['MCP_REMOTO_ATIVO'] = $valor;
    }

    private static function chaves(): array
    {
        if (self::$chaves === null) {
            // Mesmo gerador do passport:keys; não depende do openssl.cnf da máquina.
            $chave = RSA::createKey(2048);
            self::$chaves = [(string) $chave, (string) $chave->getPublicKey()];
        }

        return self::$chaves;
    }

    private function registrar(string $volta = self::VOLTA): TestResponse
    {
        return $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [$volta]]);
    }

    private function pedidoDeAutorizacao(string $cliente, string $verificador, array $extra = []): string
    {
        return '/oauth/authorize?' . http_build_query([
            'response_type' => 'code', 'client_id' => $cliente, 'redirect_uri' => self::VOLTA, 'scope' => 'mcp:use',
            'state' => 'estado-1', 'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verificador, true)), '+/', '-_'), '='),
            ...$extra,
        ]);
    }

    /** Registro, login, autorização e troca do código, como o aplicativo remoto faz. */
    private function conectar(): array
    {
        $cliente = $this->registrar()->assertCreated()->json('client_id');
        $verificador = Str::random(64);
        $pedido = $this->pedidoDeAutorizacao($cliente, $verificador);

        $this->get($pedido)->assertRedirect(route('mcp.entrar'));
        $this->post('/oauth/entrar', ['email' => $this->usuario->email, 'password' => 'senha-de-teste-1'])
            ->assertRedirect();

        $tela = $this->get($pedido)->assertOk()->assertSee('Autorizar Claude?')->assertHeader('X-Frame-Options', 'DENY');
        preg_match('/name="auth_token" value="([^"]+)"/', $tela->getContent(), $achado);

        $destino = $this->post('/oauth/authorize', ['state' => 'estado-1', 'client_id' => $cliente, 'auth_token' => $achado[1]])
            ->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::VOLTA, $destino);
        parse_str((string) parse_url($destino, PHP_URL_QUERY), $retorno);

        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $cliente, 'redirect_uri' => self::VOLTA,
            'code_verifier' => $verificador, 'code' => $retorno['code'],
        ])->assertOk()->json();

        return [...$tokens, 'client_id' => $cliente];
    }

    private function mcp(?string $token, string $metodo, array $params = []): TestResponse
    {
        // Cada chamada é um pedido novo: sem sessão da tela e sem usuário guardado em memória.
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(array_filter([
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => $token ? "Bearer {$token}" : null,
        ]))->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $metodo, 'params' => (object) $params]);
    }

    private function chamar(string $token, string $ferramenta, array $args = []): array
    {
        $resposta = $this->mcp($token, 'tools/call', ['name' => $ferramenta, 'arguments' => (object) $args])->assertOk();
        $this->assertNull($resposta->json('error'), (string) $resposta->getContent());

        return [
            'erro' => (bool) $resposta->json('result.isError'),
            'dados' => json_decode($resposta->json('result.content.0.text'), true),
        ];
    }

    private function comoTela(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->withToken($this->usuario->createToken('web', ['*'])->plainTextToken);
    }

    #[Test]
    public function desligado_nenhuma_rota_do_acesso_remoto_existe(): void
    {
        $this->postJson('/mcp', [])->assertNotFound();
        $this->registrar()->assertNotFound();
        $this->post('/oauth/token', [])->assertNotFound();
        $this->get('/oauth/authorize')->assertNotFound();
        $this->get('/oauth/entrar')->assertNotFound();
        $this->get('/.well-known/oauth-protected-resource')->assertNotFound();
    }

    #[Test]
    public function sem_token_responde_401_apontando_como_autenticar(): void
    {
        $this->mcp(null, 'tools/list')->assertUnauthorized()->assertHeader(
            'WWW-Authenticate',
            'Bearer realm="mcp", resource_metadata="' . url('/.well-known/oauth-protected-resource/mcp') . '"'
        );

        $this->get('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJsonPath('resource', url('/mcp'));
        $this->get('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])
            ->assertJsonPath('registration_endpoint', url('/oauth/register'));
    }

    #[Test]
    public function so_registra_aplicativo_que_volta_para_endereco_permitido(): void
    {
        $this->registrar('https://claude.ai.exemplo.test/cb')->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
        $this->registrar('https://exemplo.test/cb')->assertStatus(400);
        $this->registrar('http://127.0.0.1:5555/callback')->assertCreated();
    }

    #[Test]
    public function autorizacao_exige_pkce_e_senha_correta(): void
    {
        $cliente = $this->registrar()->json('client_id');

        $semPkce = '/oauth/authorize?' . http_build_query([
            'response_type' => 'code', 'client_id' => $cliente, 'redirect_uri' => self::VOLTA, 'scope' => 'mcp:use',
        ]);
        $resposta = $this->get($semPkce);
        $this->assertStringContainsString('invalid_request', $resposta->headers->get('Location') . $resposta->getContent());

        $this->post('/oauth/entrar', ['email' => $this->usuario->email, 'password' => 'errada'])->assertSessionHasErrors('email');
        $this->assertGuest('mcp_web');

        foreach (range(1, 5) as $tentativa) {
            $ultima = $this->post('/oauth/entrar', ['email' => $this->usuario->email, 'password' => 'errada']);
        }

        $ultima->assertTooManyRequests();
    }

    #[Test]
    public function conexao_nova_le_e_rascunha_mas_nao_efetiva(): void
    {
        $token = $this->conectar()['access_token'];
        $categoria = Categoria::create(['user_id' => $this->usuario->id, 'name' => 'MERCADO']);

        $ferramentas = $this->mcp($token, 'tools/list')->assertOk()->json('result.tools');
        $this->assertCount(15, $ferramentas);
        $this->assertNotContains('gestor_ler_documento', array_column($ferramentas, 'name'));

        $contexto = $this->chamar($token, 'gestor_contexto');
        $this->assertFalse($contexto['erro']);
        $this->assertFalse($contexto['dados']['pode_efetivar']);

        $lote = $this->chamar($token, 'gestor_abrir_lote', ['ref_cliente' => 'remoto-1'])['dados']['data'];
        $salvo = $this->chamar($token, 'gestor_salvar_itens', [
            'alvo' => "lote:{$lote['id']}", 'versao' => $lote['versao'], 'itens' => [[
                'ref' => 'a', 'acao' => 'DESPESA', 'descricao' => 'Feira', 'valor_centavos' => 5000, 'data' => '2026-10-05',
                'conta_id' => $this->conta->id, 'category_id' => $categoria->id, 'pago' => true,
            ]],
        ]);
        $this->assertFalse($salvo['erro'], json_encode($salvo));

        $previa = $this->chamar($token, 'gestor_previa_efetivacao', ['alvo' => "lote:{$lote['id']}"])['dados'];
        $efetivar = [
            'alvo' => "lote:{$lote['id']}", 'versao' => $previa['versao'], 'codigo_confirmacao' => $previa['codigo_confirmacao'],
        ];

        $negado = $this->chamar($token, 'gestor_efetivar', $efetivar);
        $this->assertTrue($negado['erro']);
        $this->assertSame('SEM_PERMISSAO', $negado['dados']['codigo']);
        $this->assertSame(0, Transacao::count());

        // Só a tela libera.
        $this->comoTela();
        $conexao = $this->getJson('/api/conexoes-agente')->assertOk()->assertJsonPath('ativo', true)->json('data.0');
        $this->assertFalse($conexao['pode_efetivar']);
        $this->patchJson("/api/conexoes-agente/{$conexao['id']}", ['pode_efetivar' => true])->assertOk();

        $efetivado = $this->chamar($token, 'gestor_efetivar', $efetivar);
        $this->assertFalse($efetivado['erro'], json_encode($efetivado));
        $this->assertSame(1, Transacao::count());

        $this->assertDatabaseHas('agent_operations', [
            'user_id' => $this->usuario->id, 'operation' => 'agente.lotes.efetivar', 'token_id' => null,
            'token_name' => 'remoto: Claude', 'http_status' => 200,
        ]);
        $this->assertSame(1, OperacaoAgente::where('operation', 'agente.lotes.efetivar')->where('http_status', 403)->count());
    }

    #[Test]
    public function registra_emprestimo_e_le_contratos_pelo_acesso_remoto(): void
    {
        $token = $this->conectar()['access_token'];
        $contrato = [
            'valor_centavos' => 100000, 'data' => '2026-10-20', 'tipo_juros' => 'SEM_JUROS', 'modalidade' => 'SAC',
            'parcelas' => 4, 'primeiro_vencimento' => '2026-11-20',
        ];

        $simulado = $this->chamar($token, 'gestor_simular_emprestimo', $contrato);
        $this->assertFalse($simulado['erro'], json_encode($simulado));
        $this->assertCount(4, $simulado['dados']['parcelas']);

        $lote = $this->chamar($token, 'gestor_abrir_lote', ['ref_cliente' => 'c1', 'tipo' => 'CONTRATOS'])['dados']['data'];
        $salvo = $this->chamar($token, 'gestor_salvar_itens', [
            'alvo' => "lote:{$lote['id']}", 'versao' => $lote['versao'], 'itens' => [[
                ...$contrato, 'ref' => 'e', 'acao' => 'CRIAR_EMPRESTIMO', 'direcao' => 'TOMADO', 'contraparte' => 'Ana',
                'movimentar_conta' => false,
            ]],
        ]);
        $this->assertFalse($salvo['erro'], json_encode($salvo));
        $previa = $this->chamar($token, 'gestor_previa_efetivacao', ['alvo' => "lote:{$lote['id']}"]);
        $this->assertSame(100000, $previa['dados']['operacoes'][0]['cronograma']['a_pagar_centavos']);

        $this->assertSame([], $this->chamar($token, 'gestor_ver_emprestimos')['dados']['data']);
        $this->assertSame([], $this->chamar($token, 'gestor_ver_recorrencias', ['ativa' => true])['dados']['data']);
        $this->assertSame('DADOS_INVALIDOS', $this->chamar($token, 'gestor_ver_emprestimos', ['emprestimo_id' => '1/../2'])['dados']['codigo']);
        $this->assertSame('NAO_ENCONTRADO', $this->chamar($token, 'gestor_ver_recorrencias', ['recorrencia_id' => 99])['dados']['codigo']);
    }

    #[Test]
    public function nao_alcanca_dados_de_outro_usuario_nem_caminhos_fora_do_alvo(): void
    {
        $token = $this->conectar()['access_token'];
        $alheio = LoteAgente::create([
            'user_id' => User::factory()->create()->id, 'tipo' => LoteAgente::AVULSO, 'ref_cliente' => 'x',
        ]);

        $this->assertSame('NAO_ENCONTRADO', $this->chamar($token, 'gestor_ver_lote', ['alvo' => "lote:{$alheio->id}"])['dados']['codigo']);

        foreach (['lote:1/../../contexto', 'lote:abc', "lote:1\n", 'conta:1'] as $alvo) {
            $this->assertSame('DADOS_INVALIDOS', $this->chamar($token, 'gestor_previa_efetivacao', ['alvo' => $alvo])['dados']['codigo']);
        }

        $this->assertSame(
            'DADOS_INVALIDOS',
            $this->chamar($token, 'gestor_desfazer', ['alvo' => 'ofx:1'])['dados']['codigo']
        );
    }

    #[Test]
    public function extrato_enviado_pela_tela_e_analisado_antes_de_efetivar(): void
    {
        Storage::fake('local');
        $token = $this->conectar()['access_token'];

        $this->comoTela();
        $arquivo = UploadedFile::fake()->createWithContent('extrato.ofx', file_get_contents(base_path('tests/Fixtures/Ofx/checking_sgml_v1.ofx')));
        $id = $this->post('/api/importacoes-ofx', ['arquivo' => $arquivo, 'conta_id' => $this->conta->id], ['Accept' => 'application/json'])
            ->assertSuccessful()->json('data.id');
        $alvo = "ofx:{$id}";

        $this->assertSame('NAO_ANALISADA', $this->chamar($token, 'gestor_previa_efetivacao', ['alvo' => $alvo])['dados']['codigo']);

        $analise = $this->chamar($token, 'gestor_analisar_ofx', ['alvo' => $alvo]);
        $this->assertFalse($analise['erro'], json_encode($analise));

        // Analisado, a prévia roda e as linhas sem categoria seguem pedindo decisão.
        $previa = $this->chamar($token, 'gestor_previa_efetivacao', ['alvo' => $alvo]);
        $this->assertFalse($previa['erro'], json_encode($previa));
        $this->assertSame(2, $previa['dados']['contagens']['revisar']);
        $this->assertNull($previa['dados']['codigo_confirmacao']);
        // Repetir não muda o rascunho.
        $this->assertSame(
            $analise['dados']['data']['versao'],
            $this->chamar($token, 'gestor_analisar_ofx', ['alvo' => $alvo])['dados']['data']['versao']
        );
    }

    #[Test]
    public function revogar_pela_tela_derruba_o_acesso_e_a_renovacao(): void
    {
        $tokens = $this->conectar();
        $this->mcp($tokens['access_token'], 'tools/list')->assertOk();

        $this->comoTela();
        $this->deleteJson('/api/conexoes-agente/' . ConexaoAgente::sole()->id)->assertOk();

        $this->mcp($tokens['access_token'], 'tools/list')->assertUnauthorized();
        $this->flushHeaders();
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token', 'client_id' => $tokens['client_id'], 'refresh_token' => $tokens['refresh_token'],
        ])->assertStatus(400);
        $this->assertSame(0, ConexaoAgente::count());
    }

    #[Test]
    public function os_dois_tipos_de_token_nao_se_misturam(): void
    {
        $token = $this->conectar()['access_token'];

        foreach (['/api/user', '/api/contas', '/api/conexoes-agente', '/api/agente/v1/contexto'] as $rota) {
            $this->app['auth']->forgetGuards();
            $this->flushSession();
            $this->withToken($token)->getJson($rota)->assertUnauthorized();
        }

        $agente = $this->usuario->createToken('ponte', Habilidades::paraNovoToken(true))->plainTextToken;
        $this->mcp($agente, 'tools/list')->assertUnauthorized();

        // A sessão do login OAuth não vale como sessão da API.
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->actingAs(\App\Models\UsuarioMcp::findOrFail($this->usuario->id), 'mcp_web');
        $this->app['auth']->shouldUse('web');
        $this->getJson('/api/contas')->assertUnauthorized();
    }
}
