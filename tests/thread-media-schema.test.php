<?php

declare(strict_types=1);

use Causette\Installation\InstallDatabase;
use Causette\Installation\ReactionSchemaUpgrade;

$root = __DIR__ . '/../public_html/';
require_once $root . 'app/install/ReactionSchemaUpgrade.php';

[$tables] = InstallDatabase::schema();
$metadata = require $root . 'version.php';

if (!str_contains($tables['attachments'], 'FOREIGN KEY (thread_reply_id) REFERENCES thread_replies(id) ON DELETE CASCADE')) {
    throw new RuntimeException('Fresh installs must associate reply attachments with their own replies.');
}
if (!str_contains($tables['thread_reply_reactions'] ?? '', 'PRIMARY KEY (reply_id, user_id)')) {
    throw new RuntimeException('A reply reaction must belong to one reply and account.');
}
if (!in_array('1.0.11', $metadata['compatible_database_versions'], true)
    || !in_array($metadata['database_version'], ReactionSchemaUpgrade::TARGETS, true)) {
    throw new RuntimeException('Existing installations must have an authorized update path.');
}
echo "Thread attachment and reaction tables and the update path are registered.\n";
