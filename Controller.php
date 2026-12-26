<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use Piwik\Access;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Log\LoggerInterface;
use Piwik\Nonce;
use Piwik\Piwik;
use Piwik\Plugins\Login\Controller as LoginController;
use Piwik\Plugins\SitesManager\API as SitesManagerAPI;
use Piwik\ProxyHttp;
use Piwik\Request;
use Piwik\Session\SessionInitializer;
use Piwik\SettingsPiwik;
use Piwik\Url;

class Controller extends \Piwik\Plugin\Controller
{
    public const NONCE = 'RebelSAML.login';
    public const SESSION_FLAG = 'rebelsaml_auth';
    private const PAGE_TEXTS = [
        'AccountsGain',
        'AccountsLose',
        'AllWebsites',
        'ApplyHelp',
        'BecomesSuperUser',
        'ChooseWebsites',
        'Everything',
        'GetsAccess',
        'Group',
        'LosesAccess',
        'NoAccess',
        'NoAccountChanges',
        'NoLongerSuperUser',
        'OriginByHand',
        'OriginDefault',
        'OriginGroup',
        'Remove',
        'Role',
        'RoleChanges',
        'Role_admin',
        'Role_superuser',
        'Role_view',
        'Role_write',
        'Save',
        'SaveAndApply',
        'SaveForNextSignIn',
        'Saved',
        'SavedAndApplied',
        'Unlink',
        'UnlinkConfirm',
        'Copied',
        'ReplaceConfirm',
        'ScimReplaceConfirm',
        'ScimRevokeConfirm',
        'Deactivated',
        'Reactivate',
        'NotSignedIn',
    ];

    private SystemSettings $settings;
    private Sso $sso;

    public function __construct()
    {
        parent::__construct();
        $this->settings = new SystemSettings();
        $this->sso = new Sso($this->settings);
    }

    public function loginButton(): string
    {
        if (!$this->sso->isConfigured()) {
            return '';
        }

        return $this->renderTemplate('loginButton', ['nonce' => Nonce::getNonce(self::NONCE)]);
    }

    public function login(): void
    {
        $this->startLogin('');
    }

    private function startLogin(string $relayState): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            throw new \Exception(Piwik::translate('RebelSAML_ExceptionMethodNotAllowed'));
        }
        Nonce::checkNonce(self::NONCE, Request::fromPost()->getStringParameter('nonce', ''));
        if (!$this->sso->isConfigured()) {
            throw new \Exception(Piwik::translate('RebelSAML_ExceptionNotConfigured'));
        }

        $request = $this->sso->request($relayState);
        if ($this->settings->bindToBrowser->getValue()) {
            BrowserBinding::remember($request['id']);
        }
        Url::redirectToUrl($request['url']);
    }

    /**
     * Starts a sign-in that only shows what arrives: nobody is signed in and nothing is changed.
     */
    public function testLogin(): void
    {
        Piwik::checkUserHasSuperUserAccess();
        $this->startLogin(TestRun::start());
    }

    public function testResult(): string
    {
        Piwik::checkUserHasSuperUserAccess();
        $token = Request::fromGet()->getStringParameter('token', '');
        if (Request::fromGet()->getIntegerParameter('idSite', 0) === 0) {
            // An admin page needs a website in its address, which the way back from the identity provider has not.
            $this->redirectToIndex('RebelSAML', 'testResult', null, null, null, ['token' => $token]);
        }

        return $this->renderTemplate('testResult', [
            'sites' => array_column(SitesManagerAPI::getInstance()->getAllSites(), 'name', 'idsite'),
            'result' => TestRun::take($token),
            'nonce' => Nonce::getNonce(self::NONCE),
        ]);
    }

    /**
     * Where the identity provider sends the browser back to, with its answer.
     */
    public function acs(): void
    {
        $outcome = $this->receive();
        if ($outcome['test'] !== '') {
            // The result is shown to a super user only; this request comes without the session.
            Url::redirectToUrl('index.php?module=RebelSAML&action=testResult&token=' . $outcome['test']);

            return;
        }

        $auth = new Auth();
        $auth->setVerifiedByProvider($outcome['login']);
        RebelSAML::$signingInWithSso = true;
        (new SessionInitializer())->initSession($auth);
        $_SESSION[self::SESSION_FLAG] = $outcome['session'];
        Url::redirectToUrl('index.php');
    }

    /**
     * Where the identity provider sends the browser to end the session, or back to after Matomo asked it to.
     */
    public function sls(): void
    {
        if (!empty($_GET['SAMLRequest'])) {
            try {
                Url::redirectToUrl($this->sso->logoutRequested([LoginController::class, 'clearSession']));
            } catch (\Exception $e) {
                StaticContainer::get(LoggerInterface::class)->warning('RebelSAML: logout refused: {reason}', ['reason' => $e->getMessage()]);
                throw new \Exception(Piwik::translate('RebelSAML_ExceptionLogoutRefused'));
            }

            return;
        }

        // Matomo ended its own session before it asked the identity provider, so the answer changes nothing.
        Url::redirectToUrl('index.php');
    }

    /**
     * Takes the answer of the identity provider: links and updates the account, or only notes the result of a test.
     *
     * @return array{test: string, login: string, session: array} the token of the test, or the account to sign in and its session at the identity provider
     * @throws \Exception when a sign-in is refused, with a text that tells nothing
     */
    protected function receive(): array
    {
        $test = TestRun::token(Request::fromPost()->getStringParameter('RelayState', ''));
        $who = '';
        $login = '';
        $session = [];
        try {
            $identity = $this->identityFromAnswer();
            $session = $identity['session'];
            $who = $identity['nameId'];
            $accounts = new Accounts($this->settings);
            $permissions = new Permissions($this->settings);
            if ($test !== '') {
                TestRun::store($test, [
                    'nameId' => $identity['nameId'],
                    'email' => $identity['email'],
                    'login' => $identity['login'],
                    'groups' => $identity['groups'],
                    'attributes' => $identity['attributes'],
                    'account' => $accounts->find($identity),
                    'access' => $permissions->desired($identity['groups']),
                ]);
            } else {
                $login = $accounts->resolve($identity);
                $permissions->sync($login, $identity['groups']);
            }
        } catch (\Exception $e) {
            if ($test === '') {
                // What went wrong is for the administrator, not for whoever sent the answer.
                Refusals::add($who, $e->getMessage());
                StaticContainer::get(LoggerInterface::class)->warning('RebelSAML: sign-in refused: {reason}', ['reason' => $e->getMessage()]);
                throw new \Exception(Piwik::translate('RebelSAML_ExceptionSignInFailed'));
            }
            TestRun::store($test, ['error' => $e->getMessage(), 'nameId' => $who]);
        }

        return ['test' => $test, 'login' => $login, 'session' => $session];
    }

    /**
     * The SCIM service of the identity provider. It signs in with the token made in Matomo, not as a user.
     */
    public function scim(): string
    {
        [$status, $body] = Scim::error(401, 'A valid bearer token is needed.');
        if (Scim::isToken(RebelSAML::$scimToken)) {
            $scim = new Scim($this->settings);
            try {
                [$status, $body] = Access::doAsSuperUser(fn () => $scim->handle(
                    (string) $_SERVER['REQUEST_METHOD'],
                    (string) ($_GET['path'] ?? ''),
                    $_GET,
                    json_decode((string) file_get_contents('php://input'), true)
                ));
            } catch (\Throwable $e) {
                StaticContainer::get(LoggerInterface::class)->error('RebelSAML: SCIM request failed: {reason}', ['reason' => $e->getMessage()]);
                [$status, $body] = Scim::error(500, 'The request could not be handled.');
            }
        }
        // Matomo's own helper knows no 201.
        http_response_code($status);
        Common::sendHeader('Content-Type: application/scim+json; charset=utf-8');

        return $body === null ? '' : (string) json_encode($body);
    }

    public function status(): string
    {
        Piwik::checkUserHasSuperUserAccess();
        $day = 86400;
        $certificates = [];
        foreach (Sso::certificates($this->settings->idpCertificate->getValue()) as $certificate) {
            $certificates[] = SpCertificate::expires($certificate);
        }
        $own = SpCertificate::get();
        $ownExpires = $own ? SpCertificate::expires($own['certificate']) : null;
        $soon = fn (?int $expires) => $expires !== null && $expires < time() + 30 * $day;

        $warnings = [];
        if (!ProxyHttp::isHttps()) {
            $warnings[] = 'WarningNoHttps';
        }
        if (!$this->settings->bindToBrowser->getValue()) {
            $warnings[] = 'WarningNotBound';
        }
        if ($this->settings->passwordLogin->getValue() === SystemSettings::PASSWORD_NONE && !$this->settings->breakGlass->getValue()) {
            $warnings[] = 'WarningNoBreakGlass';
        }
        if (str_starts_with(strtolower($this->settings->idpMetadataUrl->getValue()), 'http://')) {
            $warnings[] = 'WarningMetadataNotHttps';
        }
        if (array_filter($certificates, $soon)) {
            $warnings[] = 'WarningIdpCertificate';
        }
        if ($soon($ownExpires)) {
            $warnings[] = 'WarningSpCertificate';
        }

        return $this->renderTemplate('status', [
            'configured' => $this->sso->isConfigured(),
            'warnings' => $warnings,
            'certificates' => array_map(fn ($expires) => ['date' => $this->day($expires), 'days' => (int) floor(($expires - time()) / $day)], $certificates),
            'ownCertificate' => $ownExpires ? $this->day($ownExpires) : null,
            'entityId' => $this->settings->idpEntityId->getValue(),
            'ssoUrl' => $this->settings->idpSsoUrl->getValue(),
            'metadataUrl' => $this->settings->idpMetadataUrl->getValue(),
            'linked' => count((new Accounts($this->settings))->all()),
            'mappings' => count(Permissions::saved()),
            'refusals' => Refusals::recent(),
            'nonce' => Nonce::getNonce(self::NONCE),
        ]);
    }

    public function identityProvider(): string
    {
        Piwik::checkUserHasSuperUserAccess();
        $own = SpCertificate::get();

        return $this->renderTemplate('identityProvider', [
            'entityId' => $this->sso->entityId(),
            'acsUrl' => $this->sso->url('acs'),
            'metadataUrl' => $this->sso->url('metadata'),
            'ownCertificate' => $own ? $this->day(SpCertificate::expires($own['certificate'])) : null,
            'idpMetadataUrl' => $this->settings->idpMetadataUrl->getValue(),
            'idpEntityId' => $this->settings->idpEntityId->getValue(),
            'idpSsoUrl' => $this->settings->idpSsoUrl->getValue(),
            'scimUrl' => SettingsPiwik::getPiwikUrl() . 'scim/v2',
            'hasScimToken' => Scim::hasToken(),
            'texts' => $this->texts(),
        ]);
    }

    public function spCertificate(): string
    {
        Piwik::checkUserHasSuperUserAccess();
        $own = SpCertificate::get();
        if (!$own) {
            throw new \Exception(Piwik::translate('RebelSAML_NoSpCertificate'));
        }
        header('Content-Type: application/x-pem-file');
        header('Content-Disposition: attachment; filename="matomo-saml.pem"');

        return $own['certificate'];
    }

    public function groupMappings(): string
    {
        return $this->adminPage('groupMappings');
    }

    public function accounts(): string
    {
        return $this->adminPage('accounts');
    }

    private function adminPage(string $template): string
    {
        Piwik::checkUserHasSuperUserAccess();

        $sites = [];
        foreach (SitesManagerAPI::getInstance()->getAllSites() as $site) {
            $sites[] = ['id' => (int) $site['idsite'], 'name' => $site['name']];
        }

        return $this->renderTemplate($template, ['sites' => $sites, 'texts' => $this->texts()]);
    }

    public function metadata(): string
    {
        header('Content-Type: application/samlmetadata+xml; charset=utf-8');

        return $this->sso->metadata();
    }

    /**
     * @return array{nameId: string, email: string, login: string, groups: string[], attributes: array, assertion: string, expires: int, session: array{nameId: string, format: string, index: string}}
     */
    private function identityFromAnswer(): array
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$this->sso->isConfigured()) {
            throw new \Exception('No answer of an identity provider, or SAML is not set up.');
        }

        $requestId = null;
        if ($this->settings->bindToBrowser->getValue()) {
            $requestId = BrowserBinding::unpack((string) ($_COOKIE[BrowserBinding::COOKIE] ?? ''));
            BrowserBinding::forget();
            if ($requestId === '') {
                throw new \Exception('The browser has no login request of its own. It needs HTTPS, and a login started in Matomo.');
            }
        }

        $identity = $this->sso->read(Request::fromPost()->getStringParameter('SAMLResponse', ''), $requestId);
        (new Accounts($this->settings))->useOnce($identity['assertion'], $identity['expires']);

        return $identity;
    }

    private function day(?int $time): string
    {
        return $time === null ? '' : Date::factory($time)->getLocalized(Date::DATE_FORMAT_LONG);
    }

    /**
     * @return array<string, string>
     */
    private function texts(): array
    {
        $texts = [];
        foreach (self::PAGE_TEXTS as $key) {
            $texts[$key] = Piwik::translate('RebelSAML_' . $key);
        }

        return $texts;
    }
}
