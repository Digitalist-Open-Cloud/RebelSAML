<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML\tests\Fixtures;

/**
 * As KeycloakIdp, with a SimpleSAMLphp as identity provider.
 */
class SimpleSamlIdp extends KeycloakIdp
{
    protected function metadataAddress(): string
    {
        return (getenv('REBELSAML_SIMPLESAML_URL') ?: 'http://simplesamlphp') . '/simplesaml/module.php/saml/idp/metadata';
    }
}
