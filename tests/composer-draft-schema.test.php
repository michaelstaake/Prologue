<?php

declare(strict_types=1);

use Causette\Installation\InstallDatabase;
use Causette\Installation\PrologueImport;
use Causette\Installation\ReactionSchemaUpgrade;

$app = __DIR__ . '/../public_html/';
require_once $app . 'app/install/ReactionSchemaUpgrade.php';
require_once $app . 'app/install/PrologueImport.php';
[$tables] = InstallDatabase::schema();
$metadata = require $app . 'version.php';

if (!isset($tables['chat_drafts'])) {
    throw new RuntimeException('A fresh installation must provision synced drafts.');
}
if (version_compare($metadata['database_version'], '1.0.9', '<')
    || !in_array('1.0.8', $metadata['compatible_database_versions'], true)
    || !in_array($metadata['database_version'], ReactionSchemaUpgrade::TARGETS, true)
) {
    throw new RuntimeException('The authorized updater must migrate existing databases before enabling synced drafts.');
}
$source = new Pdo\Sqlite('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$source->createFunction('DATABASE', static fn(): string => 'fixture', 0);
$source->exec("ATTACH DATABASE ':memory:' AS information_schema;
    CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, ENGINE TEXT, TABLE_COLLATION TEXT);
    CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA TEXT, CHARACTER_SET_NAME TEXT);
    CREATE TABLE settings (`key` TEXT, `value` TEXT);
    INSERT INTO settings VALUES ('database_version', '1.0.1')");
$catalogEntry = $source->prepare("INSERT INTO information_schema.TABLES VALUES ('fixture', ?, 'InnoDB', 'utf8mb4_unicode_ci')");
foreach (array_diff(array_keys($tables), ['api_rate_limits', 'thread_replies', 'thread_followers', 'chat_drafts', 'documents', 'document_folders']) as $table) {
    $catalogEntry->execute([$table]);
}
$sourceValidation = new ReflectionMethod(PrologueImport::class, 'validateSource');
$sourceValidation->invoke(new PrologueImport(sys_get_temp_dir()), $source);
echo "Fresh installs, legacy import validation and the update dispatcher include the synced draft schema.\n";
