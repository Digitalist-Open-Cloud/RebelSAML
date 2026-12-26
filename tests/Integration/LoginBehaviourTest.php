<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML\tests\Integration;

use Piwik\Access;
use Piwik\Config;
use Piwik\Piwik;
use Piwik\Plugins\RebelSAML\Accounts;
use Piwik\Plugins\RebelSAML\Controller;
use Piwik\Plugins\RebelSAML\Idp;
use Piwik\Plugins\RebelSAML\RebelSAML;
use Piwik\Plugins\RebelSAML\SystemSettings;
use Piwik\Plugins\RebelSAML\tests\TestIdp;
use Piwik\Plugins\RebelSAML\SpCertificate;
use Piwik\Plugins\UsersManager\API as UsersManagerAPI;
use Piwik\Plugins\UsersManager\Model;
use Piwik\Tests\Framework\Fixture;

/**
 * @group RebelSAML
 * @group Plugins
 */
class LoginBehaviourTest extends SamlTestCase
{
    private const SESSION = ['nameId' => 'anna@example.com', 'format' => '', 'index' => '_session1'];

    public function setUp(): void
    {
        parent::setUp();

        Fixture::loadAllTranslations();
        $this->settings->save();
        (new Accounts($this->settings))->resolve(['nameId' => 'f81d4fae', 'email' => 'anna@example.com', 'login' => 'anna']);
        Access::doAsSuperUser(function () {
            UsersManagerAPI::getInstance()->addUser('local', 'a-long-password', 'local@example.com');
            UsersManagerAPI::getInstance()->addUser('root', 'a-long-password', 'root@example.com');
            (new Model())->setSuperUserAccess('root', true);
        });
        $_SERVER['REQUEST_URI'] = '/index.php?module=RebelSAML&action=sls';
    }

    public function tearDown(): void
    {
        $_GET = [];
        unset($_SESSION[Controller::SESSION_FLAG]);
        RebelSAML::$signingInWithSso = false;

        parent::tearDown();
    }

    /**
     * @dataProvider getPasswordRules
     */
    public function testWhoMaySignInWithAPassword(string $rule, bool $breakGlass, array $allowed)
    {
        $this->rule($rule, $breakGlass);

        $may = array_filter(['anna', 'local', 'root'], function ($login) {
            try {
                Piwik::postEvent('Login.authenticate', [$login]);
                return true;
            } catch (\Exception $e) {
                $this->assertSame('Wrong username and/or password.', $e->getMessage());
                return false;
            }
        });

        $this->assertSame($allowed, array_values($may));
    }

    public function getPasswordRules(): array
    {
        return [
            'everyone' => [SystemSettings::PASSWORD_ALL, false, ['anna', 'local', 'root']],
            'accounts that are not linked' => [SystemSettings::PASSWORD_UNLINKED, false, ['local', 'root']],
            'nobody, but super users keep a way in' => [SystemSettings::PASSWORD_NONE, true, ['root']],
            'nobody at all' => [SystemSettings::PASSWORD_NONE, false, []],
        ];
    }

    public function testTheRuleCountsForAnEmailAddressTypedAsUsername()
    {
        $this->rule(SystemSettings::PASSWORD_UNLINKED, true);

        $this->expectException(\Exception::class);

        Piwik::postEvent('Login.authenticate', ['anna@example.com']);
    }

    public function testATokenForTheApiIsNotMadeWithAPasswordThatMayNotBeUsed()
    {
        $parameters = ['userLogin' => 'local', 'passwordConfirmation' => 'a-long-password'];
        Piwik::postEvent('API.UsersManager.createAppSpecificTokenAuth', [&$parameters]);

        $this->rule(SystemSettings::PASSWORD_NONE, true);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('The current password you entered is not correct.');
        Piwik::postEvent('API.UsersManager.createAppSpecificTokenAuth', [&$parameters]);
    }

    public function testASuperUserIsLinkedOnlyWhenTheEmailAddressMatches()
    {
        $this->settings->matchBy->setValue(SystemSettings::MATCH_LOGIN);
        $accounts = new Accounts($this->settings);

        try {
            $accounts->resolve(['nameId' => 'id-root', 'login' => 'root', 'email' => 'someone@example.com']);
            $this->fail('The super user was linked.');
        } catch (\Exception $e) {
            $this->assertSame('A super user is linked only when the email address matches.', $e->getMessage());
        }
        $this->assertFalse($accounts->isLinked('root'));

        $this->assertSame('local', $accounts->resolve(['nameId' => 'id-local', 'login' => 'local', 'email' => 'someone@example.com']));
        $this->assertSame('root', $accounts->resolve(['nameId' => 'id-root', 'login' => 'root', 'email' => 'Root@example.com']));

        $this->settings->matchBy->setValue(SystemSettings::MATCH_EMAIL);
        $accounts->unlink('root');
        $this->assertSame('root', $accounts->resolve(['nameId' => 'id-root', 'login' => 'other', 'email' => 'root@example.com']));
    }

    public function testTheAnonymousUserIsNeverSignedIn()
    {
        $this->settings->matchBy->setValue(SystemSettings::MATCH_LOGIN);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('The anonymous user cannot sign in.');

        (new Accounts($this->settings))->resolve(['nameId' => 'someone', 'login' => 'Anonymous', 'email' => 'x@example.com']);
    }

    public function testNobodyIsLockedOutBeforeTheIdentityProviderIsSetUp()
    {
        $this->settings->idpCertificate->setValue('');
        $this->rule(SystemSettings::PASSWORD_NONE, false);

        Piwik::postEvent('Login.authenticate', ['local']);

        $this->assertTrue((new Model())->userExists('local'));
    }

    public function testASignInThroughTheIdentityProviderIsNotAPasswordLogin()
    {
        $this->rule(SystemSettings::PASSWORD_NONE, false);
        RebelSAML::$signingInWithSso = true;

        Piwik::postEvent('Login.authenticate', ['anna']);

        $this->assertTrue((new Model())->userExists('anna'));
    }

    public function testNoPasswordIsAskedForAfterASignInWithSso()
    {
        $this->assertTrue(Piwik::doesUserRequirePasswordConfirmation('anna'));

        $_SESSION[Controller::SESSION_FLAG] = self::SESSION;
        $this->assertFalse(Piwik::doesUserRequirePasswordConfirmation('anna'));

        $this->settings->confirmWithoutPassword->setValue(false);
        $this->settings->save();
        $this->assertTrue(Piwik::doesUserRequirePasswordConfirmation('anna'));
    }

    public function testLoggingOutGoesByTheIdentityProviderWhenItHasALogoutAddress()
    {
        $_SESSION[Controller::SESSION_FLAG] = self::SESSION;
        $before = Config::getInstance()->General['login_logout_url'] ?? '';

        Piwik::postEvent('Login.logout', ['anna']);
        $this->assertSame($before, Config::getInstance()->General['login_logout_url'] ?? '');

        (new Idp($this->settings))->apply(Idp::fromXml(self::$idp->metadata()));
        Piwik::postEvent('Login.logout', ['anna']);
        $url = Config::getInstance()->General['login_logout_url'];
        $this->assertStringStartsWith(TestIdp::SLO_URL . '?SAMLRequest=', $url);
        $request = gzinflate(base64_decode(rawurldecode(explode('&', explode('SAMLRequest=', $url)[1])[0])));
        $this->assertStringContainsString('anna@example.com</saml:NameID>', $request);
        $this->assertStringContainsString('<samlp:SessionIndex>_session1</samlp:SessionIndex>', $request);

        Config::getInstance()->General['login_logout_url'] = $before;
    }

    public function testSomeoneWhoSignedInWithAPasswordLogsOutOfMatomoOnly()
    {
        (new Idp($this->settings))->apply(Idp::fromXml(self::$idp->metadata()));
        $before = Config::getInstance()->General['login_logout_url'] ?? '';

        Piwik::postEvent('Login.logout', ['local']);

        $this->assertSame($before, Config::getInstance()->General['login_logout_url'] ?? '');
    }

    public function testALogoutTheIdentityProviderAsksForEndsTheSession()
    {
        (new Idp($this->settings))->apply(Idp::fromXml(self::$idp->metadata()));
        $ended = 0;
        $end = function () use (&$ended) {
            $ended++;
        };

        $_GET = self::$idp->logoutRequest($this->sso->url('sls'));
        $url = $this->sso->logoutRequested($end);

        $this->assertSame(1, $ended);
        $this->assertStringStartsWith(TestIdp::SLO_URL . '?SAMLResponse=', $url);
        $this->assertStringNotContainsString('Signature=', $url);
    }

    public function testWhatMatomoSendsAboutLoggingOutIsSignedOnceItHasACertificate()
    {
        (new Idp($this->settings))->apply(Idp::fromXml(self::$idp->metadata()));
        SpCertificate::generate();

        $this->assertStringContainsString('Signature=', $this->sso->logoutUrl(self::SESSION));

        $_GET = self::$idp->logoutRequest($this->sso->url('sls'));
        $this->assertStringContainsString('Signature=', $this->sso->logoutRequested(function () {
        }));
    }

    /**
     * @dataProvider getLogoutRequestsToRefuse
     */
    public function testALogoutRequestIsRefusedWhen(callable $change)
    {
        (new Idp($this->settings))->apply(Idp::fromXml(self::$idp->metadata()));
        $ended = 0;
        $_GET = $change(self::$idp->logoutRequest($this->sso->url('sls')), $this->sso->url('sls'));

        try {
            $this->sso->logoutRequested(function () use (&$ended) {
                $ended++;
            });
            $this->fail('The request was taken.');
        } catch (\Exception $e) {
            $this->assertSame(0, $ended);
        }
    }

    public function getLogoutRequestsToRefuse(): array
    {
        return [
            'it is not signed' => [fn (array $query) => array_diff_key($query, ['Signature' => 1, 'SigAlg' => 1])],
            'it is signed with another key' => [fn (array $query, string $url) => (new TestIdp())->logoutRequest($url)],
            'it was changed after signing' => [fn (array $query, string $url) => ['SAMLRequest' => self::$idp->logoutRequest($url, 'jonas')['SAMLRequest']] + $query],
        ];
    }

    private function rule(string $rule, bool $breakGlass): void
    {
        $this->settings->passwordLogin->setValue($rule);
        $this->settings->breakGlass->setValue($breakGlass);
        $this->settings->save();
    }
}
