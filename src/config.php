<?php

declare(strict_types=1);

return [
    'cache' => [
        'default'   => 'file',
        'namespace' => BASE_PATH,
        'pools'     => [
            'file' => [
                'adapter' => 'file',
                'ttl'     => 300,
                'options' => ['directory' => BASE_PATH . '/storage/cache'],
            ],
            'memory' => [
                'adapter' => 'memory',
                'ttl'     => 300,
            ],
        ],
    ],
];
