<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML\tests\Fixtures;

use Piwik\Plugins\RebelSAML\Accounts;
use Piwik\Plugins\RebelSAML\Idp;
use Piwik\Plugins\RebelSAML\Permissions;
use Piwik\Plugins\RebelSAML\Refusals;
use Piwik\Plugins\RebelSAML\SystemSettings;
use Piwik\Plugins\RebelSAML\tests\TestIdp;
use Piwik\Tests\Framework\Fixture;

/**
 * An identity provider, a refused sign-in, three websites, one mapped group, and two accounts that signed in through the identity provider.
 */
class LinkedAccounts extends Fixture
{
    public function setUp(): void
    {
        foreach (['Corporate Website', 'Outdoor Shop', 'Company Blog'] as $name) {
            Fixture::createWebsite('2024-01-01 00:00:00', 0, $name);
        }

        $settings = new SystemSettings();
        $idp = new TestIdp();
        (new Idp($settings))->apply(Idp::fromXml($idp->metadata()));
        Refusals::add('', 'Invalid audience for this Response');
        $permissions = new Permissions($settings, [['group' => 'Marketing', 'sites' => [1, 3], 'role' => 'view']]);
        $permissions->save();
        $accounts = new Accounts($settings);
        foreach (['anna' => ['Marketing'], 'jonas' => ['Marketing', 'Web Analytics']] as $login => $groups) {
            $accounts->resolve(['nameId' => "id-$login", 'email' => "$login@example.com", 'login' => $login]);
            $permissions->sync($login, $groups);
        }
    }
}
