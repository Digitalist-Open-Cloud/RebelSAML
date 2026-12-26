<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use Piwik\Option;
use Piwik\Piwik;
use Piwik\SettingsPiwik;

/**
 * The certificate Matomo signs its requests to the identity provider with, and its key.
 */
class SpCertificate
{
    public const OPTION = 'RebelSAML.spCertificate';
    private const YEARS = 10;

    /**
     * @return array{certificate: string, key: string}|null
     */
    public static function get(): ?array
    {
        return json_decode((string) Option::get(self::OPTION), true) ?: null;
    }

    public static function generate(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $name = ['commonName' => substr((string) parse_url(SettingsPiwik::getPiwikUrl(), PHP_URL_HOST) ?: 'Matomo', 0, 64)];
        $request = openssl_csr_new($name, $key, ['digest_alg' => 'sha256']);
        $signed = openssl_csr_sign($request, null, $key, self::YEARS * 365, ['digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
        openssl_x509_export($signed, $certificate);
        openssl_pkey_export($key, $privateKey);
        self::set($certificate, $privateKey);
    }

    /**
     * @throws \Exception when the certificate and the key do not belong together
     */
    public static function set(string $certificate, #[\SensitiveParameter] string $key): void
    {
        $certificate = Sso::certificates($certificate)[0] ?? '';
        if ($certificate === '' || !@openssl_x509_check_private_key($certificate, $key)) {
            throw new \Exception(Piwik::translate('RebelSAML_ExceptionSpCertificate'));
        }
        Option::set(self::OPTION, json_encode(['certificate' => $certificate, 'key' => $key]));
    }

    /**
     * @return int|null when the certificate stops being valid, as a Unix time
     */
    public static function expires(string $certificate): ?int
    {
        $parsed = @openssl_x509_parse($certificate);

        return $parsed ? (int) $parsed['validTo_time_t'] : null;
    }
}
