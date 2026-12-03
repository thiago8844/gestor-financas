<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('titulo') · Gestor de Finanças</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #f4f5f7; color: #1f2430; margin: 0; padding: 24px; }
        main { max-width: 420px; margin: 6vh auto; background: #fff; border: 1px solid #dfe2e8; border-radius: 10px; padding: 24px; }
        h1 { font-size: 1.25rem; margin: 0 0 12px; }
        label { display: block; font-size: .875rem; margin: 12px 0 4px; }
        input { width: 100%; box-sizing: border-box; padding: 10px; border: 1px solid #c5cad3; border-radius: 6px; font-size: 1rem; }
        button { width: 100%; margin-top: 14px; padding: 11px; border: 0; border-radius: 6px; font-size: 1rem; background: #2456d6; color: #fff; cursor: pointer; }
        button.secundario { background: #e8eaf0; color: #1f2430; }
        .erro { color: #b3261e; font-size: .875rem; }
        .nota { color: #5a6172; font-size: .875rem; }
        code { word-break: break-all; }
    </style>
</head>
<body>
    <main>@yield('conteudo')</main>
</body>
</html>
