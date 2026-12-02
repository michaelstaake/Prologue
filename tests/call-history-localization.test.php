<?php

declare(strict_types=1);

require_once __DIR__ . '/../public_html/app/core/ChatResponse.php';
require_once __DIR__ . '/../public_html/app/core/Locale.php';

use Causette\Http\ChatResponse;
use Causette\Localization\Locale;

class Controller {}

final class Chat
{
    public static function isGroupType(string $type): bool
    {
        return $type === 'group';
    }
}

final class Database
{
    public static ?array $history = null;

    public static function query(string $sql, array $parameters = []): object
    {
        if (str_starts_with($sql, 'INSERT INTO chat_system_events')) {
            self::$history = $parameters;
        }
        return new class {
            public function fetch(): object
            {
                return (object) [
                    'chat_id' => 60,
                    'chat_type' => 'group',
                    'started_by' => 30,
                    'starter_username' => 'alice',
                    'participant_total' => 2,
                    'started_at' => '2026-11-30 20:10:00',
                    'ended_at' => '2026-11-30 20:11:02',
                ];
            }

            public function fetchColumn(): int
            {
                return 1;
            }
        };
    }
}

require_once __DIR__ . '/../public_html/app/controllers/CallController.php';

Locale::initializeForAccount('fr', 'en');

$messages = ChatResponse::messages([
    (object) ['is_system_event' => true, 'event_type' => 'call_completed', 'content' => 'Alice called Bob (12:04)'],
    (object) ['is_system_event' => true, 'event_type' => 'call_joined', 'content' => 'Bob joined call'],
    (object) ['is_system_event' => true, 'event_type' => 'call_left', 'content' => 'Bob left call'],
    (object) ['is_system_event' => true, 'event_type' => 'call_declined', 'content' => 'Alice declined a call'],
    (object) ['id' => 2, 'content' => 'Bob left call'],
    (object) ['is_system_event' => true, 'event_type' => 'call_joined', 'content' => 'Archived call label'],
]);
$expected = [
    'Alice a appelé Bob (12:04)',
    'Bob a rejoint l’appel',
    'Bob a quitté l’appel',
    'Alice a refusé l’appel',
    'Bob left call',
    'Archived call label',
];
if (array_column($messages, 'content') !== $expected) {
    throw new RuntimeException('Call history should translate generated event text while preserving ordinary messages and unknown history.');
}

$record = new ReflectionMethod(CallController::class, 'appendCallHistoryMessage');
$record->invoke(new CallController(), 5);
if (Database::$history === null || Database::$history[0] !== 60) {
    throw new RuntimeException('A completed group call must be recorded as a system event so each viewer can translate it.');
}
[, $type, $content] = Database::$history;
if (json_decode($content, true) !== ['version' => 1, 'caller' => 'alice', 'duration' => '1:02']) {
    throw new RuntimeException('Completed calls must store parameters independently of the interface language.');
}
$row = (object) ['is_system_event' => true, 'event_type' => $type, 'content' => $content];
foreach (['fr' => 'alice a lancé un appel (1:02)', 'en' => 'alice started a call (1:02)'] as $language => $label) {
    Locale::initializeForAccount($language, 'en');
    if (ChatResponse::messages([$row])[0]->content !== $label) {
        throw new RuntimeException("A completed group call must be readable in $language.");
    }
}

echo "Call history localization checks passed.\n";
