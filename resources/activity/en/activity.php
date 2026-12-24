<?php

return [
    'server' => [
        'scanner' => [
            'away' => 'Put :file aside',
            'back' => 'Brought back :file',
            'delete' => 'Deleted :file, which had been put aside',
            'fine' => 'Marked :file as harmless',
            'not_fine' => 'Took the harmless mark off :file',
            'stop' => 'Stopped the server, because :file is harmful',
        ],
    ],
    'admin' => [
        'scanner' => [
            'rule' => 'Switched the scanner rule :rule on or off',
            'own' => 'Saved the scanner rule :name',
            'own_gone' => 'Deleted a scanner rule',
            'list' => 'Added the checksum list :name',
        ],
    ],
];
