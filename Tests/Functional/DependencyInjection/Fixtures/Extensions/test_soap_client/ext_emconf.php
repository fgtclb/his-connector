<?php

/** @var string $_EXTKEY */
$EM_CONF[$_EXTKEY] = [
    'title' => 'TESTS: SOAP client',
    'description' => '',
    'version' => '1.0.2',
    'category' => 'plugin',
    'state' => 'beta',
    'author' => '',
    'author_email' => 'hello@fgtclb.com',
    'author_company' => 'FGTCLB GmbH',
    'constraints' => [
        'depends' => [
            'typo3' => '13.4.0-14.3.99',
            'his_connector' => '1.0.0',
        ],
    ],
];
