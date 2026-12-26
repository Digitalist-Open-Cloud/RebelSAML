<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML\tests\Fixtures;

use Piwik\Plugins\RebelSAML\Idp;
use Piwik\Plugins\RebelSAML\Permissions;
use Piwik\Plugins\RebelSAML\SpCertificate;
use Piwik\Plugins\RebelSAML\SystemSettings;
use Piwik\Tests\Framework\Fixture;

/**
 * Three websites, one mapped group, a certificate for Matomo, and a Keycloak as identity provider.
 * Without a Keycloak the identity provider is left out, and the tests skip.
 */
class KeycloakIdp extends Fixture
{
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
        // The realm of the tests only takes what is signed with this key.
        $keys = dirname(__DIR__) . '/keycloak/matomo';
        SpCertificate::set(file_get_contents($keys . '.crt'), file_get_contents($keys . '.key'));
        $metadata = $this->metadataAddress();
        try {
            (new Idp($settings))->apply(Idp::fromUrl($metadata), $metadata);
        } catch (\Exception $e) {
            echo 'The identity provider was not reached: ' . $e->getMessage() . "\n";
        }
    }

    protected function metadataAddress(): string
    {
        // Where Keycloak is reached, when not as in the development environment.
        return (getenv('REBELSAML_KEYCLOAK_URL') ?: 'http://keycloak:8080') . '/realms/rebelsaml/protocol/saml/descriptor';
    }
}
