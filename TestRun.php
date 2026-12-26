<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use Piwik\Common;
use Piwik\Option;
use Piwik\SettingsPiwik;

/**
 * A sign-in an administrator makes to see what arrives, that signs nobody in and changes nothing.
 *
 * The identity provider gives back the RelayState of a request, so the mark of a test travels in it.
 * It is signed, so only Matomo can make one.
 */
class TestRun
{
    private const PREFIX = 'rebelsaml-test.';
    private const OPTION = 'RebelSAML.test.';
    private const SECONDS = 900;

    public static function start(): string
    {
        $value = self::PREFIX . (time() + self::SECONDS) . '.' . Common::generateUniqId();

        return $value . '.' . self::sign($value);
    }

    /**
     * @return string the token of the test, or an empty string when the RelayState is not a test of ours
     */
    public static function token(string $relayState): string
    {
        $parts = explode('.', $relayState);
        if (count($parts) !== 4 || $parts[0] . '.' !== self::PREFIX || (int) $parts[1] < time()) {
            return '';
        }

        return hash_equals(self::sign(implode('.', array_slice($parts, 0, 3))), $parts[3]) ? $parts[2] : '';
    }

    public static function store(string $token, array $result): void
    {
        Option::set(self::OPTION . $token, json_encode($result));
    }

    /**
     * @return array|null the result, which is then gone
     */
    public static function take(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]+$/', $token)) {
            return null;
        }
        $result = json_decode((string) Option::get(self::OPTION . $token), true);
        Option::delete(self::OPTION . $token);

        return $result ?: null;
    }

    /**
     * Removes the results nobody came back for.
     */
    public static function forget(): void
    {
        Option::deleteLike(self::OPTION . '%');
    }

    private static function sign(string $value): string
    {
        return hash_hmac('sha256', $value, SettingsPiwik::getSalt());
    }
}
