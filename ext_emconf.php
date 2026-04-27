<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'Move Unreferenced Files',
    'description' => 'Moves unreferenced files from a source folder to a target folder.',
    'category' => 'be',
    'version' => '3.0.0',
    'state' => 'stable',
    'author_company' => 'plan2net GmbH',
    'constraints' => [
        'depends' => [
            'typo3' => '12.4.0-14.99.99',
            'php' => '8.1.0-8.5.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
];
