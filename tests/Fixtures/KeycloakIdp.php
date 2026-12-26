<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML\tests\Fixtures;

use Piwik\Plugins\RebelSAML\Idp;
use Piwik\Plugins\RebelSAML\Permissions;
use Piwik\Plugins\RebelSAML\SystemSettings;
use Piwik\Tests\Framework\Fixture;

/**
 * Three websites, one mapped group, and the Keycloak of the development environment as identity provider.
 * Without that Keycloak the identity provider is left out, and the tests skip.
 */
class KeycloakIdp extends Fixture
{
    public const METADATA = 'http://keycloak:8080/realms/rebelsaml/protocol/saml/descriptor';

    public function setUp(): void
    {
        foreach (['Corporate Website', 'Outdoor Shop', 'Company Blog'] as $name) {
            Fixture::createWebsite('2024-01-01 00:00:00', 0, $name);
        }

        $settings = new SystemSettings();
        $settings->emailAttribute->setValue('email');
        // The cookie that binds a sign-in to the browser needs HTTPS, which the tests do not have.
        $settings->bindToBrowser->setValue(false);
        $settings->save();
        (new Permissions($settings, [['group' => 'Marketing', 'sites' => [1, 3], 'role' => 'view']]))->save();
        try {
            (new Idp($settings))->apply(Idp::fromUrl(self::METADATA), self::METADATA);
        } catch (\Exception $e) {
            echo 'Keycloak was not reached: ' . $e->getMessage() . "\n";
        }
    }
}
