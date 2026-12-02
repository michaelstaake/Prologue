<?php
class Setting extends Model {
    public static function get($key) {
        $row = Database::query("SELECT `value` FROM settings WHERE `key` = ?", [$key])->fetchColumn();
        return $row !== false ? $row : null;
    }

    public static function inviteCodesPerUser(): int {
        $limit = filter_var(self::get('invite_codes_per_user'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $limit === false ? 3 : $limit;
    }

    /** @param list<string> $keys */
    public static function getMany(array $keys): array {
        if ($keys === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($keys), '?'));
        return Database::query(
            "SELECT `key`, `value` FROM settings WHERE `key` IN ($placeholders)",
            $keys,
        )->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public static function set($key, $value) {
        Database::query("INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)", [$key, $value]);
    }

    /** @param non-empty-array<string, string> $values */
    public static function setMany(array $values): void {
        $placeholders = implode(', ', array_fill(0, count($values), '(?, ?)'));
        $parameters = [];
        foreach ($values as $key => $value) {
            $parameters[] = $key;
            $parameters[] = $value;
        }
        Database::query(
            "INSERT INTO settings (`key`, `value`) VALUES $placeholders ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
            $parameters,
        );
    }

    /** @param non-empty-array<string, string> $fields */
    public static function mergeJsonFields(string $key, array $fields): void {
        Database::query(
            "INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` =
                JSON_MERGE_PATCH(IF(JSON_VALID(`value`), `value`, '{}'), VALUES(`value`))",
            [$key, json_encode($fields, JSON_THROW_ON_ERROR)],
        );
    }

    public static function advanceDatabaseVersion(string $expected, string $target): bool {
        return Database::query(
            "UPDATE settings SET `value` = ? WHERE `key` = 'database_version' AND BINARY `value` = ?",
            [$target, $expected],
        )->rowCount() === 1;
    }
}
