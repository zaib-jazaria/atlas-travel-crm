<?php

return [
    'driver' => 'bcrypt',
    // The existing NestJS login shares this database and expects its original
    // Node bcrypt hashes. Do not rewrite those hashes during Laravel login.
    'rehash_on_login' => false,

    'bcrypt' => [
        'rounds' => env('BCRYPT_ROUNDS', 12),
        // Existing Atlas accounts use Node bcrypt hashes with the $2a$ prefix.
        // PHP password_verify validates these hashes, but Laravel's algorithm
        // metadata check does not recognise that legacy prefix.
        'verify' => false,
    ],
];
