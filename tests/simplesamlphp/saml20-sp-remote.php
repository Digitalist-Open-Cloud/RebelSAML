<?php

$matomo = getenv('REBELSAML_MATOMO_URL') ?: 'http://nginx/tests/PHPUnit/proxy/';
$certificate = file_get_contents('/rebelsaml/keycloak/matomo.crt');

$metadata[$matomo] = [
    'AssertionConsumerService' => [[
        'Binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST',
        'Location' => $matomo . 'index.php?module=RebelSAML&action=acs',
    ]],
    'SingleLogoutService' => [[
        'Binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
        'Location' => $matomo . 'index.php?module=RebelSAML&action=sls',
    ]],
    'NameIDFormat' => 'urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified',
    'certData' => preg_replace('/-----[A-Z ]+-----|\s/', '', $certificate),
    // Only what Matomo signs is taken.
    'validate.authnrequest' => true,
    'validate.logout' => true,
];
