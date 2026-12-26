<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use Piwik\Common;
use Piwik\Date;
use Piwik\Db;
use Piwik\Option;
use Piwik\Piwik;
use Piwik\Plugins\UsersManager\API as UsersManagerAPI;
use Piwik\Plugins\UsersManager\Model;
use Piwik\SettingsPiwik;

/**
 * SCIM 2.0: the identity provider creates, changes and deactivates accounts, and tells who is in which group.
 *
 * An account is known by its username. Deleting an account deactivates it, so what it owns in Matomo stays.
 */
class Scim
{
    public const GROUPS = 'rebelsaml_group';
    private const TOKEN = 'RebelSAML.scimToken';
    private const USER = 'urn:ietf:params:scim:schemas:core:2.0:User';
    private const GROUP = 'urn:ietf:params:scim:schemas:core:2.0:Group';
    private const LIST = 'urn:ietf:params:scim:api:messages:2.0:ListResponse';
    private const MAX = 200;

    private Model $users;
    private Accounts $accounts;

    public function __construct(private SystemSettings $settings)
    {
        $this->users = new Model();
        $this->accounts = new Accounts($settings);
    }

    /**
     * @return string the new token, which is shown once and kept as a hash
     */
    public static function newToken(): string
    {
        $token = bin2hex(random_bytes(32));
        Option::set(self::TOKEN, hash('sha256', $token));

        return $token;
    }

    public static function revokeToken(): void
    {
        Option::delete(self::TOKEN);
    }

    public static function hasToken(): bool
    {
        return (string) Option::get(self::TOKEN) !== '';
    }

    public static function isToken(#[\SensitiveParameter] string $token): bool
    {
        $hash = (string) Option::get(self::TOKEN);

        return $hash !== '' && $token !== '' && hash_equals($hash, hash('sha256', $token));
    }

    /**
     * @return string[] the names of the groups SCIM put an account in
     */
    public static function groupsOf(string $login): array
    {
        $names = [];
        // ponytail: reads every group; a table of members when there are thousands of groups.
        foreach (Db::fetchAll('SELECT name, members FROM ' . Common::prefixTable(self::GROUPS)) as $group) {
            if (in_array($login, json_decode($group['members'], true) ?: [], true)) {
                $names[] = $group['name'];
            }
        }

        return $names;
    }

    /**
     * @param string $path what follows the address of the SCIM service, like /Users/anna
     * @param array<string, mixed> $query
     * @return array{0: int, 1: ?array} the status and the body of the answer
     */
    public function handle(string $method, string $path, array $query, ?array $body): array
    {
        $parts = explode('/', trim($path, '/'), 2);
        $id = rawurldecode($parts[1] ?? '');
        $type = ['users' => 'User', 'groups' => 'Group'][strtolower($parts[0])] ?? null;
        $body = $body ?? [];

        try {
            if ($type === null) {
                return $method === 'GET' ? $this->describe(strtolower($parts[0])) : self::error(404, 'Not found.');
            }
            if ($id === '') {
                return match ($method) {
                    'GET' => $this->list($type, $query),
                    'POST' => [201, $this->{'create' . $type}($body)],
                    default => self::error(405, 'Method not allowed.'),
                };
            }
            if ($this->{'read' . $type}($id) === null) {
                return self::error(404, "$type $id does not exist.");
            }

            return match ($method) {
                'GET' => [200, $this->{'read' . $type}($id)],
                'PUT' => [200, $this->{'change' . $type}($id, $body, true)],
                'PATCH' => [200, $this->{'change' . $type}($id, $this->operations($body), false)],
                'DELETE' => [204, $this->{'delete' . $type}($id)],
                default => self::error(405, 'Method not allowed.'),
            };
        } catch (ScimException $e) {
            return self::error($e->getCode(), $e->getMessage(), $e->scimType);
        }
    }

    /**
     * @return array{0: int, 1: array}
     */
    public static function error(int $status, string $detail, string $scimType = ''): array
    {
        return [$status, array_filter([
            'schemas' => ['urn:ietf:params:scim:api:messages:2.0:Error'],
            'status' => (string) $status,
            'scimType' => $scimType,
            'detail' => $detail,
        ])];
    }

    public function reactivate(string $login): void
    {
        $this->setActive($login, true);
    }

    private function describe(string $what): array
    {
        $types = [];
        foreach (['User' => self::USER, 'Group' => self::GROUP] as $name => $schema) {
            $types[] = ['schemas' => ['urn:ietf:params:scim:schemas:core:2.0:ResourceType'], 'id' => $name, 'name' => $name, 'endpoint' => "/{$name}s", 'schema' => $schema];
        }

        return match ($what) {
            'serviceproviderconfig' => [200, [
                'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:ServiceProviderConfig'],
                'patch' => ['supported' => true],
                'bulk' => ['supported' => false, 'maxOperations' => 0, 'maxPayloadSize' => 0],
                'filter' => ['supported' => true, 'maxResults' => self::MAX],
                'changePassword' => ['supported' => false],
                'sort' => ['supported' => false],
                'etag' => ['supported' => false],
                'authenticationSchemes' => [['type' => 'oauthbearertoken', 'name' => 'Bearer token', 'description' => 'The token made in Matomo.']],
            ]],
            'resourcetypes' => [200, $this->page($types, [])],
            'schemas' => [200, $this->page([], [])],
            default => self::error(404, 'Not found.'),
        };
    }

    private function list(string $type, array $query): array
    {
        $filter = trim((string) ($query['filter'] ?? ''));
        $wanted = null;
        if ($filter !== '') {
            $attributes = $type === 'User' ? 'userName|externalId' : 'displayName|externalId';
            if (!preg_match('/^(' . $attributes . ')\s+eq\s+"(.*)"$/i', $filter, $wanted)) {
                throw new ScimException("Only a filter like userName eq \"anna\" is understood, on: $attributes.", 400, 'invalidFilter');
            }
        }

        $all = [];
        if ($type === 'User') {
            foreach ($this->users->getUsersLogin() as $login) {
                $all[] = $this->readUser($login);
            }
        } else {
            foreach (Db::fetchAll('SELECT id FROM ' . Common::prefixTable(self::GROUPS) . ' ORDER BY name') as $row) {
                $all[] = $this->readGroup($row['id']);
            }
        }
        $all = array_values(array_filter($all, function ($one) use ($wanted) {
            // Usernames are compared the way Matomo compares them at sign-in.
            return $one !== null && (!$wanted || mb_strtolower((string) ($one[$this->attribute($wanted[1])] ?? '')) === mb_strtolower($wanted[2]));
        }));
        if (str_contains((string) ($query['excludedAttributes'] ?? ''), 'members')) {
            $all = array_map(fn ($one) => array_diff_key($one, ['members' => 1]), $all);
        }

        return [200, $this->page($all, $query)];
    }

    private function attribute(string $name): string
    {
        return ['username' => 'userName', 'externalid' => 'externalId', 'displayname' => 'displayName'][strtolower($name)];
    }

    private function page(array $all, array $query): array
    {
        $start = max(1, (int) ($query['startIndex'] ?? 1));
        $count = min(self::MAX, max(0, (int) ($query['count'] ?? self::MAX)));
        $resources = array_slice($all, $start - 1, $count);

        return ['schemas' => [self::LIST], 'totalResults' => count($all), 'startIndex' => $start, 'itemsPerPage' => count($resources), 'Resources' => $resources];
    }

    private function readUser(string $login): ?array
    {
        $user = $login === 'anonymous' ? null : $this->users->getUser($login);
        if (!$user) {
            return null;
        }
        $account = $this->accounts->get($user['login']);

        return array_filter([
            'schemas' => [self::USER],
            'id' => $user['login'],
            'externalId' => $account['external_id'] ?? null,
            'userName' => $user['login'],
            'active' => (bool) ($account['active'] ?? true),
            'emails' => [['value' => $user['email'], 'primary' => true]],
            'groups' => array_map(fn ($name) => ['display' => $name], self::groupsOf($user['login'])),
            'meta' => ['resourceType' => 'User', 'location' => $this->location('Users', $user['login'])],
        ], fn ($value) => $value !== null);
    }

    private function createUser(array $body): array
    {
        $login = trim((string) ($body['userName'] ?? ''));
        $email = $this->email($body) ?? (Piwik::isValidEmailString($login) ? $login : '');
        if ($login === '' || $email === '') {
            throw new ScimException('An account needs a userName and an email address.', 400, 'invalidValue');
        }
        if ($this->users->userExists($login) || $this->users->getUserByEmail($email)) {
            throw new ScimException('An account with this userName or email address exists.', 409, 'uniqueness');
        }
        try {
            // The password is stored as a hash that no password gives, so the account has none.
            UsersManagerAPI::getInstance()->addUser($login, '(no password)', $email, true);
        } catch (\Exception $e) {
            throw new ScimException($e->getMessage(), 400, 'invalidValue');
        }

        return $this->changeUser($login, $body, false);
    }

    private function changeUser(string $login, array $body, bool $whole): array
    {
        $login = $this->users->getUser($login)['login'];
        if (isset($body['userName']) && mb_strtolower((string) $body['userName']) !== mb_strtolower($login)) {
            throw new ScimException('The userName of an account cannot be changed.', 400, 'mutability');
        }
        $email = $this->email($body);
        if ($email !== null && $email !== $this->users->getUser($login)['email']) {
            if (!Piwik::isValidEmailString($email)) {
                throw new ScimException('The email address is not valid.', 400, 'invalidValue');
            }
            if ($this->users->getUserByEmail($email)) {
                throw new ScimException('Another account has this email address.', 409, 'uniqueness');
            }
            $this->users->updateUserFields($login, ['email' => $email]);
        }

        $this->accounts->provision($login);
        if (array_key_exists('externalId', $body) || $whole) {
            $this->accounts->set($login, 'external_id', isset($body['externalId']) ? (string) $body['externalId'] : null);
        }
        if (array_key_exists('active', $body)) {
            $this->setActive($login, filter_var($body['active'], FILTER_VALIDATE_BOOLEAN));
        }
        $this->sync([$login]);

        return $this->readUser($login);
    }

    private function deleteUser(string $login): null
    {
        $this->accounts->provision($this->users->getUser($login)['login']);
        $this->setActive($this->users->getUser($login)['login'], false);

        return null;
    }

    private function setActive(string $login, bool $active): void
    {
        if ($active === $this->accounts->isActive($login)) {
            return;
        }
        if (!$active) {
            $others = array_filter(
                $this->users->getUsersHavingSuperUserAccess(),
                fn ($user) => $user['login'] !== $login && $this->accounts->isActive($user['login'])
            );
            if (!$others && !empty($this->users->getUser($login)['superuser_access'])) {
                throw new ScimException('The last super user cannot be deactivated.', 400, 'mutability');
            }
            // Nothing that is signed in, and no token, outlives the deactivation.
            $this->users->deleteAllTokensForUser($login);
            $this->users->updateUserFields($login, ['ts_sessions_invalidated' => Date::now()->getDatetime()]);
        }
        $this->accounts->set($login, 'active', (int) $active);
        /**
         * An account was deactivated or reactivated.
         *
         * @param string $login
         * @param bool $active
         */
        Piwik::postEvent('RebelSAML.account.activeChanged', [$login, $active]);
    }

    private function email(array $body): ?string
    {
        $emails = $body['emails'] ?? null;
        if (!is_array($emails) || !$emails) {
            return null;
        }
        $primary = array_filter($emails, fn ($one) => filter_var($one['primary'] ?? false, FILTER_VALIDATE_BOOLEAN));

        return trim((string) ((reset($primary) ?: reset($emails))['value'] ?? '')) ?: null;
    }

    private function readGroup(string $id): ?array
    {
        $group = Db::fetchRow('SELECT * FROM ' . Common::prefixTable(self::GROUPS) . ' WHERE id = ?', [$id]);
        if (!$group) {
            return null;
        }

        return array_filter([
            'schemas' => [self::GROUP],
            'id' => $group['id'],
            'externalId' => $group['external_id'],
            'displayName' => $group['name'],
            'members' => array_map(fn ($login) => ['value' => $login, 'display' => $login], json_decode($group['members'], true) ?: []),
            'meta' => ['resourceType' => 'Group', 'location' => $this->location('Groups', $group['id'])],
        ], fn ($value) => $value !== null);
    }

    private function createGroup(array $body): array
    {
        $id = Common::generateUniqId();
        $name = $this->groupName($body, '');
        Db::query(
            'INSERT INTO ' . Common::prefixTable(self::GROUPS) . ' (id, name, external_id, members) VALUES (?, ?, ?, ?)',
            [$id, $name, isset($body['externalId']) ? (string) $body['externalId'] : null, '[]']
        );

        return $this->changeGroup($id, ['members' => $body['members'] ?? []], false);
    }

    private function changeGroup(string $id, array $body, bool $whole): array
    {
        $table = Common::prefixTable(self::GROUPS);
        $group = Db::fetchRow("SELECT * FROM $table WHERE id = ?", [$id]);
        $before = json_decode($group['members'], true) ?: [];
        $members = $before;
        if (array_key_exists('members', $body) || $whole) {
            $members = $this->logins($body['members'] ?? []);
        }
        $members = array_diff(array_merge($members, $this->logins($body['+members'] ?? [])), $this->logins($body['-members'] ?? []));
        $members = array_values(array_unique($members));
        $name = isset($body['displayName']) || $whole ? $this->groupName($body, $id) : $group['name'];
        $externalId = array_key_exists('externalId', $body) || $whole ? ($body['externalId'] ?? null) : $group['external_id'];

        Db::query("UPDATE $table SET name = ?, external_id = ?, members = ? WHERE id = ?", [$name, $externalId, json_encode($members), $id]);
        // A group with a new name is another group to the mappings, so all its members are looked at again.
        $this->sync($name === $group['name'] ? array_merge(array_diff($before, $members), array_diff($members, $before)) : array_merge($before, $members));

        return $this->readGroup($id);
    }

    private function deleteGroup(string $id): null
    {
        $table = Common::prefixTable(self::GROUPS);
        $members = json_decode((string) Db::fetchOne("SELECT members FROM $table WHERE id = ?", [$id]), true) ?: [];
        Db::query("DELETE FROM $table WHERE id = ?", [$id]);
        $this->sync($members);

        return null;
    }

    private function groupName(array $body, string $id): string
    {
        $name = trim((string) ($body['displayName'] ?? ''));
        if ($name === '' || mb_strlen($name) > 255) {
            throw new ScimException('A group needs a displayName of at most 255 characters.', 400, 'invalidValue');
        }
        if (Db::fetchOne('SELECT 1 FROM ' . Common::prefixTable(self::GROUPS) . ' WHERE name = ? AND id <> ?', [$name, $id])) {
            throw new ScimException('A group with this displayName exists.', 409, 'uniqueness');
        }

        return $name;
    }

    /**
     * @param mixed $members as SCIM names them: a list of {value: id}
     * @return string[] the usernames of those that exist
     */
    private function logins($members): array
    {
        $logins = [];
        foreach (is_array($members) ? $members : [] as $member) {
            $user = $this->users->getUser((string) (is_array($member) ? ($member['value'] ?? '') : $member));
            if ($user && $user['login'] !== 'anonymous') {
                $logins[] = $user['login'];
            }
        }

        return $logins;
    }

    /**
     * Turns the operations of a PATCH into the attributes to change. Members to add and to remove are
     * given as +members and -members.
     */
    private function operations(array $body): array
    {
        $changes = [];
        foreach ($body['Operations'] ?? [] as $operation) {
            $op = strtolower((string) ($operation['op'] ?? ''));
            $path = (string) ($operation['path'] ?? '');
            $value = $operation['value'] ?? null;
            if (!in_array($op, ['add', 'replace', 'remove'], true)) {
                throw new ScimException('An operation is add, replace or remove.', 400, 'invalidSyntax');
            }
            if ($path === '') {
                foreach (is_array($value) ? $value : [] as $name => $one) {
                    $changes[$name === 'members' && $op === 'add' ? '+members' : $name] = $one;
                }
            } elseif (preg_match('/^members\[value eq "(.*)"\]$/i', $path, $member)) {
                $changes['-members'][] = ['value' => $member[1]];
            } elseif (strtolower($path) === 'members') {
                if ($op === 'replace' || ($op === 'remove' && $value === null)) {
                    $changes['members'] = $op === 'replace' ? $value : [];
                } else {
                    $key = $op === 'add' ? '+members' : '-members';
                    $changes[$key] = array_merge($changes[$key] ?? [], is_array($value) ? $value : []);
                }
            } elseif (preg_match('/^emails(\[.*\])?(\.value)?$/i', $path)) {
                $changes['emails'] = is_array($value) ? $value : [['value' => $value, 'primary' => true]];
            } elseif ($op !== 'remove' || strtolower($path) === 'externalid') {
                $changes[$path] = $op === 'remove' ? null : $value;
            }
        }

        return $changes;
    }

    /**
     * Brings the access of accounts in line with their groups.
     *
     * @param string[] $logins
     */
    private function sync(array $logins): void
    {
        $permissions = new Permissions($this->settings);
        foreach (array_unique($logins) as $login) {
            $this->accounts->provision($login);
            $permissions->sync($login, $this->accounts->get($login)['groups']);
        }
    }

    private function location(string $kind, string $id): string
    {
        return SettingsPiwik::getPiwikUrl() . 'index.php?module=RebelSAML&action=scim&path=/' . $kind . '/' . rawurlencode($id);
    }
}
