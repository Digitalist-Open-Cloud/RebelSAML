<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML\tests\Integration;

use Piwik\Access;
use Piwik\Plugins\RebelSAML\Accounts;
use Piwik\Plugins\RebelSAML\API;
use Piwik\Plugins\RebelSAML\Permissions;
use Piwik\Plugins\UsersManager\Model;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;

/**
 * @group RebelSAML
 * @group Plugins
 */
class PermissionsTest extends SamlTestCase
{
    private const MAPPINGS = [
        ['group' => 'Marketing', 'sites' => [1, 3], 'role' => 'view'],
        ['group' => 'Web Analytics', 'sites' => [1], 'role' => 'write'],
        ['group' => 'Matomo-Admins', 'sites' => 'all', 'role' => 'admin'],
        ['group' => 'Platform-Owners', 'sites' => [], 'role' => 'superuser'],
    ];

    private Model $users;

    protected static function configureFixture($fixture)
    {
        parent::configureFixture($fixture);

        $fixture->createSuperUser = true;
    }

    public function setUp(): void
    {
        parent::setUp();

        Fixture::createWebsite('2024-01-01 00:00:00');
        Fixture::loadAllTranslations();
        $this->users = new Model();
        (new Permissions($this->settings, self::MAPPINGS))->save();
        (new Accounts($this->settings))->resolve(['nameId' => 'f81d4fae', 'email' => 'anna@example.com', 'login' => 'anna']);
    }

    public function testAPersonGetsTheAccessOfTheirGroups()
    {
        $this->sync(['Marketing']);

        $this->assertSame([1 => 'view', 3 => 'view'], $this->access());
    }

    public function testTheHighestRoleOfSeveralGroupsWins()
    {
        $this->sync(['Marketing', 'Web Analytics']);

        $this->assertSame([1 => 'write', 3 => 'view'], $this->access());
    }

    public function testAGroupForAllWebsitesCoversEveryWebsite()
    {
        $this->sync(['Matomo-Admins']);

        $this->assertSame([1 => 'admin', 2 => 'admin', 3 => 'admin'], $this->access());
    }

    public function testAccessGoesWhenTheGroupDoes()
    {
        $this->sync(['Marketing', 'Web Analytics']);
        $this->sync(['Marketing']);
        $this->assertSame([1 => 'view', 3 => 'view'], $this->access());

        $this->sync([]);
        $this->assertSame([], $this->access());
    }

    public function testAGroupThatIsNotMappedGivesNothing()
    {
        $this->sync(['Sales']);

        $this->assertSame([], $this->access());
    }

    public function testWithoutAMappedGroupAPersonMayViewTheDefaultWebsites()
    {
        $this->settings->defaultSites->setValue('2, 99');

        $this->sync(['Sales']);
        $this->assertSame([2 => 'view'], $this->access());

        $this->sync(['Marketing']);
        $this->assertSame([1 => 'view', 3 => 'view'], $this->access());
    }

    public function testAccessGivenByHandIsLeftAlone()
    {
        $this->users->addUserAccess('anna', 'write', [2]);
        $this->users->addUserAccess('anna', 'admin', [1]);

        $this->sync(['Marketing']);
        $this->assertSame([1 => 'admin', 2 => 'write', 3 => 'view'], $this->access());

        $this->sync([]);
        $this->assertSame([1 => 'admin', 2 => 'write'], $this->access());
    }

    public function testAGroupRaisesAccessGivenByHand()
    {
        $this->users->addUserAccess('anna', 'view', [1]);

        $this->sync(['Web Analytics']);

        $this->assertSame([1 => 'write'], $this->access());
    }

    public function testAGroupMakesSuperUserAndTakesItAwayAgain()
    {
        $this->sync(['Platform-Owners']);
        $this->assertTrue($this->isSuperUser('anna'));

        $this->sync(['Marketing']);
        $this->assertFalse($this->isSuperUser('anna'));
        $this->assertSame([1 => 'view', 3 => 'view'], $this->access());
    }

    public function testSuperUserAccessGivenByHandIsLeftAlone()
    {
        Access::doAsSuperUser(fn () => $this->users->setSuperUserAccess('anna', true));

        $this->sync(['Marketing']);

        $this->assertTrue($this->isSuperUser('anna'));
    }

    public function testTheLastSuperUserStaysSuperUser()
    {
        $this->sync(['Platform-Owners']);
        Access::doAsSuperUser(fn () => $this->users->setSuperUserAccess(Fixture::ADMIN_USER_LOGIN, false));

        $this->sync([]);

        $this->assertTrue($this->isSuperUser('anna'));
    }

    public function testAPreviewTellsWhoLosesAndWhoGainsWithoutChangingAnything()
    {
        $this->sync(['Marketing', 'Web Analytics']);
        $new = [
            ['group' => 'Marketing', 'sites' => [1, 2], 'role' => 'view'],
            ['group' => 'Web Analytics', 'sites' => [], 'role' => 'superuser'],
        ];

        $preview = (new Permissions($this->settings, $new))->preview();

        $this->assertSame([[
            'login' => 'anna',
            'loses' => true,
            'superuser' => true,
            'sites' => [
                ['idSite' => 1, 'from' => 'write', 'to' => 'view'],
                ['idSite' => 3, 'from' => 'view', 'to' => null],
                ['idSite' => 2, 'from' => null, 'to' => 'view'],
            ],
        ]], $preview);
        $this->assertSame([1 => 'write', 3 => 'view'], $this->access());
        $this->assertSame(self::MAPPINGS, Permissions::saved());
    }

    public function testAPreviewOfTheSavedMappingsChangesNobody()
    {
        $this->sync(['Marketing']);

        $this->assertSame([], (new Permissions($this->settings))->preview());
    }

    public function testSavingWithApplyNowChangesTheLinkedAccounts()
    {
        $this->sync(['Marketing']);
        $new = json_encode([['group' => 'Marketing', 'sites' => [2], 'role' => 'write']]);

        API::getInstance()->saveMappings($new);
        $this->assertSame([1 => 'view', 3 => 'view'], $this->access());

        API::getInstance()->saveMappings($new, true);
        $this->assertSame([2 => 'write'], $this->access());
    }

    /**
     * @dataProvider getMappingsToRefuse
     */
    public function testAMappingIsRefusedWhen(array $mapping)
    {
        $this->expectException(\Exception::class);

        API::getInstance()->saveMappings(json_encode([$mapping]));
    }

    public function getMappingsToRefuse(): array
    {
        return [
            'it has no group' => [['group' => ' ', 'sites' => [1], 'role' => 'view']],
            'it has no website' => [['group' => 'Marketing', 'sites' => [], 'role' => 'view']],
            'its role is not known' => [['group' => 'Marketing', 'sites' => [1], 'role' => 'owner']],
        ];
    }

    public function testTheAccountsTellWhereAccessComesFrom()
    {
        $this->settings->defaultSites->setValue('2');
        $this->users->addUserAccess('anna', 'write', [2]);
        $this->sync(['Marketing']);

        $accounts = API::getInstance()->getAccounts();

        $this->assertCount(1, $accounts);
        $this->assertSame('anna', $accounts[0]['login']);
        $this->assertSame(['Marketing'], $accounts[0]['groups']);
        $this->assertEqualsCanonicalizing([
            ['idSite' => 1, 'role' => 'view', 'origin' => 'Marketing'],
            ['idSite' => 2, 'role' => 'write', 'origin' => null],
            ['idSite' => 3, 'role' => 'view', 'origin' => 'Marketing'],
        ], $accounts[0]['access']);
        $this->assertSame([], API::getInstance()->getAccounts('nobody'));
        $this->assertCount(1, API::getInstance()->getAccounts('ANNA@'));
    }

    public function testAnUnlinkedAccountKeepsItsAccess()
    {
        $this->sync(['Marketing']);

        API::getInstance()->unlinkAccount('anna');

        $this->assertSame([], API::getInstance()->getAccounts());
        $this->assertSame([1 => 'view', 3 => 'view'], $this->access());
    }

    /**
     * @dataProvider getApiCalls
     */
    public function testOnlyASuperUserMayCall(string $method, array $arguments)
    {
        FakeAccess::clearAccess(false, [1, 2, 3]);
        FakeAccess::$identity = 'siteadmin';

        $this->expectException(\Piwik\NoAccessException::class);

        API::getInstance()->$method(...$arguments);
    }

    public function getApiCalls(): array
    {
        return [
            ['getMappings', []],
            ['previewMappings', ['[]']],
            ['saveMappings', ['[]']],
            ['getAccounts', []],
            ['unlinkAccount', ['anna']],
        ];
    }

    public function provideContainerConfig()
    {
        return ['Piwik\Access' => new FakeAccess()];
    }

    private function sync(array $groups): void
    {
        (new Permissions($this->settings))->sync('anna', $groups);
    }

    private function access(): array
    {
        $access = array_column($this->users->getSitesAccessFromUser('anna'), 'access', 'site');
        ksort($access);

        return $access;
    }

    private function isSuperUser(string $login): bool
    {
        return (bool) $this->users->getUser($login)['superuser_access'];
    }
}
