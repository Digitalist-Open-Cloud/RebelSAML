<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML\tests\Integration;

use Piwik\Plugin\Manager;
use Piwik\Plugins\RebelSAML\RebelSAML;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group RebelSAML
 * @group Plugins
 */
class ActivationTest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        Fixture::loadAllTranslations();
    }

    public function testItIsActivatedWhenNoOtherLoginPluginIsActive()
    {
        (new RebelSAML())->activate();

        $this->addToAssertionCount(1);
    }

    /**
     * @dataProvider getOtherLoginPlugins
     */
    public function testItIsNotActivatedNextToAnotherLoginPlugin(string $other)
    {
        $active = new \ReflectionProperty(Manager::class, 'pluginsToLoad');
        $before = $active->getValue(Manager::getInstance());
        $active->setValue(Manager::getInstance(), array_merge($before, [$other]));

        try {
            (new RebelSAML())->activate();
            $this->fail('It was activated.');
        } catch (\Exception $e) {
            $this->assertStringContainsString("Deactivate $other first", $e->getMessage());
        } finally {
            $active->setValue(Manager::getInstance(), $before);
        }
    }

    public function getOtherLoginPlugins(): array
    {
        return array_map(fn ($plugin) => [$plugin], RebelSAML::OTHER_LOGIN_PLUGINS);
    }
}
