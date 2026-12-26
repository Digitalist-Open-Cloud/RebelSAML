<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use OneLogin\Saml2\Auth as SamlAuth;
use OneLogin\Saml2\Constants;
use OneLogin\Saml2\Response;
use OneLogin\Saml2\Settings;
use OneLogin\Saml2\Utils;
use Piwik\SettingsPiwik;

/**
 * The SAML messages between Matomo, the service provider, and the identity provider.
 */
class Sso
{
    public function __construct(private SystemSettings $settings)
    {
    }

    public function isConfigured(): bool
    {
        return $this->settings->idpEntityId->getValue() !== ''
            && $this->settings->idpSsoUrl->getValue() !== ''
            && $this->settings->idpCertificate->getValue() !== '';
    }

    public function entityId(): string
    {
        return SettingsPiwik::getPiwikUrl();
    }

    public function url(string $action): string
    {
        return SettingsPiwik::getPiwikUrl() . 'index.php?module=RebelSAML&action=' . $action;
    }

    /**
     * @return array{url: string, id: string} where to send the browser, and the ID of the request
     */
    public function request(string $relayState = ''): array
    {
        $auth = new SamlAuth($this->librarySettings());
        $url = $auth->login($relayState ?: $this->url('acs'), [], false, false, true);

        return ['url' => $url, 'id' => $auth->getLastRequestID()];
    }

    /**
     * Checks the answer of the identity provider and tells who signed in.
     *
     * @param string|null $requestId the request the answer has to belong to, null to accept any
     * @return array{nameId: string, email: string, login: string, groups: string[], attributes: array<string, string[]>, assertion: string, expires: int, session: array{nameId: string, format: string, index: string}}
     * @throws \Exception when the answer is not valid
     */
    public function read(string $samlResponse, ?string $requestId): array
    {
        // The address the answer was sent to is compared with Matomo's own, not with what a proxy passed on.
        Utils::setBaseURL(SettingsPiwik::getPiwikUrl());
        $response = new Response(new Settings($this->librarySettings()), $samlResponse);
        if (!$response->isValid($requestId)) {
            throw new \Exception((string) $response->getError());
        }

        $attributes = $response->getAttributes();
        $nameId = (string) $response->getNameId();
        $first = fn (string $setting) => (string) ($attributes[$this->settings->$setting->getValue()][0] ?? '');
        $email = $first('emailAttribute') ?: (filter_var($nameId, FILTER_VALIDATE_EMAIL) ? $nameId : '');
        if ($nameId === '') {
            throw new \Exception('The answer names nobody.');
        }

        return [
            'nameId' => $nameId,
            'email' => $email,
            'login' => $first('loginAttribute') ?: $email,
            'groups' => array_values(array_map('strval', $attributes[$this->settings->groupsAttribute->getValue() ?: 'groups'] ?? [])),
            'attributes' => $attributes,
            'assertion' => (string) $response->getAssertionId(),
            'session' => ['nameId' => $nameId, 'format' => (string) $response->getNameIdFormat(), 'index' => (string) $response->getSessionIndex()],
            'expires' => (int) $response->getAssertionNotOnOrAfter(),
        ];
    }

    public function metadata(): string
    {
        return (new Settings($this->librarySettings(), true))->getSPMetadata();
    }

    /**
     * The certificates in a text, one or several: as PEM, or as the text between the BEGIN and END lines.
     *
     * @return string[] as PEM, empty when a part of the text is no certificate
     */
    public static function certificates(string $value): array
    {
        $blocks = preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $value, $found) ? $found[0] : [$value];
        $certificates = [];
        foreach ($blocks as $block) {
            $pem = Utils::formatCert($block);
            if (trim($block) === '' || !@openssl_x509_read($pem)) {
                return [];
            }
            $certificates[] = $pem;
        }

        return $certificates;
    }

    /**
     * @param array{nameId: string, format: string, index: string} $session what the identity provider called the session
     * @return string where to send the browser to end the session at the identity provider, or an empty string when it has no such address
     */
    public function logoutUrl(array $session): string
    {
        if ($this->settings->idpSloUrl->getValue() === '' || !$this->isConfigured()) {
            return '';
        }

        return (string) (new SamlAuth($this->librarySettings()))->logout(
            SettingsPiwik::getPiwikUrl(),
            [],
            $session['nameId'],
            $session['index'] ?: null,
            true,
            $session['format'] ?: null
        );
    }

    /**
     * Takes a logout request of the identity provider, read from the query of the request.
     *
     * @param callable $endSession ends the session of this browser
     * @return string where to send the browser with the answer
     * @throws \Exception when the request is not signed by the identity provider
     */
    public function logoutRequested(callable $endSession): string
    {
        if (empty($_GET['Signature'])) {
            throw new \Exception('The logout request is not signed.');
        }
        Utils::setBaseURL(SettingsPiwik::getPiwikUrl());
        $auth = new SamlAuth($this->librarySettings());
        $url = $auth->processSLO(false, null, false, $endSession, true);
        if ($auth->getErrors()) {
            throw new \Exception((string) $auth->getLastErrorReason());
        }

        return (string) $url;
    }

    private function librarySettings(): array
    {
        $own = SpCertificate::get();

        return [
            'strict' => true,
            'sp' => [
                'entityId' => $this->entityId(),
                'assertionConsumerService' => ['url' => $this->url('acs'), 'binding' => Constants::BINDING_HTTP_POST],
                'singleLogoutService' => ['url' => $this->url('sls'), 'binding' => Constants::BINDING_HTTP_REDIRECT],
                'NameIDFormat' => Constants::NAMEID_UNSPECIFIED,
                'x509cert' => $own['certificate'] ?? '',
                'privateKey' => $own['key'] ?? '',
            ],
            'idp' => [
                'entityId' => $this->settings->idpEntityId->getValue(),
                'singleSignOnService' => ['url' => $this->settings->idpSsoUrl->getValue(), 'binding' => Constants::BINDING_HTTP_REDIRECT],
                'singleLogoutService' => ['url' => $this->settings->idpSloUrl->getValue(), 'binding' => Constants::BINDING_HTTP_REDIRECT],
                'x509certMulti' => ['signing' => self::certificates($this->settings->idpCertificate->getValue())],
            ],
            'security' => [
                'requestedAuthnContext' => false,
                'authnRequestsSigned' => $own !== null,
                'logoutRequestSigned' => $own !== null,
                'logoutResponseSigned' => $own !== null,
                // Without the binding Matomo does not know which request a browser made, so it cannot tell
                // an answer to a request from one nobody asked for.
                'rejectUnsolicitedResponsesWithInResponseTo' => (bool) $this->settings->bindToBrowser->getValue(),
            ],
        ];
    }
}
