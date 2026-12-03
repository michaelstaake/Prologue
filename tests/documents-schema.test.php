<?php

declare(strict_types=1);

use Causette\Installation\InstallDatabase;
use Causette\Installation\ReactionSchemaUpgrade;

$root = __DIR__ . '/../public_html/';
require_once $root . 'app/install/ReactionSchemaUpgrade.php';

[$tables] = InstallDatabase::schema();
$metadata = require $root . 'version.php';
if (!isset($tables['documents'])) {
    throw new RuntimeException('Fresh installations need the independent documents table.');
}
if (!in_array('1.0.9', $metadata['compatible_database_versions'], true)
    || !in_array($metadata['database_version'], ReactionSchemaUpgrade::TARGETS, true)
    || version_compare($metadata['database_version'], '1.0.9', '<=')
) {
    throw new RuntimeException('Dev.5 databases need an authorized, versioned upgrade path.');
}
if (!isset($tables['document_folders'])
    || !str_contains($tables['documents'], 'REFERENCES document_folders(id) ON DELETE SET NULL')) {
    throw new RuntimeException('Fresh installations need shared folders that preserve files on folder deletion.');
}
if (!in_array('1.0.10', $metadata['compatible_database_versions'], true)
    || version_compare($metadata['database_version'], '1.0.10', '<=')
) {
    throw new RuntimeException('Existing Documents libraries need an authorized, versioned folder upgrade path.');
}
if (!str_contains($tables['document_folders'], "color VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'default'")
    || !in_array('1.0.12', $metadata['compatible_database_versions'], true)
    || version_compare($metadata['database_version'], '1.0.12', '<=')
) {
    throw new RuntimeException('Folder colors need a default and a versioned upgrade path for existing folders.');
}
echo "Documents, folder, and folder color install and upgrade targets are registered.\n";
