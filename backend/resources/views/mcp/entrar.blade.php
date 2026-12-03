@extends('mcp.pagina')

@section('titulo', 'Entrar')

@section('conteudo')
    @auth('mcp_web')
        <h1>Você entrou</h1>
        <p class="nota">Volte ao aplicativo e inicie a conexão de novo.</p>
    @else
        <h1>Entrar no Gestor de Finanças</h1>
        <p class="nota">Um aplicativo pediu acesso às suas finanças. Se você não iniciou essa conexão agora, feche esta página.</p>

        <form method="POST" action="{{ route('mcp.entrar') }}">
            @csrf
            <label for="email">E-mail</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">
            <label for="password">Senha</label>
            <input id="password" type="password" name="password" required autocomplete="current-password">
            @error('email')
                <p class="erro">{{ $message }}</p>
            @enderror
            <button type="submit">Entrar</button>
        </form>
    @endauth
@endsection
