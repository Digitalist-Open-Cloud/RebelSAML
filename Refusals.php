<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use Piwik\Common;
use Piwik\Date;
use Piwik\Db;

/**
 * The sign-ins that were refused lately and why, for the administrator.
 */
class Refusals
{
    public const TABLE = 'rebelsaml_refusal';
    private const KEPT = 100;

    public static function add(string $who, string $reason): void
    {
        $table = Common::prefixTable(self::TABLE);
        Db::query(
            "INSERT INTO $table (ts, who, reason) VALUES (?, ?, ?)",
            [Date::now()->getDatetime(), mb_substr($who, 0, 255), mb_substr($reason, 0, 1000)]
        );
        $oldest = Db::fetchOne("SELECT id FROM $table ORDER BY id DESC LIMIT 1 OFFSET " . self::KEPT);
        if ($oldest) {
            Db::query("DELETE FROM $table WHERE id <= ?", [$oldest]);
        }
    }

    /**
     * @return array<int, array{ts: string, who: string, reason: string}> the newest first
     */
    public static function recent(int $limit = 20): array
    {
        return Db::fetchAll('SELECT ts, who, reason FROM ' . Common::prefixTable(self::TABLE) . ' ORDER BY id DESC LIMIT ' . $limit);
    }
}
