<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use Piwik\Menu\MenuAdmin;
use Piwik\Piwik;

class Menu extends \Piwik\Plugin\Menu
{
    public function configureAdminMenu(MenuAdmin $menu)
    {
        if (!Piwik::hasUserSuperUserAccess()) {
            return;
        }

        $menu->registerMenuIcon('RebelSAML_SamlSso', 'icon-locked');
        $menu->addItem('RebelSAML_SamlSso', null, $this->urlForAction('status'), 45);
        $menu->addItem('RebelSAML_SamlSso', 'RebelSAML_Status', $this->urlForAction('status'), 1);
        $menu->addItem('RebelSAML_SamlSso', 'RebelSAML_IdentityProvider', $this->urlForAction('identityProvider'), 2);
        $menu->addItem('RebelSAML_SamlSso', 'RebelSAML_GroupMappings', $this->urlForAction('groupMappings'), 3);
        $menu->addItem('RebelSAML_SamlSso', 'RebelSAML_Accounts', $this->urlForAction('accounts'), 4);
    }
}
