<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use Piwik\AuthResult;
use Piwik\Plugins\UsersManager\Model;

/**
 * Signs in the account an assertion of the identity provider was resolved to, without a password.
 */
class Auth extends \Piwik\Plugins\Login\Auth
{
    private bool $verifiedByProvider = false;

    public function setVerifiedByProvider(string $login): void
    {
        $this->setLogin($login);
        $this->verifiedByProvider = true;
    }

    public function authenticate()
    {
        if (!$this->verifiedByProvider || empty($this->login)) {
            return parent::authenticate();
        }

        $model = new Model();
        $user = $model->getUser($this->login);
        if (empty($user)) {
            return new AuthResult(AuthResult::FAILURE, $this->login, '');
        }
        // Kept in the session and used for its requests.
        $this->token_auth = $this->token_auth ?: $model->generateRandomTokenAuth();
        $code = $user['superuser_access'] ? AuthResult::SUCCESS_SUPERUSER_AUTH_CODE : AuthResult::SUCCESS;

        return new AuthResult($code, $user['login'], $this->token_auth);
    }
}
