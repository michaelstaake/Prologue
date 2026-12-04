<?php

declare(strict_types=1);

namespace Causette\Storage;

use Attachment;
use Database;
use PDO;
use Setting;
use Throwable;
use User;

require_once __DIR__ . '/AttachmentBudget.php';
require_once __DIR__ . '/DocumentArchive.php';

final class Documents
{
    public const PAGE_SIZE = 40;
    public const FOLDER_NAME_LIMIT = 100;
    public const FOLDER_COLORS = ['default', 'amber', 'teal', 'sky', 'iris', 'violet', 'fuchsia', 'rose'];
    public const DISPLAY_NAME_LIMIT = 255;
    public const EXPIRATION_SECONDS = ['day' => 86400, 'week' => 604800, 'month' => 2592000, 'year' => 31536000];
    public const MAX_UPLOAD_BYTES = 128 * 1024 * 1024;
    public const MAX_DOWNLOAD_BYTES = 256 * 1024 * 1024;
    private const MAX_UPLOAD_FILES = 10;
    private const CLEANUP_BATCH = 100;
    private const FOLDER_LIMIT = 200;
    private const TYPES = [
        'images' => ['jpg', 'png', 'webp'],
        'video' => ['mp4', 'webm', 'mkv'],
        'audio' => ['aac', 'flac', 'm4a', 'mp3', 'ogg', 'wav'],
        'pdf' => ['pdf'],
        'office' => ['doc', 'docx', 'odt', 'xls', 'xlsx'],
        'archives' => ['7z', 'zip'],
    ];
    private const FILE_TONES = [
        'images' => 'sky', 'video' => 'violet', 'audio' => 'fuchsia',
        'pdf' => 'rose', 'office' => 'teal', 'archives' => 'amber',
    ];
    private const LIVE = 'd.deleted_at IS NULL AND (d.expires_at IS NULL OR d.expires_at > UTC_TIMESTAMP())';
    private const GROUP_FILES = "FROM chat_members cm
        JOIN chats c ON c.id = cm.chat_id AND c.type = 'group' AND c.deleted_at IS NULL
        JOIN attachments a ON a.chat_id = c.id AND a.status = 'submitted' AND a.deleted_at IS NULL
        JOIN messages m ON m.id = a.message_id AND m.chat_id = c.id
        LEFT JOIN thread_replies r ON r.id = a.thread_reply_id AND r.root_id = m.id AND r.deleted_at IS NULL
        JOIN users u ON u.id = a.user_id
        WHERE cm.user_id = ? AND (a.expires_at IS NULL OR a.expires_at > UTC_TIMESTAMP())
          AND (a.thread_reply_id IS NULL OR r.id IS NOT NULL)";

    public static function enabled(): bool
    {
        return Setting::get('documents_enabled') === '1';
    }

    public static function verifyContent(): bool
    {
        return Setting::get('documents_verify_content') !== '0';
    }

    public static function updateVerification(int $viewerId, bool $enabled): ?string
    {
        return AttachmentBudget::locked(static function () use ($viewerId, $enabled): ?string {
            if ((self::viewer($viewerId, false)->role ?? null) !== 'admin') {
                return 'documents_delete_forbidden';
            }
            Setting::set('documents_verify_content', $enabled ? '1' : '0');
            return null;
        }, 'documents_busy');
    }

    public static function type(string $input): string
    {
        return isset(self::TYPES[$input]) || $input === 'other' ? $input : '';
    }

    public static function fileTone(string $extension): string
    {
        foreach (self::TYPES as $type => $extensions) {
            if (in_array($extension, $extensions, true)) {
                return self::FILE_TONES[$type];
            }
        }
        return 'default';
    }

    public static function folders(int $viewerId): array
    {
        $viewer = self::viewer($viewerId);
        if ($viewer === null) {
            return [];
        }

        $rows = Database::query('SELECT id, name, owner_id, color FROM document_folders ORDER BY name, id')->fetchAll();
        return array_map(static fn(object $row): array => [
            'id' => (int)$row->id,
            'name' => $row->name,
            'color' => in_array($row->color, self::FOLDER_COLORS, true) ? $row->color : 'default',
            'can_manage' => self::mayOrganize($row, $viewer),
        ], $rows);
    }

    public static function createFolder(int $viewerId, string $name): int|string
    {
        $name = strlen($name) <= 4096 && mb_check_encoding($name, 'UTF-8')
            ? preg_replace('/\A\s+|\s+\z/u', '', $name) : null;
        if ($name === null || $name === '' || mb_strlen($name, 'UTF-8') > self::FOLDER_NAME_LIMIT
            || preg_match('/\p{Cc}/u', $name)) {
            return 'documents_invalid_folder_name';
        }

        return AttachmentBudget::locked(static function () use ($viewerId, $name): int|string {
            if (self::viewer($viewerId) === null) {
                return 'documents_not_found';
            }
            if (Database::query('SELECT 1 FROM document_folders WHERE name = ?', [$name])->fetchColumn() !== false) {
                return 'documents_folder_exists';
            }
            if ((int)Database::query('SELECT COUNT(*) FROM document_folders')->fetchColumn() >= self::FOLDER_LIMIT) {
                return 'documents_folder_limit';
            }
            Database::query('INSERT INTO document_folders (owner_id, name) VALUES (?, ?)', [$viewerId, $name]);
            return (int)Database::getInstance()->lastInsertId();
        }, 'documents_busy');
    }

    public static function deleteFolder(int $viewerId, int $folderId): ?string
    {
        return AttachmentBudget::locked(static function () use ($viewerId, $folderId): ?string {
            $viewer = self::viewer($viewerId);
            $folder = $viewer === null ? false : Database::query(
                'SELECT owner_id FROM document_folders WHERE id = ?', [$folderId],
            )->fetch();
            if (!$folder) {
                return 'documents_folder_not_found';
            }
            if (!self::mayOrganize($folder, $viewer)) {
                return 'documents_folder_delete_forbidden';
            }

            // The foreign key returns all contained documents to the root atomically.
            Database::query('DELETE FROM document_folders WHERE id = ?', [$folderId]);
            return null;
        }, 'documents_busy');
    }

    public static function colorFolder(int $viewerId, int $folderId, string $color): ?string
    {
        if (!in_array($color, self::FOLDER_COLORS, true)) {
            return 'documents_invalid_folder_color';
        }
        return AttachmentBudget::locked(static function () use ($viewerId, $folderId, $color): ?string {
            $viewer = self::viewer($viewerId);
            $folder = $viewer === null ? false : Database::query(
                'SELECT owner_id FROM document_folders WHERE id = ?', [$folderId],
            )->fetch();
            if (!$folder) {
                return 'documents_folder_not_found';
            }
            if (!self::mayOrganize($folder, $viewer)) {
                return 'documents_folder_color_forbidden';
            }

            Database::query('UPDATE document_folders SET color = ? WHERE id = ?', [$color, $folderId]);
            return null;
        }, 'documents_busy');
    }

    public static function move(int $viewerId, string $id, ?int $folderId): ?string
    {
        return self::validId($id) ? self::moveBatch($viewerId, [$id], $folderId) : 'documents_not_found';
    }

    public static function moveBatch(int $viewerId, array $ids, ?int $folderId): ?string
    {
        return self::changeBatch($viewerId, $ids, delete: false, folderId: $folderId);
    }

    public static function sharedFiles(int $viewerId, string $query, string $type, int $page, ?int $folderId = null): array
    {
        $viewer = self::viewer($viewerId);
        if ($viewer === null) {
            return [];
        }

        [$filter, $parameters] = self::filters('d', $query, $type, includeDisplayName: true);
        $folderFilter = $folderId === null ? ' AND d.folder_id IS NULL' : ' AND d.folder_id = ?';
        if ($folderId !== null) {
            $parameters[] = $folderId;
        }
        $rows = Database::query(
            'SELECT d.*, u.username AS owner_name FROM documents d LEFT JOIN users u ON u.id = d.owner_id
             WHERE ' . self::LIVE . $filter . $folderFilter . ' ORDER BY d.created_at DESC, d.id DESC' . self::page($page),
            $parameters,
        )->fetchAll();

        return array_map(static fn(object $row): array => [
            'id' => $row->id,
            'name' => $row->original_name,
            'display_name' => $row->display_name,
            'mime' => self::storedContentType($row),
            'size' => (int)$row->file_size,
            'created_at' => self::iso($row->created_at),
            'expires_at' => self::iso($row->expires_at),
            'owner_name' => $row->owner_name ?? '',
            'can_delete' => self::mayDelete($row, $viewer),
            'can_move' => self::mayOrganize($row, $viewer),
            'download_url' => \base_path('/documents/' . $row->id . '/download'),
            'preview_url' => (int)$row->content_verified === 1
                ? self::previewUrl('/documents/' . $row->id . '/download', $row->file_extension) : null,
        ], $rows);
    }

    public static function rename(int $viewerId, string $id, string $name): ?string
    {
        if (strlen($name) > self::DISPLAY_NAME_LIMIT * 4 || !mb_check_encoding($name, 'UTF-8')
            || preg_match('/\p{Cc}/u', $name)) {
            return 'documents_invalid_display_name';
        }
        $name = preg_replace('/\A\s+|\s+\z/u', '', $name);
        if (mb_strlen($name, 'UTF-8') > self::DISPLAY_NAME_LIMIT) {
            return 'documents_invalid_display_name';
        }

        return AttachmentBudget::locked(static function () use ($viewerId, $id, $name): ?string {
            $viewer = self::viewer($viewerId);
            $row = self::validId($id) && $viewer !== null ? self::liveRecord($id) : null;
            if ($row === null) {
                return 'documents_not_found';
            }
            if (!self::mayOrganize($row, $viewer)) {
                return 'documents_rename_forbidden';
            }

            $displayName = $name === '' || $name === $row->original_name ? null : $name;
            $updated = Database::query(
                'UPDATE documents d SET d.display_name = ? WHERE d.id = ? AND ' . self::LIVE
                    . " AND EXISTS (SELECT 1 FROM users u WHERE u.id = ? AND u.is_banned = 0
                        AND (u.role = 'admin' OR u.id = d.owner_id))",
                [$displayName, $id, $viewerId],
            )->rowCount();
            if ($updated !== 0) {
                return null;
            }
            $currentViewer = self::viewer($viewerId);
            $current = $currentViewer !== null ? self::liveRecord($id) : null;
            if ($current === null) {
                return 'documents_not_found';
            }
            return self::mayOrganize($current, $currentViewer) ? null : 'documents_rename_forbidden';
        }, 'documents_busy');
    }

    public static function groups(int $viewerId, string $query, string $type, int $page, ?int $groupId = null): array
    {
        if (self::viewer($viewerId) === null) {
            return [];
        }
        [$filter, $parameters] = self::filters('a', $query, $type);
        $restriction = '';
        if ($groupId !== null) {
            $restriction = ' AND c.id = ?';
            $parameters[] = $groupId;
        }
        $rows = Database::query(
            'SELECT c.id, c.chat_number, c.title, COUNT(*) AS file_count ' . self::GROUP_FILES
                . $filter . $restriction . ' GROUP BY c.id, c.chat_number, c.title ORDER BY c.title, c.id' . self::page($page),
            [$viewerId, ...$parameters],
        )->fetchAll();

        return array_map(static fn(object $group): array => [
            'id' => (int)$group->id,
            'name' => trim((string)$group->title) ?: User::formatUserNumber($group->chat_number),
            'file_count' => (int)$group->file_count,
            'files' => [],
        ], $rows);
    }

    public static function groupFiles(int $viewerId, int $groupId, string $query, string $type, int $page): array
    {
        if (self::viewer($viewerId) === null) {
            return [];
        }
        [$filter, $parameters] = self::filters('a', $query, $type);
        $rows = Database::query(
            'SELECT a.id, a.original_name, a.file_extension, a.file_size, a.created_at, a.message_id, a.thread_reply_id, u.username, c.chat_number '
                . self::GROUP_FILES . ' AND c.id = ?' . $filter . ' ORDER BY a.id DESC' . self::page($page),
            [$viewerId, $groupId, ...$parameters],
        )->fetchAll();

        return array_map(static fn(object $row): array => [
            'id' => (int)$row->id,
            'name' => $row->original_name,
            'mime' => Attachment::contentType($row->file_extension),
            'size' => (int)$row->file_size,
            'created_at' => self::iso($row->created_at),
            'owner_name' => $row->username,
            'message_id' => (int)$row->message_id,
            'message_url' => \base_path('/c/' . User::formatUserNumber($row->chat_number)
                . ($row->thread_reply_id === null ? '?msg=' . (int)$row->message_id
                    : '?thread=' . (int)$row->message_id . '&reply=' . (int)$row->thread_reply_id)),
            'download_url' => \base_path('/documents/group-attachment/' . (int)$row->id . '/download?download=1'),
            'preview_url' => self::previewUrl('/documents/group-attachment/' . (int)$row->id . '/download', $row->file_extension),
        ], $rows);
    }

    private static function previewUrl(string $path, string $extension): ?string
    {
        return Attachment::supportsDocumentPreview(Attachment::contentType($extension))
            ? \base_path($path . '?preview=1') : null;
    }

    /** Resolve the existing attachment identity after a fresh group-membership check. */
    public static function groupAttachment(int $viewerId, int $id): ?array
    {
        if (self::viewer($viewerId) === null) {
            return null;
        }
        $row = Database::query(
            'SELECT u.user_number, a.file_name, a.file_extension ' . self::GROUP_FILES . ' AND a.id = ?',
            [$viewerId, $id],
        )->fetch();

        return $row ? [
            'user_number' => $row->user_number,
            'filename' => $row->file_name . '.' . $row->file_extension,
        ] : null;
    }

    public static function upload(int $viewerId, array $file, ?int $expiresAfter, bool $allowMemberDelete): ?string
    {
        return self::uploadFiles($viewerId, [$file], $expiresAfter, $allowMemberDelete);
    }

    public static function uploadFileLimit(): int
    {
        // Keep one slot above the advertised batch limit so PHP cannot silently truncate an oversized batch.
        return max(1, min(self::MAX_UPLOAD_FILES, (int)ini_get('max_file_uploads') - 1));
    }

    public static function uploadBatchBytes(): int
    {
        $postLimit = ini_parse_quantity((string)ini_get('post_max_size'));
        // Leave headroom for the form fields and multipart headers within the PHP request limit.
        return $postLimit > 0 ? min(self::MAX_UPLOAD_BYTES, max(0, $postLimit - 65536)) : self::MAX_UPLOAD_BYTES;
    }

    public static function uploadMultipart(int $viewerId, array $file, ?int $expiresAfter, bool $allowMemberDelete): ?string
    {
        if (!is_array($file['error'] ?? null)) {
            return self::upload($viewerId, $file, $expiresAfter, $allowMemberDelete);
        }
        $count = count($file['error']);
        if ($count > self::uploadFileLimit() || (int)ini_get('max_file_uploads') < 2) {
            return 'documents_batch_limit';
        }
        $fields = ['error', 'name', 'size', 'tmp_name'];
        foreach ($fields as $field) {
            $values = $file[$field] ?? null;
            if (!is_array($values) || !array_is_list($values) || count($values) !== $count) {
                return 'documents_invalid_options';
            }
        }
        if ($count === 0) {
            return 'attachment_upload_failed';
        }

        $files = [];
        $remaining = self::uploadBatchBytes();
        for ($index = 0; $index < $count; $index++) {
            $upload = [];
            foreach ($fields as $field) {
                $upload[$field] = $file[$field][$index];
            }
            if (!is_int($upload['error']) || !is_string($upload['name']) || !is_int($upload['size'])
                || $upload['size'] < 0 || !is_string($upload['tmp_name'])) {
                return 'documents_invalid_options';
            }
            if ($count > 1 && $upload['size'] > $remaining) {
                return 'documents_batch_bytes';
            }
            $remaining -= $upload['size'];
            $files[] = $upload;
        }
        return self::uploadFiles($viewerId, $files, $expiresAfter, $allowMemberDelete);
    }

    private static function uploadFiles(int $viewerId, array $files, ?int $expiresAfter, bool $allowMemberDelete): ?string
    {
        if (self::viewer($viewerId) === null) {
            return 'documents_not_found';
        }
        $limit = Attachment::maxFileSizeBytes();
        $verifyContent = self::verifyContent();
        $checks = [];
        foreach ($files as $file) {
            $check = Attachment::inspectUpload($file, $limit, verifyDocumentType: $verifyContent);
            if (isset($check['error'])) {
                return $check['error'];
            }
            $checks[] = $check;
        }

        return AttachmentBudget::locked(static function () use ($viewerId, $checks, $expiresAfter, $allowMemberDelete, $limit): ?string {
            if (self::viewer($viewerId) === null) {
                return 'documents_not_found';
            }
            $available = AttachmentBudget::availableDocumentBytes($viewerId);
            $limit = min($limit, Attachment::maxFileSizeBytes());
            $remaining = count($checks) > 1 ? self::MAX_UPLOAD_BYTES : $limit;
            $verifyContent = self::verifyContent();
            $expiresAt = $expiresAfter === null ? null : gmdate('Y-m-d H:i:s', time() + $expiresAfter);
            $ids = [];
            $published = false;
            try {
                foreach ($checks as $check) {
                    if ($verifyContent && !$check['contentVerified']) {
                        return 'attachment_invalid_type';
                    }
                    if ($available < AttachmentBudget::MINIMUM_CHARGE || (!$check['isImage'] && $check['size'] > $available)) {
                        return 'attachment_quota_exceeded';
                    }
                    $stream = Attachment::openValidatedUpload($check['tmpPath'], $check['mime'], $check['isImage']);
                    if ($stream === false) {
                        return 'attachment_upload_failed';
                    }
                    try {
                        $size = (int)(fstat($stream)['size'] ?? 0);
                        if ($size <= 0 || (!$check['isImage'] && $size !== $check['size'])) {
                            return 'attachment_upload_failed';
                        }
                        if ($size > $limit) {
                            return 'attachment_too_large';
                        }
                        if ($size > $remaining) {
                            return 'documents_batch_bytes';
                        }
                        $charge = max($size, AttachmentBudget::MINIMUM_CHARGE);
                        if ($charge > $available) {
                            return 'attachment_quota_exceeded';
                        }
                        $id = self::stage($stream, $size, $viewerId, $check, $expiresAt, $allowMemberDelete);
                        if ($id === null) {
                            return 'attachment_upload_failed';
                        }
                        $ids[] = $id;
                        $available -= $charge;
                        $remaining -= $size;
                    } finally {
                        fclose($stream);
                    }
                }
                $placeholders = self::placeholders($ids);
                $updated = Database::query(
                    "UPDATE documents SET deleted_at = NULL WHERE id IN ($placeholders)
                        AND EXISTS (SELECT 1 FROM users WHERE id = ? AND is_banned = 0)",
                    [...$ids, $viewerId],
                )->rowCount();
                $published = $updated === count($ids);
                return $published ? null : 'documents_not_found';
            } finally {
                if (!$published) {
                    foreach ($ids as $id) {
                        self::remove($id);
                    }
                }
            }
        }, 'documents_busy');
    }

    private static function stage($stream, int $size, int $viewerId, array $file, ?string $expiresAt, bool $allowMemberDelete): ?string
    {
        $id = bin2hex(random_bytes(16));
        $directory = self::directory(true);
        if ($directory === null) {
            return null;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $id;
        $staged = $path . '.upload';
        if (file_exists($path) || is_link($path) || file_exists($staged) || is_link($staged)) {
            return null;
        }

        // Unpublished reservations are hidden, count towards quota and can be recovered after abrupt termination.
        Database::query(
            'INSERT INTO documents (id, owner_id, original_name, file_extension, file_size, content_verified, allow_member_delete, expires_at, deleted_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
            [$id, $viewerId, $file['originalName'], $file['nameExt'], $size, (int)$file['contentVerified'], (int)$allowMemberDelete, $expiresAt],
        );

        $stored = false;
        try {
            $destination = @fopen($staged, 'xb');
            if ($destination === false) {
                return null;
            }
            try {
                $copied = @chmod($staged, 0600) && rewind($stream)
                    && @stream_copy_to_stream($stream, $destination, $size) === $size
                    && @fflush($destination) && @fsync($destination);
            } finally {
                fclose($destination);
            }
            $stored = $copied && @rename($staged, $path);
            return $stored ? $id : null;
        } finally {
            if (!$stored) {
                self::remove($id);
            }
        }
    }

    /** @return array{stream:resource,name:string,mime:string,size:int}|null */
    public static function download(int $viewerId, string $id): ?array
    {
        if (!self::validId($id) || self::viewer($viewerId) === null) {
            return null;
        }
        $row = self::liveRecord($id);
        $directory = self::directory();
        if (!$row || $directory === null) {
            return null;
        }
        return self::openRecord($row, $directory);
    }

    public static function downloadBatch(int $viewerId, array $ids): DocumentArchive|string
    {
        if (($error = self::selectionError($ids)) !== null) {
            return $error;
        }
        $directory = self::directory();
        if ($directory === null || self::viewer($viewerId) === null) {
            return 'documents_not_found';
        }
        $rows = self::liveRecords($ids);
        if (count($rows) !== count($ids)) {
            return 'documents_not_found';
        }
        $remaining = self::MAX_DOWNLOAD_BYTES;
        foreach ($rows as $row) {
            if ((int)$row->file_size > $remaining) {
                return 'documents_batch_bytes';
            }
            $remaining -= (int)$row->file_size;
        }
        $archive = new DocumentArchive();
        foreach ($ids as $id) {
            $file = self::openRecord($rows[$id], $directory);
            if ($file === null) {
                return 'documents_archive_failed';
            }
            $archive->add($file['stream'], $file['name'], $file['size']);
        }
        return $archive;
    }

    /** @return array{stream:resource,name:string,mime:string,size:int}|null */
    private static function openRecord(object $row, string $directory): ?array
    {
        $path = $directory . DIRECTORY_SEPARATOR . $row->id;
        $entry = @lstat($path);
        if ($entry === false || ($entry['mode'] & 0170000) !== 0100000 || realpath($path) !== $path) {
            return null;
        }

        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            return null;
        }
        $stat = fstat($stream);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['dev'] !== $entry['dev']
            || $stat['ino'] !== $entry['ino'] || $stat['size'] !== (int)$row->file_size) {
            fclose($stream);
            return null;
        }
        return [
            'stream' => $stream,
            'name' => $row->original_name,
            'mime' => self::storedContentType($row),
            'size' => (int)$row->file_size,
        ];
    }

    public static function delete(int $viewerId, string $id): ?string
    {
        return self::validId($id) ? self::deleteBatch($viewerId, [$id]) : 'documents_not_found';
    }

    public static function deleteBatch(int $viewerId, array $ids): ?string
    {
        return self::changeBatch($viewerId, $ids, delete: true);
    }

    private static function changeBatch(int $viewerId, array $ids, bool $delete, ?int $folderId = null): ?string
    {
        if (($error = self::selectionError($ids)) !== null) {
            return $error;
        }
        return AttachmentBudget::locked(static function () use ($viewerId, $ids, $delete, $folderId): ?string {
            $connection = Database::getInstance();
            $connection->beginTransaction();
            try {
                $viewer = self::viewer($viewerId, lock: true);
                $rows = $viewer === null ? [] : self::liveRecords($ids, lock: true);
                if (count($rows) !== count($ids)) {
                    return 'documents_not_found';
                }
                foreach ($rows as $row) {
                    if ($delete ? !self::mayDelete($row, $viewer) : !self::mayOrganize($row, $viewer)) {
                        return $delete ? 'documents_delete_forbidden' : 'documents_move_forbidden';
                    }
                }
                if (!$delete && $folderId !== null
                    && Database::query('SELECT 1 FROM document_folders WHERE id = ?', [$folderId])->fetchColumn() === false) {
                    return 'documents_folder_not_found';
                }

                $where = ' WHERE d.id IN (' . self::placeholders($ids) . ') AND ' . self::LIVE;
                if ($delete) {
                    $updated = Database::query('UPDATE documents d SET d.deleted_at = UTC_TIMESTAMP()' . $where, $ids)->rowCount();
                    if ($updated !== count($ids)) {
                        return 'documents_not_found';
                    }
                } else {
                    Database::query('UPDATE documents d SET d.folder_id = ?' . $where, [$folderId, ...$ids]);
                    // A no-op folder assignment is valid. Recheck liveness instead of counting changed rows.
                    if (count(self::liveRecords($ids, lock: true)) !== count($ids)) {
                        return 'documents_not_found';
                    }
                }
                $connection->commit();
            } finally {
                if ($connection->inTransaction()) {
                    $connection->rollBack();
                }
            }

            if (!$delete) {
                return null;
            }
            $error = null;
            foreach ($ids as $id) {
                if (!self::remove($id)) {
                    $error = 'documents_delete_failed';
                }
            }
            return $error;
        }, 'documents_busy');
    }

    public static function updateSettings(int $viewerId, bool $enabled, bool $purge): ?string
    {
        return AttachmentBudget::locked(static function () use ($viewerId, $enabled, $purge): ?string {
            if ((self::viewer($viewerId, false)->role ?? null) !== 'admin') {
                return 'documents_delete_forbidden';
            }
            if ($purge && $enabled) {
                return 'documents_invalid_options';
            }
            $connection = Database::getInstance();
            $connection->beginTransaction();
            try {
                Setting::set('documents_enabled', $enabled ? '1' : '0');
                if ($purge) {
                    Database::query('UPDATE documents SET deleted_at = UTC_TIMESTAMP() WHERE deleted_at IS NULL');
                }
                $connection->commit();
            } catch (Throwable $failure) {
                $connection->rollBack();
                throw $failure;
            }
            if ($purge) {
                self::cleanBatch();
            }
            return null;
        }, 'documents_busy');
    }

    public static function maintain(): void
    {
        try {
            if ((int)Setting::get('documents_cleanup_after') > time()) {
                return;
            }
            AttachmentBudget::locked(static function (): void {
                if ((int)Setting::get('documents_cleanup_after') <= time()) {
                    Setting::set('documents_cleanup_after', (string)(time() + 60));
                    self::cleanBatch();
                }
            }, null);
        } catch (Throwable) {
            error_log('Could not complete document storage maintenance.');
        }
    }

    private static function cleanBatch(): void
    {
        $rows = Database::query(
            'SELECT id FROM documents WHERE deleted_at IS NOT NULL OR expires_at <= UTC_TIMESTAMP()
             ORDER BY COALESCE(deleted_at, expires_at), id LIMIT ' . self::CLEANUP_BATCH,
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $id) {
            self::remove($id);
        }
    }

    private static function remove(string $id): bool
    {
        $directory = self::directory();
        if ($directory === null || !self::validId($id)) {
            return false;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $id;
        foreach ([$path, $path . '.upload'] as $entry) {
            if ((is_link($entry) || file_exists($entry)) && !@unlink($entry)) {
                return false;
            }
        }
        Database::query('DELETE FROM documents WHERE id = ?', [$id]);
        return true;
    }

    private static function directory(bool $create = false): ?string
    {
        if (!defined('STORAGE_FILESYSTEM_ROOT') || ($root = realpath(STORAGE_FILESYSTEM_ROOT)) === false) {
            return null;
        }
        $directory = $root . DIRECTORY_SEPARATOR . 'documents';
        if (!is_dir($directory) && $create) {
            @mkdir($directory, 0700);
        }
        return !is_link($directory) && realpath($directory) === $directory && is_dir($directory) ? $directory : null;
    }

    private static function viewer(int $id, bool $requireEnabled = true, bool $lock = false): ?object
    {
        if ($requireEnabled && !self::enabled()) {
            return null;
        }
        $viewer = Database::query('SELECT id, role FROM users WHERE id = ? AND is_banned = 0' . ($lock ? ' FOR UPDATE' : ''), [$id])->fetch();
        return $viewer ?: null;
    }

    private static function liveRecord(string $id): ?object
    {
        $row = Database::query('SELECT d.* FROM documents d WHERE d.id = ? AND ' . self::LIVE, [$id])->fetch();
        return $row ?: null;
    }

    private static function liveRecords(array $ids, bool $lock = false): array
    {
        $placeholders = self::placeholders($ids);
        $records = Database::query(
            "SELECT d.* FROM documents d WHERE d.id IN ($placeholders) AND " . self::LIVE . ($lock ? ' FOR UPDATE' : ''),
            $ids,
        )->fetchAll();
        return array_column($records, null, 'id');
    }

    private static function selectionError(array $ids): ?string
    {
        if (count($ids) > self::PAGE_SIZE) {
            return 'documents_batch_limit';
        }
        if (!array_is_list($ids) || $ids === []) {
            return 'documents_invalid_options';
        }
        foreach ($ids as $id) {
            if (!is_string($id) || !self::validId($id)) {
                return 'documents_invalid_options';
            }
        }
        return count(array_unique($ids)) === count($ids) ? null : 'documents_invalid_options';
    }

    private static function placeholders(array $ids): string
    {
        return implode(', ', array_fill(0, count($ids), '?'));
    }

    private static function storedContentType(object $row): string
    {
        return (int)$row->content_verified === 1 ? Attachment::contentType($row->file_extension) : 'application/octet-stream';
    }

    private static function mayDelete(object $row, object $viewer): bool
    {
        return self::mayOrganize($row, $viewer) || (int)$row->allow_member_delete === 1;
    }

    private static function mayOrganize(object $row, object $viewer): bool
    {
        return $viewer->role === 'admin' || (int)$row->owner_id === (int)$viewer->id;
    }

    private static function validId(string $id): bool
    {
        return preg_match('/\A[0-9a-f]{32}\z/', $id) === 1;
    }

    private static function iso(?string $date): ?string
    {
        return $date === null ? null : str_replace(' ', 'T', $date) . 'Z';
    }

    private static function page(int $page): string
    {
        $offset = (min(10000, max(1, $page)) - 1) * self::PAGE_SIZE;
        return ' LIMIT ' . (self::PAGE_SIZE + 1) . ' OFFSET ' . $offset;
    }

    private static function filters(string $columnPrefix, string $query, string $type, bool $includeDisplayName = false): array
    {
        $sql = '';
        $parameters = [];
        if ($query !== '') {
            $filenameMatch = "$columnPrefix.original_name LIKE ? ESCAPE '!'";
            $needle = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $parameters[] = $needle;
            if ($includeDisplayName) {
                $filenameMatch .= " OR $columnPrefix.display_name LIKE ? ESCAPE '!'";
                $parameters[] = $needle;
            }
            $sql .= " AND ($filenameMatch)";
        }
        if (self::type($type) !== '') {
            $extensions = $type === 'other' ? array_merge(...array_values(self::TYPES)) : self::TYPES[$type];
            $operation = $type === 'other' ? 'NOT IN' : 'IN';
            $placeholders = implode(', ', array_fill(0, count($extensions), '?'));
            $sql .= " AND $columnPrefix.file_extension $operation ($placeholders)";
            array_push($parameters, ...$extensions);
        }
        return [$sql, $parameters];
    }
}
