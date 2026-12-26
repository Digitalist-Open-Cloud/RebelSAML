<?php

$config = [
    'admin' => ['core:AdminPassword'],
    'rebelsaml' => [
        'exampleauth:UserPass',
        'users' => [
            'anna:rebelsaml-test' => [
                'uid' => ['anna'],
                'email' => ['anna@example.org'],
                'groups' => ['Marketing', 'Sales'],
            ],
        ],
    ],
];
