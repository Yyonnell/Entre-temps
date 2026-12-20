<?php

/*
| Hachage des mots de passe : Argon2id (recommandation OWASP).
| Paramètres : 64 Mio de mémoire, 4 itérations, 1 fil. Laravel recalcule
| automatiquement l'empreinte à la connexion si ces paramètres changent.
*/
return [
    'driver' => env('HASH_DRIVER', 'argon2id'),

    'bcrypt' => [
        'rounds' => env('BCRYPT_ROUNDS', 12),
        'verify' => true,
        'limit' => null,
    ],

    'argon' => [
        'memory' => (int) env('ARGON_MEMORY', 65536),
        'threads' => (int) env('ARGON_THREADS', 1),
        'time' => (int) env('ARGON_TIME', 4),
        'verify' => true,
    ],

    'rehash_on_login' => true,
];
