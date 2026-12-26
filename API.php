<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use Piwik\Common;
use Piwik\Piwik;
use Piwik\Plugins\UsersManager\Model as UserModel;

/**
 * Group mappings and linked accounts of the SAML sign-in. For super users.
 *
 * @method static \Piwik\Plugins\RebelSAML\API getInstance()
 */
class API extends \Piwik\Plugin\API
{
    private SystemSettings $settings;

    public function __construct()
    {
        $this->settings = new SystemSettings();
    }

    /**
     * The groups of the identity provider and the access each gives.
     *
     * @return array<int, array{group: string, sites: string|int[], role: string}>
     */
    public function getMappings(): array
    {
        Piwik::checkUserHasSuperUserAccess();

        return Permissions::saved();
    }

    /**
     * What saving these mappings would change for the linked accounts. Saves nothing.
     *
     * @param string $mappings JSON, a list of {group, sites, role}; sites is a list of website IDs or "all",
     *     role is view, write, admin or superuser
     * @return array<int, array{login: string, loses: bool, superuser: ?bool, sites: array}>
     */
    public function previewMappings(string $mappings): array
    {
        Piwik::checkUserHasSuperUserAccess();

        return (new Permissions($this->settings, $this->decode($mappings)))->preview();
    }

    /**
     * Saves the mappings. They take effect at each person's next sign-in, or at once with $applyNow.
     *
     * @param string $mappings JSON, see previewMappings
     */
    public function saveMappings(string $mappings, bool $applyNow = false): void
    {
        Piwik::checkUserHasSuperUserAccess();

        $permissions = new Permissions($this->settings, $this->decode($mappings));
        $permissions->save();
        if ($applyNow) {
            $permissions->syncAll();
        }
    }

    /**
     * The accounts that are linked to a person at the identity provider, with their access and where it comes from.
     *
     * @return array<int, array{login: string, email: string, lastSignIn: ?string, superuser: bool, groups: string[],
     *     access: array<int, array{idSite: int, role: string, origin: ?string}>}>
     */
    public function getAccounts(string $search = ''): array
    {
        Piwik::checkUserHasSuperUserAccess();

        $permissions = new Permissions($this->settings);
        $users = new UserModel();
        $accounts = [];
        foreach ((new Accounts($this->settings))->all() as $account) {
            $user = $users->getUser($account['login']);
            if (!$user || ($search !== '' && mb_stripos($account['login'] . ' ' . $user['email'], $search) === false)) {
                continue;
            }
            $groups = array_values(array_unique(array_merge($account['groups'], Scim::groupsOf($account['login']))));
            $desired = $permissions->desired($groups);
            $access = [];
            foreach ($users->getSitesAccessFromUser($account['login']) as $row) {
                $byPlugin = ($account['granted']['sites'][$row['site']] ?? null) === $row['access'];
                $access[] = [
                    'idSite' => (int) $row['site'],
                    'role' => $row['access'],
                    // null: given by hand in Matomo; an empty string: the default websites
                    'origin' => $byPlugin ? ($desired['sites'][$row['site']]['origin'] ?? Permissions::DEFAULT_ORIGIN) : null,
                ];
            }
            $accounts[] = [
                'login' => $account['login'],
                'email' => $user['email'],
                'lastSignIn' => $account['ts_last_login'],
                'superuser' => (bool) $user['superuser_access'],
                'groups' => $groups,
                'linked' => $account['name_id'] !== null,
                'active' => (bool) $account['active'],
                'access' => $access,
            ];
        }

        return $accounts;
    }

    /**
     * Removes the link between an account and the person at the identity provider. The account and its access stay.
     */
    public function unlinkAccount(string $login): void
    {
        Piwik::checkUserHasSuperUserAccess();

        (new Accounts($this->settings))->unlink($login);
    }

    /**
     * Takes the identity provider from its metadata: from an address, which is then read again every day, or from the XML.
     */
    public function saveIdpMetadata(string $url = '', string $xml = ''): void
    {
        Piwik::checkUserHasSuperUserAccess();

        $url = Common::unsanitizeInputValue($url);
        $idp = $url !== '' ? Idp::fromUrl($url) : Idp::fromXml(Common::unsanitizeInputValue($xml));
        (new Idp($this->settings))->apply($idp, $url);
    }

    /**
     * Makes a new certificate and key for Matomo to sign its requests with. The identity provider needs the new certificate.
     */
    public function generateSpCertificate(): void
    {
        Piwik::checkUserHasSuperUserAccess();

        SpCertificate::generate();
    }

    /**
     * Uses a certificate and key of your own for Matomo to sign its requests with.
     *
     * @param string $certificate as PEM
     * @param string $key the private key of the certificate, as PEM and without a passphrase
     */
    public function setSpCertificate(string $certificate, #[\SensitiveParameter] string $key): void
    {
        Piwik::checkUserHasSuperUserAccess();

        SpCertificate::set(Common::unsanitizeInputValue($certificate), Common::unsanitizeInputValue($key));
    }

    /**
     * Lets an account that was deactivated sign in again.
     */
    public function reactivateAccount(string $login): void
    {
        Piwik::checkUserHasSuperUserAccess();

        (new Scim($this->settings))->reactivate($login);
    }

    /**
     * Makes the token the identity provider uses for SCIM. An earlier token stops working.
     *
     * @return array{token: string} the token, which cannot be read again
     */
    public function generateScimToken(): array
    {
        Piwik::checkUserHasSuperUserAccess();

        return ['token' => Scim::newToken()];
    }

    /**
     * Turns SCIM off: the token stops working.
     */
    public function revokeScimToken(): void
    {
        Piwik::checkUserHasSuperUserAccess();

        Scim::revokeToken();
    }

    private function decode(string $mappings): array
    {
        // Matomo encodes the quotes of what a request sends.
        $decoded = json_decode(Common::unsanitizeInputValue($mappings), true);
        if (!is_array($decoded)) {
            throw new \Exception(Piwik::translate('RebelSAML_ExceptionMappingGroup'));
        }

        return $decoded;
    }
}
