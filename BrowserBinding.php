<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use Piwik\SettingsPiwik;

/**
 * Keeps the ID of a login request in the browser that started it. The identity provider answers
 * with a POST from another site, which the session cookie is not sent with, so the ID has a cookie
 * of its own that is.
 */
class BrowserBinding
{
    public const COOKIE = 'rebelsaml_request';
    private const SECONDS = 600;

    public static function remember(string $requestId): void
    {
        setcookie(self::COOKIE, self::pack($requestId, time() + self::SECONDS), [
            'expires' => time() + self::SECONDS,
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'None',
        ]);
    }

    public static function forget(): void
    {
        // The value is of no use a second time, so a cookie that cannot be cleared is left to run out.
        if (headers_sent()) {
            return;
        }
        setcookie(self::COOKIE, '', ['expires' => 1, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'None']);
    }

    public static function pack(string $requestId, int $expires): string
    {
        $value = $expires . '|' . $requestId;

        return $value . '|' . hash_hmac('sha256', $value, SettingsPiwik::getSalt());
    }

    /**
     * @return string the ID of the request, or an empty string when the value is not ours or too old
     */
    public static function unpack(string $cookie): string
    {
        $parts = explode('|', $cookie);
        if (count($parts) !== 3 || !hash_equals(self::pack($parts[1], (int) $parts[0]), $cookie) || (int) $parts[0] < time()) {
            return '';
        }

        return $parts[1];
    }
}
