<?php

return [

    /*
     * Para onde o login OAuth pode devolver o usuário. Só os aplicativos suportados e o
     * computador local: um endereço fora desta lista não consegue nem se registrar.
     */
    'redirect_domains' => [
        'https://claude.ai',
        'https://claude.com',
        'https://chatgpt.com',
        'http://localhost',
        'http://127.0.0.1',
    ],

    'custom_schemes' => [],

    'authorization_server' => null,

];
