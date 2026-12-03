@extends('mcp.pagina')

@section('titulo', 'Autorizar acesso')

@section('conteudo')
    <h1>Autorizar {{ $client->name }}?</h1>
    <p>Conta: <strong>{{ $user->email }}</strong></p>
    <p>O aplicativo poderá <strong>consultar suas finanças</strong> e <strong>preparar rascunhos</strong> para você revisar.</p>
    <p class="nota">Gravar lançamentos fica bloqueado até você liberar em Configurações &gt; Acesso de agentes.</p>
    <p class="nota">Depois de autorizar você volta para <code>{{ parse_url($client->redirect_uris[0] ?? '', PHP_URL_HOST) }}</code>. Não autorize se não reconhecer esse endereço.</p>

    <form method="POST" action="{{ route('passport.authorizations.approve') }}">
        @csrf
        <input type="hidden" name="state" value="{{ $request->state }}">
        <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
        <input type="hidden" name="auth_token" value="{{ $authToken }}">
        <button type="submit">Autorizar</button>
    </form>

    <form method="POST" action="{{ route('passport.authorizations.deny') }}">
        @csrf
        @method('DELETE')
        <input type="hidden" name="state" value="{{ $request->state }}">
        <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
        <input type="hidden" name="auth_token" value="{{ $authToken }}">
        <button type="submit" class="secundario">Recusar</button>
    </form>
@endsection
