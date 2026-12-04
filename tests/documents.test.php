<?php

declare(strict_types=1);

use Causette\Installation\InstallDatabase;
use Causette\Installation\ReactionSchemaUpgrade;
use Causette\Storage\AttachmentBudget;
use Causette\Storage\Documents;

$portable = getenv('CAUSETTE_DOCUMENTS_FIXTURE') === 'portable';
if (!$portable && (getenv('CAUSETTE_RECOVERY_FIXTURE') !== '1' || !is_readable('/run/mysqld/mysqld.sock'))) {
    throw new LogicException('Run with a dedicated database fixture.');
}

const DB_USER = 'causette_fixture';
const DB_PASS = 'fixture-only-database-password';
define('DB_HOST', $portable ? '127.0.0.1;port=33106' : 'localhost');
define('DB_NAME', $portable ? 'causette_documents_fixture' : 'causette_recovery_fixture');

$app = __DIR__ . '/../public_html/app/';
foreach (['core/Database.php', 'core/Model.php', 'models/Setting.php', 'models/Attachment.php',
    'models/User.php', 'install/ReactionSchemaUpgrade.php'] as $file) {
    require_once $app . $file;
}

function base_path(string $path): string
{
    return '/mounted' . $path;
}

function expectDocuments(bool $expected, string $message): void
{
    if (!$expected) {
        throw new RuntimeException($message);
    }
}

$db = Database::getInstance();
expectDocuments($db->query('SHOW TABLES')->fetchAll() === [], 'Use a fresh dedicated database.');
[$tables] = InstallDatabase::schema();
foreach ($tables as $name => $sql) {
    if (!in_array($name, ['documents', 'document_folders'], true)) {
        $db->exec($sql);
    }
}

Setting::set('database_version', '1.0.9');
$version = (require $app . '../version.php')['database_version'];
$db->exec('CREATE TABLE documents (id CHAR(32) PRIMARY KEY) ENGINE=InnoDB');
try {
    ReactionSchemaUpgrade::apply('1.0.9', $version);
    throw new LogicException('An incompatible Documents table must stop the upgrade.');
} catch (RuntimeException $error) {
    expectDocuments($error->getMessage() === 'The documents table is incomplete.', 'Reject an incompatible existing schema.');
}
expectDocuments(Setting::get('database_version') === '1.0.9', 'An incomplete upgrade must not advance the marker.');
$db->exec('DROP TABLE documents');
expectDocuments(ReactionSchemaUpgrade::apply('1.0.9', $version), 'The protected updater must provision Documents and folders for dev.5.');
$db->exec('DROP TABLE documents');
$db->exec('DROP TABLE document_folders');
$db->exec("CREATE TABLE documents (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    owner_id INT NULL,
    original_name VARCHAR(255) NOT NULL,
    file_extension VARCHAR(8) NOT NULL,
    file_size BIGINT UNSIGNED NOT NULL,
    allow_member_delete TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at TIMESTAMP NULL DEFAULT NULL,
    deleted_at TIMESTAMP NULL DEFAULT NULL,
    CONSTRAINT fk_documents_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL,
    KEY idx_documents_cleanup (deleted_at, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$legacyId = str_repeat('0', 32);
Database::query("INSERT INTO documents (id, original_name, file_extension, file_size) VALUES (?, 'Retained file.pdf', 'pdf', 11)", [$legacyId]);
Setting::set('database_version', '1.0.10');
$db->exec('CREATE TABLE document_folders (id INT PRIMARY KEY) ENGINE=InnoDB');
try {
    ReactionSchemaUpgrade::apply('1.0.10', $version);
    throw new LogicException('An incompatible document folders table must stop the upgrade.');
} catch (RuntimeException $error) {
    expectDocuments($error->getMessage() === 'The document folders table is incomplete.', 'Reject an incompatible folder schema.');
}
expectDocuments(Setting::get('database_version') === '1.0.10', 'An incompatible folder schema must not advance the marker.');
$db->exec('DROP TABLE document_folders');
$db->exec($tables['document_folders']);
expectDocuments(ReactionSchemaUpgrade::apply('1.0.10', $version), 'The protected updater must provision folders for existing Documents libraries.');
expectDocuments(Setting::get('database_version') === $version, 'The schema marker must advance.');
    $retained = Database::query('SELECT original_name, display_name, file_size, folder_id, content_verified FROM documents WHERE id = ?', [$legacyId])->fetch();
expectDocuments($retained->original_name === 'Retained file.pdf' && (int)$retained->file_size === 11 && $retained->folder_id === null
    && $retained->display_name === null && (int)$retained->content_verified === 1, 'Existing files must keep their metadata and validation status and stay unnamed at the root.');
$db->exec("INSERT INTO document_folders (name) VALUES ('Fixture folder')");
$folderId = (int)$db->lastInsertId();
Database::query('UPDATE documents SET folder_id = ? WHERE id = ?', [$folderId, $legacyId]);
Setting::set('database_version', '1.0.10');
expectDocuments(ReactionSchemaUpgrade::apply('1.0.10', $version), 'The folder migration must resume after committed DDL.');
expectDocuments((int)Database::query('SELECT folder_id FROM documents WHERE id = ?', [$legacyId])->fetchColumn() === $folderId,
    'A resumed migration must keep existing folder assignments.');
Database::query('DELETE FROM document_folders WHERE id = ?', [$folderId]);
expectDocuments(Database::query('SELECT folder_id FROM documents WHERE id = ?', [$legacyId])->fetchColumn() === null,
    'Removing a folder must preserve its files and return them to the root.');
Database::query('DELETE FROM documents WHERE id = ?', [$legacyId]);
echo "Documents schema checks passed for direct and resumed upgrades, data preservation, and folder deletion.\n";
require_once $app . 'core/Documents.php';

$storage = sys_get_temp_dir() . '/causette-documents-' . bin2hex(random_bytes(6));
define('STORAGE_FILESYSTEM_ROOT', $storage);
expectDocuments(mkdir($storage, 0700) && mkdir($storage . '/documents', 0700), 'Could not create fixture storage.');

try {
    expectDocuments(!Documents::enabled(), 'The Documents feature defaults to disabled.');
    $db->exec("INSERT INTO users (id, username, email, password, user_number, role, is_banned) VALUES
        (1, 'owner', 'owner@example.test', 'fixture', '1111111111111111', 'user', 0),
        (2, 'other', 'other@example.test', 'fixture', '2222222222222222', 'user', 0),
        (3, 'admin', 'admin@example.test', 'fixture', '3333333333333333', 'admin', 0),
        (4, 'banned', 'banned@example.test', 'fixture', '4444444444444444', 'user', 1)");
    $db->exec("INSERT INTO chats (id, chat_number, type, title, created_by, non_member_visibility) VALUES
        (1, '1111111111111112', 'group', 'Visible group', 1, 'public'),
        (2, '2222222222222223', 'group', 'Empty group', 1, 'none'),
        (3, '3333333333333334', 'personal', NULL, 1, 'none')");
    $db->exec("INSERT INTO chat_members (chat_id, user_id) VALUES (1, 1), (2, 1), (3, 1)");
    $db->exec("INSERT INTO messages (id, chat_id, user_id, content) VALUES (1, 1, 1, 'group'), (2, 3, 1, 'private')");
    $db->exec("INSERT INTO attachments (chat_id, user_id, message_id, original_name, file_name, file_extension, mime_type,
        file_size, status, expires_at) VALUES
        (1, 1, 1, 'group.pdf', '1111111111111113', 'pdf', 'application/pdf', 200, 'submitted', NULL),
        (1, 1, NULL, 'pending.pdf', '1111111111111114', 'pdf', 'application/pdf', 200, 'pending', NULL),
        (1, 1, 1, 'expired.pdf', '1111111111111115', 'pdf', 'application/pdf', 200, 'submitted', UTC_TIMESTAMP() - INTERVAL 1 HOUR),
        (3, 1, 2, 'private.pdf', '3333333333333335', 'pdf', 'application/pdf', 200, 'submitted', NULL)");

    $protected = str_repeat('a', 32);
    $shared = str_repeat('b', 32);
    $expired = str_repeat('c', 32);
    foreach ([$protected, $shared, $expired] as $idx => $id) {
        file_put_contents($storage . '/documents/' . $id, 'bytes');
        Database::query('INSERT INTO documents (id, owner_id, original_name, file_extension, file_size, allow_member_delete, expires_at)
            VALUES (?, 1, ?, ?, 5, ?, ?)', [$id, "fixture{$idx}.pdf", 'pdf', $idx === 1 ? 1 : 0,
            $idx === 2 ? '2001-01-01 00:00:00' : null]);
    }

    expectDocuments(Documents::download(1, $protected) === null, 'Disabled access must also deny direct downloads.');
    expectDocuments(Documents::updateSettings(2, true, false) === 'documents_delete_forbidden', 'Members cannot enable the module.');
    expectDocuments(Documents::updateSettings(3, true, false) === null && Documents::enabled(), 'An admin can enable Documents.');
    expectDocuments(Documents::verifyContent(), 'New libraries verify extension and MIME agreement by default.');
    expectDocuments(Documents::updateVerification(2, false) === 'documents_delete_forbidden'
        && Documents::verifyContent(), 'Only administrators can change file type verification.');
    expectDocuments(Documents::updateVerification(3, false) === null && !Documents::verifyContent(),
        'An administrator can disable file type verification.');
    expectDocuments(Documents::updateVerification(3, true) === null && Documents::verifyContent(),
        'An administrator can restore file type verification.');
    $mine = Documents::sharedFiles(1, '', '', 1);
    expectDocuments(count($mine) === 2 && $mine[0]['can_delete'] && $mine[1]['can_delete'], 'Owners can only see live documents and can delete them.');
    expectDocuments($mine[0]['preview_url'] === $mine[0]['download_url'] . '?preview=1',
        'Shared PDFs expose an opt-in preview on their protected download route.');
    $theirs = array_column(Documents::sharedFiles(2, '', '', 1), 'can_delete', 'id');
    expectDocuments($theirs === [$shared => true, $protected => false], 'The peer permission must be computed per file.');
    expectDocuments(Documents::rename(2, $shared, 'Peer tries to rename') === 'documents_rename_forbidden',
        'Other members may delete this document but cannot rename it.');
    expectDocuments(Documents::rename(4, $protected, 'Banned account') === 'documents_not_found', 'A banned account cannot rename.');
    expectDocuments(Documents::rename(1, $expired, 'Expired document') === 'documents_not_found', 'An expired document cannot be renamed.');
    expectDocuments(Documents::rename(1, $protected, "Bad\0label") === 'documents_invalid_display_name'
        && Documents::rename(1, $protected, str_repeat('é', 256)) === 'documents_invalid_display_name', 'Invalid text is refused.');
    expectDocuments(Documents::rename(1, $protected, '  Review 50%_complete  ') === null, 'The owner can apply a display name.');
    $renamed = Documents::sharedFiles(2, '%_complete', 'pdf', 1);
    expectDocuments(count($renamed) === 1 && $renamed[0]['id'] === $protected && $renamed[0]['display_name'] === 'Review 50%_complete',
        'A display name is trimmed, searchable, and shown to other members.');
    expectDocuments(Documents::sharedFiles(2, 'fixture0.pdf', 'pdf', 1)[0]['id'] === $protected,
        'The original filename remains searchable.');
    $download = Documents::download(2, $protected);
    expectDocuments($download !== null && $download['name'] === 'fixture0.pdf', 'Download retains the original filename.');
    fclose($download['stream']);
    expectDocuments(Documents::rename(3, $protected, '') === null && Documents::sharedFiles(2, 'Review', '', 1) === [],
        'An administrator can clear the custom name.');
    expectDocuments(Documents::download(4, $protected) === null, 'A banned account cannot download a shared file.');
    expectDocuments(Documents::delete(2, $protected) === 'documents_delete_forbidden', 'A peer cannot delete a protected file.');
    expectDocuments(Documents::delete(2, $shared) === null && !is_file($storage . '/documents/' . $shared), 'A peer can delete an opted-in file.');
    $download = Documents::download(2, $protected);
    expectDocuments(is_array($download) && stream_get_contents($download['stream']) === 'bytes', 'Members can download a live file.');
    fclose($download['stream']);
    expectDocuments(Documents::download(1, $expired) === null, 'Expired documents are inaccessible by direct URL.');

    $folder = Documents::createFolder(1, '  Project notes  ');
    expectDocuments(is_int($folder) && Documents::folders(1) === [
        ['id' => $folder, 'name' => 'Project notes', 'color' => 'default', 'can_manage' => true],
    ], 'Members can create folders at the library root.');
    $anotherFolder = Documents::createFolder(2, 'Archive');
    expectDocuments(is_int($anotherFolder) && Documents::folders(2) === [
        ['id' => $anotherFolder, 'name' => 'Archive', 'color' => 'default', 'can_manage' => true],
        ['id' => $folder, 'name' => 'Project notes', 'color' => 'default', 'can_manage' => false],
    ], 'Folders are shared and only their creator or an administrator can delete them.');
    expectDocuments(Documents::colorFolder(2, $folder, 'rose') === 'documents_folder_color_forbidden'
        && Documents::colorFolder(4, $folder, 'rose') === 'documents_folder_not_found'
        && Documents::colorFolder(1, $folder, 'url(bad)') === 'documents_invalid_folder_color',
        'Folder colors reject other members, banned viewers and unsupported values.');
    expectDocuments(Documents::colorFolder(1, $folder, 'violet') === null
        && Documents::colorFolder(1, $folder, 'violet') === null
        && Documents::folders(2)[1]['color'] === 'violet', 'The creator can save a color visible to other members.');
    expectDocuments(Documents::colorFolder(3, $folder, 'default') === null
        && Documents::folders(2)[1]['color'] === 'default', 'An administrator can restore the default.');
    expectDocuments(Documents::createFolder(2, 'project notes') === 'documents_folder_exists'
        && Documents::createFolder(2, '   ') === 'documents_invalid_folder_name'
        && Documents::createFolder(2, str_repeat('é', 101)) === 'documents_invalid_folder_name',
        'Reject duplicate, empty and oversized names.');
    expectDocuments(Documents::folders(4) === []
        && Documents::createFolder(4, 'Denied') === 'documents_not_found', 'Banned users cannot access folders.');
    expectDocuments(Documents::sharedFiles(2, '', '', 1)[0]['can_move'] === false
        && Documents::move(2, $protected, $folder) === 'documents_move_forbidden'
        && Documents::deleteFolder(2, $folder) === 'documents_folder_delete_forbidden',
        'A peer can browse shared files and folders but cannot rearrange protected items.');
    expectDocuments(Documents::move(1, $expired, $folder) === 'documents_not_found'
        && Documents::move(1, $protected, 1000000) === 'documents_folder_not_found',
        'Only live files and existing destinations can be used.');
    expectDocuments(Documents::move(1, $protected, $folder) === null
        && Documents::sharedFiles(2, '', '', 1) === []
        && array_column(Documents::sharedFiles(2, 'fixture0', 'pdf', 1, $folder), 'id') === [$protected],
        'Moving a document removes it from the root and preserves shared visibility and filtering.');
    expectDocuments(Documents::move(3, $protected, $anotherFolder) === null
        && Documents::sharedFiles(2, '', '', 1, $folder) === []
        && array_column(Documents::sharedFiles(2, '', '', 1, $anotherFolder), 'id') === [$protected],
        'An administrator can move a file directly between folders.');
    expectDocuments(Documents::move(1, $protected, null) === null
        && array_column(Documents::sharedFiles(2, '', '', 1), 'id') === [$protected],
        'A document can be explicitly moved to the root.');
    expectDocuments(Documents::move(1, $protected, $anotherFolder) === null
        && Documents::deleteFolder(2, $anotherFolder) === null
        && Documents::deleteFolder(3, $folder) === null
        && Documents::folders(2) === []
        && array_column(Documents::sharedFiles(2, '', '', 1), 'id') === [$protected]
        && is_file($storage . '/documents/' . $protected),
        'Removing a folder returns its files to the root and preserves their stored bytes.');

    $groups = Documents::groups(1, '', '', 1);
    expectDocuments(count($groups) === 1 && $groups[0]['id'] === 1 && $groups[0]['file_count'] === 1,
        'Only groups with visible submitted attachments have folders.');
    $files = Documents::groupFiles(1, 1, 'group', 'pdf', 1);
    expectDocuments(count($files) === 1 && str_ends_with($files[0]['download_url'], '?download=1'), 'Group file links preserve authorized downloading.');
    expectDocuments($files[0]['preview_url'] === str_replace('?download=1', '?preview=1', $files[0]['download_url']),
        'Group PDFs preview through the membership-sensitive Documents route.');
    expectDocuments(Documents::groupFiles(2, 1, '', '', 1) === [], 'Public non-member readers do not get a Documents folder.');
    expectDocuments(Documents::groupFiles(3, 1, '', '', 1) === [], 'Administrator role does not grant group file access.');
    expectDocuments(Documents::groupAttachment(1, $files[0]['id']) !== null, 'Current members may resolve a group download.');
    $db->exec('DELETE FROM chat_members WHERE chat_id = 1 AND user_id = 1');
    expectDocuments(Documents::groupFiles(1, 1, '', '', 1) === []
        && Documents::groupAttachment(1, $files[0]['id']) === null, 'Removing membership revokes inventory and group downloads.');

    Setting::set('attachments_site_quota_bytes', '28672');
    expectDocuments(AttachmentBudget::availableBytes(1, 0) === 4096,
        'Shared documents and conversation attachments consume the same site budget.');
    expectDocuments(Documents::updateSettings(3, false, false) === null && !Documents::enabled()
        && is_file($storage . '/documents/' . $protected), 'Disable with retain leaves shared files intact.');
    expectDocuments(Documents::updateSettings(3, true, false) === null
        && count(Documents::sharedFiles(1, '', '', 1)) === 1, 'Retained documents become available again.');
    expectDocuments(Documents::updateSettings(3, false, true) === null
        && !is_file($storage . '/documents/' . $protected) && !is_file($storage . '/documents/' . $expired),
        'Administrative purge removes regular and expired workspace documents.');
    expectDocuments((int)$db->query('SELECT COUNT(*) FROM attachments')->fetchColumn() === 4,
        'Document purge must leave every conversation attachment record intact.');

    expectDocuments(Documents::updateSettings(3, true, false) === null, 'An admin can enable an empty library.');
    for ($i = 1; $i <= Documents::PAGE_SIZE + 2; $i++) {
        $id = str_pad(dechex($i), 32, '0', STR_PAD_LEFT);
        Database::query('INSERT INTO documents (id, owner_id, original_name, file_extension, file_size)
            VALUES (?, 1, ?, ?, 5)', [$id, "page_{$i}.pdf", 'pdf']);
    }
    $first = Documents::sharedFiles(1, 'page_', 'pdf', 1);
    $second = Documents::sharedFiles(1, 'page_', 'pdf', 2);
    expectDocuments(count($first) === Documents::PAGE_SIZE + 1 && count($second) === 2
        && $first[Documents::PAGE_SIZE]['id'] === $second[0]['id'], 'A bounded lookahead leads to all items on the next page.');
    expectDocuments(Documents::sharedFiles(1, 'page%', 'pdf', 1) === [], 'Search treats percent as a literal character.');
    expectDocuments(Documents::sharedFiles(1, 'page_', 'images', 1) === [], 'The type filter is applied before pagination.');
    $obstructed = $storage . '/documents/' . $first[0]['id'];
    expectDocuments(mkdir($obstructed), 'Could not create an I/O failure fixture.');
    try {
        expectDocuments(Documents::delete(3, $first[0]['id']) === 'documents_delete_failed',
            'An administrator can tombstone a protected document even if the physical deletion fails.');
        expectDocuments(!in_array($first[0]['id'], array_column(Documents::sharedFiles(1, '', '', 1), 'id'), true),
            'A failed unlink must not restore visibility.');
    } finally {
        rmdir($obstructed);
    }
    Documents::maintain();
    expectDocuments(Database::query('SELECT 1 FROM documents WHERE id = ?', [$first[0]['id']])->fetchColumn() === false,
        'Maintenance retries pending physical deletion.');
    foreach (['mkv' => 'video/matroska', 'webm' => 'video/webm'] as $extension => $mime) {
        $id = bin2hex(random_bytes(16));
        Database::query('INSERT INTO documents (id, owner_id, original_name, file_extension, file_size)
            VALUES (?, 1, ?, ?, 5)', [$id, 'clip.' . $extension, $extension]);
        $clip = Documents::sharedFiles(1, 'clip.' . $extension, 'video', 1);
        expectDocuments(count($clip) === 1 && $clip[0]['mime'] === $mime
            && str_ends_with($clip[0]['preview_url'] ?? '', '?preview=1'),
            'Both MKV and WebM appear in the video filter with a protected preview.');
    }

    $batchFolder = Documents::createFolder(1, 'Batch folder');
    expectDocuments(is_int($batchFolder), 'Create a destination for the batch.');
    $eligible = str_repeat('a', 31) . '1';
    $restricted = str_repeat('a', 31) . '2';
    $payloads = [$eligible => 'First PDF bytes', $restricted => 'Second PDF bytes'];
    foreach ($payloads as $id => $bytes) {
        $owner = $id === $eligible ? 2 : 1;
        $name = $id === $eligible ? 'Résumé.pdf' : 'résumé.pdf';
        Database::query('INSERT INTO documents (id, owner_id, original_name, file_extension, file_size, allow_member_delete)
            VALUES (?, ?, ?, ?, ?, ?)', [$id, $owner, $name, 'pdf', strlen($bytes), (int)($id === $eligible)]);
        file_put_contents($storage . '/documents/' . $id, $bytes);
    }
    $batch = array_keys($payloads);
    expectDocuments(is_callable([Documents::class, 'moveBatch'])
        && Documents::moveBatch(2, $batch, $batchFolder) === 'documents_move_forbidden',
        'The batch move rejects a selection containing an item owned by someone else.');
    expectDocuments(Database::query('SELECT folder_id FROM documents WHERE id = ?', [$eligible])->fetchColumn() === null,
        'Rejecting a batch move leaves its authorized items at their prior location.');
    expectDocuments(Documents::moveBatch(3, $batch, 1000000) === 'documents_folder_not_found'
        && Documents::moveBatch(3, $batch, $batchFolder) === null
        && count(Documents::sharedFiles(2, '', '', 1, $batchFolder)) === 2
        && Documents::moveBatch(3, $batch, $batchFolder) === null,
        'An admin can move the selection to an existing folder and safely retry.');

    expectDocuments(Documents::downloadBatch(4, $batch) === 'documents_not_found'
        && Documents::downloadBatch(2, [$eligible, str_repeat('f', 32)]) === 'documents_not_found',
        'Bans and unavailable items prevent opening the full archive.');
    expectDocuments(Documents::downloadBatch(2, [$eligible, $eligible]) === 'documents_invalid_options',
        'Repeat IDs are rejected before creating an archive.');
    expectDocuments(Documents::downloadBatch(2, array_fill(0, Documents::PAGE_SIZE + 1, $eligible)) === 'documents_batch_limit',
        'An oversized selection is rejected before resolving IDs.');
    Database::query('UPDATE documents SET file_size = ? WHERE id = ?', [Documents::MAX_DOWNLOAD_BYTES, $restricted]);
    expectDocuments(Documents::downloadBatch(2, $batch) === 'documents_batch_bytes',
        'The combined byte limit is checked before any file is opened.');
    Database::query('UPDATE documents SET file_size = ? WHERE id = ?', [strlen($payloads[$restricted]), $restricted]);
    $restrictedPath = $storage . '/documents/' . $restricted;
    rename($restrictedPath, $restrictedPath . '.fixture');
    try {
        expectDocuments(Documents::downloadBatch(2, $batch) === 'documents_archive_failed',
            'A missing physical file prevents streaming any part of the archive.');
    } finally {
        rename($restrictedPath . '.fixture', $restrictedPath);
    }
    $archive = Documents::downloadBatch(2, $batch);
    expectDocuments(!is_string($archive), 'An ordinary member can download the whole shared selection.');
    $zip = implode('', iterator_to_array($archive->chunks(), false));
    expectDocuments(strlen($zip) === $archive->size() && str_ends_with($zip, "\0\0"),
        'Archive content and declared length match.');
    $end = unpack('Vsignature/vdisk/vdirectoryDisk/vdiskEntries/ventries/VdirectorySize/VdirectoryOffset/vcommentSize', substr($zip, -22));
    expectDocuments($end['signature'] === 0x06054b50 && $end['entries'] === 2,
        'The ZIP central directory describes two entries.');
    $offset = $end['directoryOffset'];
    $names = [];
    foreach ($payloads as $bytes) {
        $entry = unpack('Vsignature/vmadeBy/vneeded/vflags/vmethod/vtime/vdate/Vcrc/Vstored/Voriginal/vname', substr($zip, $offset, 30));
        $name = substr($zip, $offset + 46, $entry['name']);
        $localOffset = unpack('V', substr($zip, $offset + 42, 4))[1];
        expectDocuments($entry['signature'] === 0x02014b50 && $entry['crc'] === crc32($bytes)
            && $entry['stored'] === strlen($bytes) && substr($zip, $localOffset + 30 + $entry['name'], $entry['stored']) === $bytes,
            'Each central directory entry points to the original document bytes.');
        $names[] = $name;
        $offset += 46 + $entry['name'];
    }
    expectDocuments($names === ['Résumé.pdf', 'résumé (2).pdf'], 'Unicode names and case-insensitive collisions are preserved safely.');
    unset($archive);

    expectDocuments(Documents::deleteBatch(2, $batch) === 'documents_delete_forbidden'
        && is_file($storage . '/documents/' . $eligible)
        && is_file($storage . '/documents/' . $restricted),
        'Delete preflights every item before removing any files.');
    Database::query('UPDATE documents SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE id = ?', [$restricted]);
    expectDocuments(Documents::deleteBatch(3, $batch) === 'documents_not_found'
        && Documents::downloadBatch(3, $batch) === 'documents_not_found'
        && is_file($storage . '/documents/' . $eligible), 'An expired selection cannot produce a partial deletion or archive.');
    Database::query('UPDATE documents SET expires_at = NULL WHERE id = ?', [$restricted]);
    expectDocuments(Documents::deleteBatch(3, $batch) === null
        && Documents::sharedFiles(2, '', '', 1, $batchFolder) === []
        && !file_exists($storage . '/documents/' . $eligible)
        && !file_exists($storage . '/documents/' . $restricted),
        'An admin can remove the selected records and private bytes.');
} finally {
    foreach (glob($storage . '/documents/*') ?: [] as $path) {
        unlink($path);
    }
    rmdir($storage . '/documents');
    rmdir($storage);
}

echo "Documents access, group membership, retention and purge passed.\n";
