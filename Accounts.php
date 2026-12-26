<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use Piwik\Access;
use Piwik\Common;
use Piwik\Date;
use Piwik\Db;
use Piwik\Piwik;
use Piwik\Plugins\UsersManager\API as UsersManagerAPI;
use Piwik\Plugins\UsersManager\Model as UserModel;

/**
 * Which Matomo account belongs to which person at the identity provider.
 */
class Accounts
{
    public const TABLE = 'rebelsaml_account';
    public const SEEN = 'rebelsaml_assertion';
    public const LINKED = 'linked';
    public const MATCHED = 'matched';
    public const CREATED = 'created';

    private UserModel $users;

    public function __construct(private SystemSettings $settings)
    {
        $this->users = new UserModel();
    }

    /**
     * Refuses an assertion that was used before.
     *
     * @throws \Exception
     */
    public function useOnce(string $assertion, int $expires): void
    {
        $table = Common::prefixTable(self::SEEN);
        $now = Date::now()->getDatetime();
        Db::query("DELETE FROM $table WHERE ts_expires < ?", [$now]);
        $inserted = Db::query(
            "INSERT IGNORE INTO $table (assertion, ts_expires) VALUES (?, ?)",
            [hash('sha256', $assertion), Date::factory(max($expires, time()))->addHour(1)->getDatetime()]
        );
        if ($assertion === '' || !Db::get()->rowCount($inserted)) {
            throw new \Exception('The assertion was used before.');
        }
    }

    /**
     * The login of the account that signs in: the linked one, an existing one that matches, or a new one.
     *
     * @param array{nameId: string, email: string, login: string} $identity
     * @throws \Exception when there is no account and none may be created
     */
    public function resolve(array $identity): string
    {
        $table = Common::prefixTable(self::TABLE);
        $found = $this->find($identity);
        $login = $found['login'];

        if ($found['how'] !== self::LINKED) {
            if ($found['how'] === self::CREATED) {
                Access::doAsSuperUser(function () use ($identity) {
                    // The password is stored as a hash that no password gives, so the account has none.
                    UsersManagerAPI::getInstance()->addUser($identity['login'], '(no password)', $identity['email'], true);
                });
            }
            Db::query("DELETE FROM $table WHERE name_id = ?", [$identity['nameId']]);
            Db::query(
                "INSERT INTO $table (login, name_id, ts_linked) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE name_id = VALUES(name_id), ts_linked = VALUES(ts_linked)",
                [$login, $identity['nameId'], Date::now()->getDatetime()]
            );
        }
        Db::query("UPDATE $table SET ts_last_login = ? WHERE login = ?", [Date::now()->getDatetime(), $login]);

        return $login;
    }

    /**
     * Whether an account may sign in with its password, by the rule of the settings.
     *
     * @param string $login the username or the email address, as typed
     */
    public function mayUsePassword(string $login): bool
    {
        $rule = $this->settings->passwordLogin->getValue();
        $user = $this->users->getUser($login) ?: $this->users->getUserByEmail($login);
        if ($rule === SystemSettings::PASSWORD_ALL || !$user) {
            return true;
        }
        if ($this->settings->breakGlass->getValue() && !empty($user['superuser_access'])) {
            return true;
        }

        return $rule === SystemSettings::PASSWORD_UNLINKED && !$this->isLinked($user['login']);
    }

    public function isLinked(string $login): bool
    {
        return (bool) Db::fetchOne('SELECT 1 FROM ' . Common::prefixTable(self::TABLE) . ' WHERE login = ?', [$login]);
    }

    /**
     * @return array{sites?: array<int, string>, superuser?: bool} the access the plugin gave the account
     */
    public function granted(string $login): array
    {
        $granted = Db::fetchOne('SELECT granted FROM ' . Common::prefixTable(self::TABLE) . ' WHERE login = ?', [$login]);

        return json_decode((string) $granted, true) ?: [];
    }

    /**
     * @param string[] $groups the groups the identity provider named last
     * @param array{sites: array<int, string>, superuser: bool} $granted
     */
    public function remember(string $login, array $groups, array $granted): void
    {
        Db::query(
            'UPDATE ' . Common::prefixTable(self::TABLE) . ' SET `groups` = ?, granted = ? WHERE login = ?',
            [json_encode(array_values($groups)), json_encode($granted), $login]
        );
    }

    /**
     * @return array<int, array<string, mixed>> the rows, with groups and granted as arrays
     */
    public function all(): array
    {
        $rows = Db::fetchAll('SELECT * FROM ' . Common::prefixTable(self::TABLE) . ' ORDER BY login');
        foreach ($rows as &$row) {
            $row['groups'] = json_decode((string) $row['groups'], true) ?: [];
            $row['granted'] = json_decode((string) $row['granted'], true) ?: [];
        }

        return $rows;
    }

    /**
     * Forgets who an account is at the identity provider. A deactivated account stays deactivated.
     */
    public function unlink(string $login): void
    {
        $table = Common::prefixTable(self::TABLE);
        Db::query("DELETE FROM $table WHERE login = ? AND active = 1", [$login]);
        Db::query("UPDATE $table SET name_id = NULL WHERE login = ?", [$login]);
    }

    /**
     * @return array<string, mixed>|null what is kept about an account, with groups as an array
     */
    public function get(string $login): ?array
    {
        $row = Db::fetchRow('SELECT * FROM ' . Common::prefixTable(self::TABLE) . ' WHERE login = ?', [$login]);
        if (!$row) {
            return null;
        }
        $row['groups'] = json_decode((string) $row['groups'], true) ?: [];

        return $row;
    }

    /**
     * Starts keeping track of an account that has not signed in through the identity provider.
     */
    public function provision(string $login): void
    {
        Db::query('INSERT IGNORE INTO ' . Common::prefixTable(self::TABLE) . ' (login) VALUES (?)', [$login]);
    }

    /**
     * @param 'active'|'external_id' $column
     */
    public function set(string $login, string $column, int|string|null $value): void
    {
        $column = ['active' => 'active', 'external_id' => 'external_id'][$column];
        Db::query('UPDATE ' . Common::prefixTable(self::TABLE) . " SET $column = ? WHERE login = ?", [$value, $login]);
    }

    public function isActive(string $login): bool
    {
        // An account that is not kept track of is active.
        return (string) Db::fetchOne('SELECT active FROM ' . Common::prefixTable(self::TABLE) . ' WHERE login = ?', [$login]) !== '0';
    }

    /**
     * @throws \Exception when the account is deactivated
     */
    private function active(string $login): string
    {
        if (!$this->isActive($login)) {
            throw new \Exception(Piwik::translate('RebelSAML_ExceptionDeactivated'));
        }

        return $login;
    }

    private function findExisting(array $identity): string
    {
        $user = match ($this->settings->matchBy->getValue()) {
            SystemSettings::MATCH_EMAIL => $identity['email'] !== '' ? $this->users->getUserByEmail($identity['email']) : [],
            SystemSettings::MATCH_LOGIN => $identity['login'] !== '' ? $this->users->getUser($identity['login']) : [],
            default => [],
        };

        return (string) ($user['login'] ?? '');
    }

    /**
     * The account a person would sign in to, without changing anything.
     *
     * @param array{nameId: string, email: string, login: string} $identity
     * @return array{login: string, how: string} how: linked before, an existing account that matches, or a new one
     * @throws \Exception when there is no account and none may be created
     */
    public function find(array $identity): array
    {
        $table = Common::prefixTable(self::TABLE);
        $login = (string) Db::fetchOne("SELECT login FROM $table WHERE name_id = ?", [$identity['nameId']]);
        if ($login !== '' && $this->users->userExists($login)) {
            return ['login' => $this->active($login), 'how' => self::LINKED];
        }

        $login = $this->findExisting($identity);
        if (strtolower($login) === 'anonymous' || strtolower($identity['login']) === 'anonymous') {
            // Access given to the anonymous user is access for everyone.
            throw new \Exception('The anonymous user cannot sign in.');
        }
        if ($login !== '') {
            $user = $this->users->getUser($login);
            if (!empty($user['superuser_access']) && mb_strtolower($user['email']) !== mb_strtolower($identity['email'])) {
                throw new \Exception('A super user is linked only when the email address matches.');
            }
            if (Db::fetchOne("SELECT 1 FROM $table WHERE login = ? AND name_id IS NOT NULL", [$login])) {
                throw new \Exception(Piwik::translate('RebelSAML_ExceptionLinkedToSomeoneElse'));
            }

            return ['login' => $this->active($login), 'how' => self::MATCHED];
        }

        if (!$this->settings->createAccounts->getValue()) {
            throw new \Exception(Piwik::translate('RebelSAML_ExceptionNoAccount'));
        }
        if ($identity['email'] === '' || $identity['login'] === '') {
            throw new \Exception(Piwik::translate('RebelSAML_ExceptionNoEmail'));
        }
        if ($this->users->userExists($identity['login']) || $this->users->getUserByEmail($identity['email'])) {
            throw new \Exception(Piwik::translate('RebelSAML_ExceptionAccountExists'));
        }

        return ['login' => $identity['login'], 'how' => self::CREATED];
    }
}
