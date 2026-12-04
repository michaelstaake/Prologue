<?php

declare(strict_types=1);

namespace Causette\Accounts;

use Causette\Security\AuthChallenge;
use Database;
use PDOException;
use RuntimeException;
use Setting;

require_once __DIR__ . '/AuthChallenge.php';

final class InvitationCodes
{
    public const MAX_RECIPIENTS = 5;
    public const MAX_EMAIL_LENGTH = 254;
    public const MAX_EMAIL_INPUT = 1340;
    public const EMAIL_PATTERN = <<<'PATTERN'
^(?=.{1,64}@)[a-z0-9!#$%&'*+/=?^_`{|}~-]+(?:\.[a-z0-9!#$%&'*+/=?^_`{|}~-]+)*@(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$
PATTERN;

    public static function normalizeCode(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $code = strtolower(trim($value));
        return preg_match('/\A(?:[0-9]{4}-[0-9]{4}|[a-f0-9]{20})\z/', $code) ? $code : null;
    }

    /** @return list<string>|null */
    public static function recipients(mixed $value): ?array
    {
        if (!is_string($value) || strlen($value) > self::MAX_EMAIL_INPUT) {
            return null;
        }

        $recipients = [];
        foreach (explode(',', $value) as $entry) {
            $address = trim($entry, " \t");
            if ($address === '') {
                continue;
            }
            if (strlen($address) > self::MAX_EMAIL_LENGTH || !preg_match(';' . self::EMAIL_PATTERN . ';iD', $address)
                || !filter_var($address, FILTER_VALIDATE_EMAIL)
            ) {
                return null;
            }
            $recipients[strtolower($address)] ??= $address;
            if (count($recipients) > self::MAX_RECIPIENTS) {
                return null;
            }
        }
        return $recipients === [] ? null : array_values($recipients);
    }

    /** @return list<string>|null */
    public static function reserve(object $user, int $count, bool $forEmail = false): ?array
    {
        return AuthChallenge::withAccount($user, static function (object $account) use ($count, $forEmail): array {
            $limit = Setting::inviteCodesPerUser();
            if ($limit > 0) {
                $used = (int)Database::query(
                    'SELECT COUNT(*) FROM invite_codes WHERE creator_id = ?',
                    [$account->id]
                )->fetchColumn();
                if ($used + $count > $limit) {
                    return [];
                }
            }

            $codes = [];
            for ($index = 0; $index < $count; $index++) {
                $codes[] = self::insert((int)$account->id, $forEmail);
            }
            return $codes;
        });
    }

    public static function revoke(int $creatorId, string $code): bool
    {
        return Database::query(
            'DELETE FROM invite_codes WHERE code = ? AND creator_id = ? AND used_by IS NULL AND used_at IS NULL',
            [$code, $creatorId]
        )->rowCount() === 1;
    }

    private static function insert(int $creatorId, bool $forEmail): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = $forEmail ? bin2hex(random_bytes(10)) : sprintf('%04d-%04d', random_int(0, 9999), random_int(0, 9999));
            try {
                Database::query('INSERT INTO invite_codes (code, creator_id) VALUES (?, ?)', [$code, $creatorId]);
                return $code;
            } catch (PDOException $failure) {
                // The unique index also resolves collisions between different inviters.
                if ((int)($failure->errorInfo[1] ?? 0) !== 1062) {
                    throw $failure;
                }
            }
        }
        throw new RuntimeException('Failed to generate a unique invitation code.');
    }
}
