<?php
return [
    'ui.entity-selector' => [
        'value' => [
            'entities' => [
                [
                    'entityId' => 'awzallxls-user',
                    'provider' => [
                        'moduleId' => 'awz.allxls',
                        'className' => '\\Awz\\Allxls\\Access\\EntitySelectors\\User'
                    ],
                ],
                [
                    'entityId' => 'awzallxls-group',
                    'provider' => [
                        'moduleId' => 'awz.allxls',
                        'className' => '\\Awz\\Allxls\\Access\\EntitySelectors\\Group'
                    ],
                ],
            ]
        ],
        'readonly' => true,
    ],
    'services' => [
        'value' => [
            'awz.allxls.iblock' => [
                'className' => '\Awz\Allxls\Services\iblock',
            ],
            'awz.allxls.hlblock' => [
                'className' => '\Awz\Allxls\Services\hlblock',
            ],
            'awz.allxls.iblockexport' => [
                'className' => '\Awz\Allxls\Services\iblockexport',
            ],
            'awz.allxls.hlblockexport' => [
                'className' => '\Awz\Allxls\Services\hlblockexport',
            ],
            'awz.allxls.ormexport' => [
                'className' => '\Awz\Allxls\Services\ormexport',
            ],
            'awz.allxls.iblockhistory' => [
                'className' => '\Awz\Allxls\Services\Historyiblock',
            ],
            'awz.allxls.hlblockhistory' => [
                'className' => '\Awz\Allxls\Services\Historyhlblock',
            ],
        ],
        'readonly' => true,
    ],
    'controllers' => [
        'value' => [
            'namespaces' => [
                '\\Awz\\Allxls\\Api' => 'api'
            ]
        ],
        'readonly' => true
    ]
];