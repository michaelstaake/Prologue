<?php

declare(strict_types=1);

namespace Causette\Calls;

use Causette\Localization\Locale;

require_once __DIR__ . '/Locale.php';

final class CallHistoryText
{
    public static function encode(array $parameters): string
    {
        return json_encode(['version' => 1] + $parameters, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    }

    public static function localize(string $type, string $text): string
    {
        $event = match ($type) {
            'call_completed' => ['/\A(?<caller>\S+) called (?<callee>\S+) \((?<duration>\d+:\d{2})\)\z/u', ['caller', 'callee', 'duration']],
            'call_group_completed' => ['/\A(?<caller>\S+) started a call \((?<duration>\d+:\d{2})\)\z/u', ['caller', 'duration']],
            'call_declined' => ['/\A(?<name>\S+) declined a call\z/u', ['name']],
            'call_joined' => ['/\A(?<name>\S+) joined call\z/u', ['name']],
            'call_left' => ['/\A(?<name>\S+) left call\z/u', ['name']],
            default => null,
        };
        if ($event === null) {
            return $text;
        }

        [$legacyPattern, $fields] = $event;
        $payload = json_decode($text, true, 4);
        $structured = is_array($payload) && ($payload['version'] ?? null) === 1;
        if (!$structured && !preg_match($legacyPattern, $text, $payload)) {
            return $text;
        }

        $locale = Locale::current();
        $parameters = [];
        foreach ($fields as $field) {
            $value = $payload[$field] ?? null;
            if (!is_string($value)) {
                return $text;
            }
            $unknownActor = $field !== 'duration' && ($value === '' || (!$structured && $value === 'Someone'));
            $parameters[$field] = $unknownActor ? $locale->text('calls.someone') : $value;
        }

        return $locale->text('calls.' . $type, $parameters);
    }
}
