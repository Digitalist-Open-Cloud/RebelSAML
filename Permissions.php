<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use Piwik\Access;
use Piwik\Option;
use Piwik\Piwik;
use Piwik\Plugins\SitesManager\API as SitesManagerAPI;
use Piwik\Plugins\UsersManager\Model as UserModel;
use Piwik\Plugins\UsersManager\UserUpdater;

/**
 * Gives accounts the access their groups at the identity provider map to.
 *
 * The plugin keeps for each account which access it gave, and only ever lowers or takes away that.
 * Access that someone gave by hand in Matomo stays.
 */
class Permissions
{
    public const OPTION = 'RebelSAML.mappings';
    public const SUPERUSER = 'superuser';
    public const ALL_SITES = 'all';
    public const DEFAULT_ORIGIN = '';
    private const RANK = ['view' => 1, 'write' => 2, 'admin' => 3];

    private UserModel $users;
    /** @var array<int, array{group: string, sites: string|int[], role: string}> */
    private array $mappings;

    /**
     * @param array|null $mappings the mappings to work with, by default the saved ones
     */
    public function __construct(private SystemSettings $settings, ?array $mappings = null)
    {
        $this->users = new UserModel();
        $this->mappings = $mappings === null ? self::saved() : self::checked($mappings);
    }

    /**
     * @return array<int, array{group: string, sites: string|int[], role: string}>
     */
    public static function saved(): array
    {
        return json_decode((string) Option::get(self::OPTION), true) ?: [];
    }

    public function save(): void
    {
        Option::set(self::OPTION, json_encode($this->mappings));
    }

    /**
     * @return array<int, array{group: string, sites: string|int[], role: string}>
     */
    public function mappings(): array
    {
        return $this->mappings;
    }

    /**
     * The access a person with these groups should have.
     *
     * @param string[] $groups
     * @return array{sites: array<int, array{role: string, origin: string}>, superuser: bool}
     */
    public function desired(array $groups): array
    {
        $all = $this->allSites();
        $sites = [];
        $superuser = false;
        foreach ($this->mappings as $mapping) {
            if (!in_array($mapping['group'], $groups, true)) {
                continue;
            }
            if ($mapping['role'] === self::SUPERUSER) {
                $superuser = true;
                continue;
            }
            foreach ($mapping['sites'] === self::ALL_SITES ? $all : array_intersect($mapping['sites'], $all) as $idSite) {
                if (self::RANK[$mapping['role']] > (self::RANK[$sites[$idSite]['role'] ?? ''] ?? 0)) {
                    $sites[$idSite] = ['role' => $mapping['role'], 'origin' => $mapping['group']];
                }
            }
        }

        if (!$sites && !$superuser) {
            $default = $this->settings->defaultSites->getValue();
            $ids = $default === self::ALL_SITES ? $all : array_intersect(array_map('intval', array_filter(explode(',', $default))), $all);
            $sites = array_fill_keys($ids, ['role' => 'view', 'origin' => self::DEFAULT_ORIGIN]);
        }

        return ['sites' => $sites, 'superuser' => $superuser];
    }

    /**
     * What has to change for an account, without changing it.
     *
     * @param string[] $groups
     * @param array{sites?: array<int, string>, superuser?: bool} $granted what the plugin gave the account before
     * @return array{before: array<int, string>, after: array<int, string>, superuserBefore: bool, superuserAfter: bool,
     *     granted: array{sites: array<int, string>, superuser: bool}}
     */
    public function plan(string $login, array $groups, array $granted): array
    {
        $desired = $this->desired(array_merge($groups, Scim::groupsOf($login)));
        $before = array_column($this->users->getSitesAccessFromUser($login), 'access', 'site');
        $after = $before;
        $given = [];
        $had = $granted['sites'] ?? [];

        foreach (array_unique(array_merge(array_keys($desired['sites']), array_keys($had))) as $idSite) {
            $want = $desired['sites'][$idSite]['role'] ?? null;
            $current = $before[$idSite] ?? null;
            $byHand = $current !== null && $current !== ($had[$idSite] ?? null);
            if ($byHand && (!$want || self::RANK[$want] <= (self::RANK[$current] ?? 4))) {
                continue;
            }
            // ponytail: access by hand that a group raised is not kept apart, so it goes when the group does.
            if ($want) {
                $after[$idSite] = $given[$idSite] = $want;
            } else {
                unset($after[$idSite]);
            }
        }

        $superuserBefore = (bool) ($this->users->getUser($login)['superuser_access'] ?? false);
        $superuserGiven = $desired['superuser'] && (!$superuserBefore || !empty($granted['superuser']));
        $superuserAfter = $desired['superuser'] || ($superuserBefore && (empty($granted['superuser']) || $this->isLastSuperUser($login)));

        return [
            'before' => $before, 'after' => $after,
            'superuserBefore' => $superuserBefore, 'superuserAfter' => $superuserAfter,
            'granted' => ['sites' => $given, 'superuser' => $superuserGiven],
        ];
    }

    /**
     * Brings the access of an account in line with its groups.
     *
     * @param string[] $groups
     */
    public function sync(string $login, array $groups): void
    {
        $accounts = new Accounts($this->settings);
        $granted = $accounts->granted($login);
        $plan = $this->plan($login, $groups, $granted);

        if ($plan['superuserBefore'] !== $plan['superuserAfter']) {
            Access::doAsSuperUser(fn () => (new UserUpdater())->setSuperUserAccessWithoutCurrentPassword($login, (int) $plan['superuserAfter']));
            /**
             * An account became super user, or stopped being one, because of its groups.
             *
             * @param string $login
             * @param bool $isSuperUser
             */
            Piwik::postEvent('RebelSAML.superUser.changed', [$login, $plan['superuserAfter']]);
            // Matomo takes the access to websites away from an account it makes super user.
            $superuserGiven = $plan['granted']['superuser'];
            $plan = $this->plan($login, $groups, $granted);
            $plan['granted']['superuser'] = $superuserGiven;
        }

        foreach ($plan['before'] as $idSite => $role) {
            if (($plan['after'][$idSite] ?? null) !== $role) {
                $this->users->removeUserAccess($login, $role, [$idSite]);
            }
        }
        foreach ($plan['after'] as $idSite => $role) {
            if (($plan['before'][$idSite] ?? null) !== $role) {
                $this->users->addUserAccess($login, $role, [$idSite]);
            }
        }
        $accounts->remember($login, $groups, $plan['granted']);
    }

    /**
     * What these mappings would change for the accounts that are linked.
     *
     * @return array<int, array{login: string, loses: bool, superuser: ?bool, sites: array<int, array{idSite: int, from: ?string, to: ?string}>}>
     */
    public function preview(): array
    {
        $accounts = new Accounts($this->settings);
        $changes = [];
        foreach ($accounts->all() as $account) {
            $plan = $this->plan($account['login'], $account['groups'], $account['granted']);
            $sites = [];
            $loses = $plan['superuserBefore'] && !$plan['superuserAfter'];
            foreach (array_keys($plan['before'] + $plan['after']) as $idSite) {
                $from = $plan['before'][$idSite] ?? null;
                $to = $plan['after'][$idSite] ?? null;
                if ($from !== $to) {
                    $sites[] = ['idSite' => $idSite, 'from' => $from, 'to' => $to];
                    $loses = $loses || (self::RANK[$to] ?? 0) < (self::RANK[$from] ?? 0);
                }
            }
            if ($sites || $plan['superuserBefore'] !== $plan['superuserAfter']) {
                $changes[] = [
                    'login' => $account['login'],
                    'loses' => $loses,
                    'superuser' => $plan['superuserBefore'] !== $plan['superuserAfter'] ? $plan['superuserAfter'] : null,
                    'sites' => $sites,
                ];
            }
        }

        return $changes;
    }

    public function syncAll(): void
    {
        foreach ((new Accounts($this->settings))->all() as $account) {
            $this->sync($account['login'], $account['groups']);
        }
    }

    private function isLastSuperUser(string $login): bool
    {
        return array_column($this->users->getUsersHavingSuperUserAccess(), 'login') === [$login];
    }

    /**
     * @return int[]
     */
    private function allSites(): array
    {
        return array_map('intval', Access::doAsSuperUser(fn () => SitesManagerAPI::getInstance()->getAllSitesId()));
    }

    private static function checked(array $mappings): array
    {
        $checked = [];
        foreach ($mappings as $mapping) {
            $group = trim((string) ($mapping['group'] ?? ''));
            $role = (string) ($mapping['role'] ?? '');
            $sites = $mapping['sites'] ?? [];
            $sites = $sites === self::ALL_SITES ? self::ALL_SITES : array_values(array_unique(array_filter(array_map('intval', (array) $sites))));
            if ($group === '' || mb_strlen($group) > 255) {
                throw new \Exception(Piwik::translate('RebelSAML_ExceptionMappingGroup'));
            }
            if ($role !== self::SUPERUSER && (!isset(self::RANK[$role]) || !$sites)) {
                throw new \Exception(Piwik::translate('RebelSAML_ExceptionMappingIncomplete', [$group]));
            }
            $checked[] = ['group' => $group, 'sites' => $role === self::SUPERUSER ? [] : $sites, 'role' => $role];
        }

        return $checked;
    }
}
