<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use Piwik\Common;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\FrontController;
use Piwik\Option;
use Piwik\Piwik;
use Piwik\Plugin;
use Piwik\Plugin\Manager;
use Piwik\Plugins\Login\PasswordResetter;
use Piwik\Request;

// Matomo does not load the Composer packages of a plugin.
$rebelSamlAutoloader = __DIR__ . '/vendor/autoload.php';
if (is_file($rebelSamlAutoloader)) {
    require_once $rebelSamlAutoloader;
}

class RebelSAML extends Plugin
{
    public const OTHER_LOGIN_PLUGINS = ['RebelOIDC', 'LoginSaml', 'LoginLdap', 'LoginOIDC', 'LoginHttpAuth'];

    /** Set while the plugin signs someone in, who then needs no password. */
    public static bool $signingInWithSso = false;

    public static string $scimToken = '';

    public function registerEvents(): array
    {
        return [
            'AssetManager.getStylesheetFiles' => 'getStylesheetFiles',
            'AssetManager.getJavaScriptFiles' => 'getJavaScriptFiles',
            'Template.loginNav' => 'renderLoginButton',
            'Db.getTablesInstalled' => 'getTablesInstalled',
            'Login.authenticate' => 'refusePasswordLogin',
            'API.UsersManager.createAppSpecificTokenAuth' => 'refuseTokenByPassword',
            'Request.dispatchCoreAndPluginUpdatesScreen' => 'takeScimToken',
            'Controller.Login.confirmResetPassword' => 'refusePasswordReset',
            'Login.userRequiresPasswordConfirmation' => 'userRequiresPasswordConfirmation',
            'Login.logout' => 'logoutAtIdentityProvider',
        ];
    }

    public function activate(): void
    {
        foreach (self::OTHER_LOGIN_PLUGINS as $plugin) {
            if (Manager::getInstance()->isPluginActivated($plugin)) {
                throw new \Exception(Piwik::translate('RebelSAML_ExceptionOtherLoginPlugin', [$plugin, $plugin]));
            }
        }
    }

    public function getStylesheetFiles(array &$files): void
    {
        $files[] = 'plugins/RebelSAML/stylesheets/login.less';
        $files[] = 'plugins/RebelSAML/stylesheets/admin.less';
    }

    public function getJavaScriptFiles(array &$files): void
    {
        $files[] = 'plugins/RebelSAML/javascripts/admin.js';
    }

    public function getTablesInstalled(array &$tables): void
    {
        $tables[] = Common::prefixTable(Accounts::TABLE);
        $tables[] = Common::prefixTable(Accounts::SEEN);
        $tables[] = Common::prefixTable(Refusals::TABLE);
        $tables[] = Common::prefixTable(Scim::GROUPS);
    }

    public function renderLoginButton(string &$out, ?string $position = null): void
    {
        if ($position === 'bottom') {
            $out .= FrontController::getInstance()->dispatch('RebelSAML', 'loginButton');
        }
    }

    public function install(): void
    {
        DbHelper::createTable(Accounts::TABLE, '
            `login` VARCHAR(100) NOT NULL,
            `name_id` VARCHAR(255) NULL,
            `ts_linked` DATETIME NULL,
            `ts_last_login` DATETIME NULL,
            `groups` TEXT NULL,
            `granted` TEXT NULL,
            `active` TINYINT NOT NULL DEFAULT 1,
            `external_id` VARCHAR(255) NULL,
            PRIMARY KEY (`login`),
            UNIQUE KEY `name_id` (`name_id`)');
        DbHelper::createTable(Scim::GROUPS, '
            `id` CHAR(32) NOT NULL,
            `name` VARCHAR(255) NOT NULL,
            `external_id` VARCHAR(255) NULL,
            `members` MEDIUMTEXT NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `name` (`name`)');
        DbHelper::createTable(Accounts::SEEN, '
            `assertion` CHAR(64) NOT NULL,
            `ts_expires` DATETIME NOT NULL,
            PRIMARY KEY (`assertion`)');
        DbHelper::createTable(Refusals::TABLE, '
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ts` DATETIME NOT NULL,
            `who` VARCHAR(255) NOT NULL,
            `reason` TEXT NOT NULL,
            PRIMARY KEY (`id`)');
    }

    public function uninstall(): void
    {
        Db::dropTables(array_map([Common::class, 'prefixTable'], [Accounts::TABLE, Accounts::SEEN, Refusals::TABLE, Scim::GROUPS]));
        Option::deleteLike('RebelSAML.%');
    }

    /**
     * Whether single sign-on is set up, so the rule for passwords cannot lock everyone out before it is.
     */
    private function mayUsePassword(string $login): bool
    {
        $settings = new SystemSettings();

        return !(new Sso($settings))->isConfigured() || (new Accounts($settings))->mayUsePassword($login);
    }

    /**
     * Matomo reads a bearer token as one of its own and counts a failed sign-in, so the token of a SCIM
     * request is taken out before Matomo looks.
     */
    public function takeScimToken(): void
    {
        $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (
            Request::fromGet()->getStringParameter('module', '') === 'RebelSAML'
            && Request::fromGet()->getStringParameter('action', '') === 'scim'
            && str_starts_with($header, 'Bearer ')
        ) {
            self::$scimToken = substr($header, 7);
            unset($_SERVER['HTTP_AUTHORIZATION']);
        }
    }

    /**
     * Whether an account is kept from signing in: it is deactivated, or it may not use a password.
     *
     * @param string $login the username or the email address, as typed
     */
    private function isKeptOut(string $login, bool $withPassword): bool
    {
        $users = new \Piwik\Plugins\UsersManager\Model();
        $user = $users->getUser($login) ?: $users->getUserByEmail($login);
        if ($user && !(new Accounts(new SystemSettings()))->isActive($user['login'])) {
            return true;
        }

        return $withPassword && !$this->mayUsePassword($login);
    }

    public function refusePasswordLogin(string $login): void
    {
        if ($this->isKeptOut($login, !self::$signingInWithSso)) {
            // The same answer as for a wrong password, so the form does not tell which accounts exist.
            throw new \Exception(Piwik::translate('Login_LoginPasswordNotCorrect'));
        }
    }

    /**
     * A token for the API is made with the password alone, without signing in.
     *
     * @param array<string, mixed> $parameters
     */
    public function refuseTokenByPassword(array &$parameters): void
    {
        if ($this->isKeptOut((string) ($parameters['userLogin'] ?? ''), true)) {
            throw new \Exception(Piwik::translate('UsersManager_CurrentPasswordNotCorrect'));
        }
    }

    public function refusePasswordReset(): void
    {
        $login = Request::fromRequest()->getStringParameter('login', '');
        if ($this->mayUsePassword($login)) {
            return;
        }

        try {
            StaticContainer::get(PasswordResetter::class)->checkValidConfirmPasswordToken(
                $login,
                Request::fromRequest()->getStringParameter('resetToken', '')
            );
        } catch (\Exception $e) {
            // Matomo answers a link that is not valid itself, without telling who may use a password.
            return;
        }

        throw new \Exception(Piwik::translate('RebelSAML_ExceptionPasswordNotAllowed'));
    }

    /**
     * Someone who signed in at the identity provider may have no password to confirm with.
     */
    public function userRequiresPasswordConfirmation(bool &$requires, string $login): void
    {
        if (!empty($_SESSION[Controller::SESSION_FLAG]) && (new SystemSettings())->confirmWithoutPassword->getValue()) {
            $requires = false;
        }
    }

    public function logoutAtIdentityProvider(): void
    {
        $session = $_SESSION[Controller::SESSION_FLAG] ?? null;
        if (!is_array($session)) {
            return;
        }
        try {
            $url = (new Sso(new SystemSettings()))->logoutUrl($session);
        } catch (\Exception $e) {
            // Logging out of Matomo has to work whatever the set-up is like.
            $url = '';
        }
        if ($url !== '') {
            Config::getInstance()->General['login_logout_url'] = $url;
        }
    }
}
