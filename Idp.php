<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use OneLogin\Saml2\IdPMetadataParser;
use Piwik\Http;
use Piwik\Piwik;

/**
 * Reads what Matomo needs to know about the identity provider from its metadata.
 */
class Idp
{
    public function __construct(private SystemSettings $settings)
    {
    }

    /**
     * @return array{entityId: string, ssoUrl: string, certificate: string, sloUrl: string}
     * @throws \Exception when the metadata cannot be read or lacks something
     */
    public static function fromXml(string $xml): array
    {
        try {
            $idp = IdPMetadataParser::parseXML($xml)['idp'] ?? [];
        } catch (\Throwable $e) {
            $idp = [];
        }
        $certificates = array_merge(
            array_filter([$idp['x509cert'] ?? '']),
            $idp['x509certMulti']['signing'] ?? []
        );
        $found = [
            'entityId' => (string) ($idp['entityId'] ?? ''),
            'ssoUrl' => (string) ($idp['singleSignOnService']['url'] ?? ''),
            'certificate' => implode("\n", Sso::certificates(implode("\n", array_map([\OneLogin\Saml2\Utils::class, 'formatCert'], $certificates)))),
        ];
        if (in_array('', $found, true)) {
            throw new \Exception(Piwik::translate('RebelSAML_ExceptionMetadataNotReadable'));
        }

        return $found + ['sloUrl' => (string) ($idp['singleLogoutService']['url'] ?? '')];
    }

    /**
     * @return array{entityId: string, ssoUrl: string, certificate: string, sloUrl: string}
     * @throws \Exception
     */
    public static function fromUrl(string $url): array
    {
        if (!preg_match('#^https?://#i', $url)) {
            throw new \Exception(Piwik::translate('RebelSAML_ExceptionMetadataUrl'));
        }
        try {
            $xml = (string) Http::sendHttpRequest($url, 10);
        } catch (\Exception $e) {
            throw new \Exception(Piwik::translate('RebelSAML_ExceptionMetadataNotFetched', [$e->getMessage()]));
        }

        return self::fromXml($xml);
    }

    /**
     * @param array{entityId: string, ssoUrl: string, certificate: string, sloUrl: string} $idp
     */
    public function apply(array $idp, string $url = ''): void
    {
        $this->settings->idpEntityId->setValue($idp['entityId']);
        $this->settings->idpSsoUrl->setValue($idp['ssoUrl']);
        $this->settings->idpCertificate->setValue($idp['certificate']);
        $this->settings->idpSloUrl->setValue($idp['sloUrl']);
        $this->settings->idpMetadataUrl->setValue($url);
        $this->settings->save();
    }

    /**
     * Reads the metadata address again, so a certificate the identity provider replaced is picked up.
     */
    public function refresh(): void
    {
        $url = $this->settings->idpMetadataUrl->getValue();
        if ($url !== '') {
            $this->apply(self::fromUrl($url), $url);
        }
    }
}
