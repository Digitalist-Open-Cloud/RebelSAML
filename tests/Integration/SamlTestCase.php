<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML\tests\Integration;

use Piwik\Plugins\RebelSAML\Sso;
use Piwik\Plugins\RebelSAML\SystemSettings;
use Piwik\Plugins\RebelSAML\tests\TestIdp;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

abstract class SamlTestCase extends IntegrationTestCase
{
    protected static TestIdp $idp;
    protected SystemSettings $settings;
    protected Sso $sso;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$idp = new TestIdp();
    }

    public function setUp(): void
    {
        parent::setUp();

        Fixture::createWebsite('2024-01-01 00:00:00');
        Fixture::createWebsite('2024-01-01 00:00:00');
        $this->settings = new SystemSettings();
        $this->settings->idpEntityId->setValue(TestIdp::ENTITY_ID);
        $this->settings->idpSsoUrl->setValue(TestIdp::SSO_URL);
        $this->settings->idpCertificate->setValue(self::$idp->certificate);
        $this->sso = new Sso($this->settings);

        $_SERVER['REQUEST_URI'] = '/index.php?module=RebelSAML&action=acs';
        $_SERVER['QUERY_STRING'] = 'module=RebelSAML&action=acs';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
    }

    protected function answer(array $with = [], ?TestIdp $idp = null): string
    {
        return ($idp ?? self::$idp)->answer($this->sso->url('acs'), $this->sso->entityId(), $with);
    }
}
