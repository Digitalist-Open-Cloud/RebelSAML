<?php

$metadata[getenv('SSP_BASE_URL_PATH') . 'idp'] = [
    'host' => '__DEFAULT__',
    'privatekey' => 'idp.pem',
    'certificate' => 'idp.crt',
    'auth' => 'rebelsaml',
    'redirect.sign' => true,
    'authproc' => [
        // The same NameID at every sign-in, so Matomo knows the person again.
        3 => [
            'class' => 'saml:AttributeNameID',
            'identifyingAttribute' => 'uid',
            'Format' => 'urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified',
        ],
    ],
];
