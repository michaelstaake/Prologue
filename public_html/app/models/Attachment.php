<?php
require_once __DIR__ . '/../core/AttachmentBudget.php';

use Causette\Storage\AttachmentBudget;

class Attachment extends Model {
    // Allowed MIME types per file extension (finfo detection)
    private const EXT_ALLOWED_MIMES = [
        'png'  => ['image/png'],
        'jpg'  => ['image/jpeg'],
        'webp' => ['image/webp'],
        'mp4'  => ['video/mp4', 'video/quicktime'],
        'webm' => ['video/webm'],
        'mkv'  => ['video/matroska', 'video/x-matroska'],
        'pdf'  => ['application/pdf'],
        'odt'  => ['application/vnd.oasis.opendocument.text', 'application/zip'],
        'doc'  => ['application/msword', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls'  => ['application/vnd.ms-excel'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'zip'  => ['application/zip', 'application/x-zip-compressed'],
        '7z'   => ['application/x-7z-compressed'],
    ];

    // Display category per extension
    private const EXT_CATEGORY = [
        'png' => 'image', 'jpg' => 'image', 'webp' => 'image',
        'mp4' => 'video', 'webm' => 'video', 'mkv' => 'video',
    ];

    private const DEFAULT_EXPIRY_HOURS = '24,720';

    private const DELETE_REASONS = ['manual', 'expired', 'message_deleted'];

    public static function contentType(string $extension): string {
        return self::EXT_ALLOWED_MIMES[$extension][0] ?? 'application/octet-stream';
    }

    public static function supportsDocumentPreview(string $mime): bool {
        return in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm', 'video/matroska'], true);
    }

    public static function extensionCategory(string $ext): string {
        return self::EXT_CATEGORY[$ext] ?? 'file';
    }

    public static function normalizeExpirySeconds($raw): int {
        $seconds = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 31536000]]);
        return $seconds && in_array($seconds, self::expiryOptions(), true) ? $seconds : 0;
    }

    public static function parseExpiryHours(mixed $input): ?array {
        if (!is_string($input) || strlen($input) > 96) return null;
        $parts = explode(',', $input);
        if (count($parts) > 12) return null;
        $hours = [];
        foreach ($parts as $part) {
            $value = filter_var(trim($part), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 8760]]);
            if ($value === false) return null;
            $hours[] = $value;
        }
        sort($hours, SORT_NUMERIC);
        return array_values(array_unique($hours));
    }

    public static function expiryHoursSetting(): string {
        return (string)(Setting::get('attachments_expiry_hours') ?? self::DEFAULT_EXPIRY_HOURS);
    }

    public static function expiryOptions(): array {
        if (Setting::get('attachments_expiry_enabled') === '0') return [];
        $hours = self::parseExpiryHours(self::expiryHoursSetting()) ?? self::parseExpiryHours(self::DEFAULT_EXPIRY_HOURS);
        return array_map(static fn(int $value): int => $value * 3600, $hours);
    }

    public static function acceptedExtensions(): array {
        $raw = strtolower((string)(Setting::get('attachments_accepted_file_types') ?? 'png,jpg'));
        $parts = array_filter(array_map('trim', explode(',', $raw)));
        $knownExtensions = self::supportedExtensions();
        $allowed = [];

        foreach ($parts as $part) {
            if ($part === 'jpeg') $part = 'jpg';
            if (in_array($part, $knownExtensions, true)) {
                $allowed[$part] = true;
            }
        }

        // Only fall back to defaults when the setting has never been saved (null = no DB row).
        // An empty string means the admin explicitly disabled all types.
        if (count($allowed) === 0 && Setting::get('attachments_accepted_file_types') === null) {
            $allowed = ['png' => true, 'jpg' => true];
        }

        return array_keys($allowed);
    }

    public static function supportedExtensions(): array {
        return array_keys(self::EXT_ALLOWED_MIMES);
    }

    public static function acceptedMimeTypes(): array {
        $mimes = [];
        foreach (self::acceptedExtensions() as $ext) {
            foreach ((self::EXT_ALLOWED_MIMES[$ext] ?? []) as $mime) {
                $mimes[$mime] = true;
            }
        }
        return array_keys($mimes);
    }

    private static function parsePhpBytes(string $val): int {
        $val = trim($val);
        $unit = strtolower(substr($val, -1));
        $num = (int)$val;
        switch ($unit) {
            case 'g': return $num * 1024 * 1024 * 1024;
            case 'm': return $num * 1024 * 1024;
            case 'k': return $num * 1024;
            default:  return $num;
        }
    }

    public static function maxFileSizeBytes(): int {
        $hardCap = 512 * 1024 * 1024;

        $uploadMax = self::parsePhpBytes((string)ini_get('upload_max_filesize'));
        $postMax = self::parsePhpBytes((string)ini_get('post_max_size'));

        $phpLimit = $hardCap;
        if ($uploadMax > 0) {
            $phpLimit = min($phpLimit, $uploadMax);
        }
        if ($postMax > 0) {
            $phpLimit = min($phpLimit, $postMax);
        }

        $raw = (string)(Setting::get('attachments_maximum_file_size_mb') ?? '');
        $sizeMb = (int)preg_replace('/\D+/', '', $raw);
        if ($sizeMb > 0) {
            return min($sizeMb * 1024 * 1024, $phpLimit);
        }

        return $phpLimit;
    }

    public static function listPendingForChatUser(int $chatId, int $userId, ?int $threadRootId = null): array {
        $rootFilter = $threadRootId === null ? 'a.message_id IS NULL' : 'a.message_id = ?';
        $parameters = $threadRootId === null ? [$chatId, $userId] : [$chatId, $userId, $threadRootId];
        try {
            $rows = Database::query(
                "SELECT a.id, a.original_name, a.file_name, a.file_extension, a.mime_type, a.file_size, a.width, a.height, a.created_at, a.expires_at, u.user_number
                 FROM attachments a
                 JOIN users u ON u.id = a.user_id
                 WHERE chat_id = ? AND user_id = ? AND status = 'pending' AND $rootFilter
                 ORDER BY created_at ASC",
                $parameters
            )->fetchAll();
        } catch (Throwable $e) {
            return [];
        }

        foreach ($rows as $row) {
            $row->url = self::publicUrl((string)$row->user_number, (string)$row->file_name, (string)$row->file_extension);
            $row->expiry_seconds = self::inferExpirySeconds($row->expires_at ?? null);
        }

        return $rows;
    }

    /** Validate a native multipart upload using the shared attachment policy. */
    public static function inspectUpload(
        array $file, int $maxFileSize, ?callable $logFailure = null, ?bool $verifyDocumentType = null
    ): array {
        $logFailure ??= static function (): void {};
        $errorCode = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errorCode !== UPLOAD_ERR_OK) {
            if ($errorCode === UPLOAD_ERR_INI_SIZE || $errorCode === UPLOAD_ERR_FORM_SIZE) {
                return ['error' => 'attachment_too_large'];
            }
            $logFailure('attachment_upload_failed', 'php_upload_error:' . $errorCode);
            return ['error' => 'attachment_upload_failed'];
        }

        $tmpPath = $file['tmp_name'] ?? '';
        if (!is_string($tmpPath) || $tmpPath === '' || !is_uploaded_file($tmpPath)) {
            $logFailure('attachment_upload_failed', 'invalid_tmp_file');
            return ['error' => 'attachment_upload_failed'];
        }

        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxFileSize) {
            $logFailure('attachment_too_large', 'size_check');
            return ['error' => 'attachment_too_large'];
        }

        $name = $file['name'] ?? '';
        if (is_string($name) && preg_match('/\.(?:php[a-z0-9_-]*|phar|pht(?:m|ml)?)(?=[.\s;:]|$)/i', $name)) {
            $logFailure('attachment_invalid_type', 'php_filename');
            return ['error' => 'attachment_invalid_type'];
        }
        $originalName = is_string($name) ? self::normalizeOriginalName($name) : null;
        if ($originalName === null) {
            $logFailure('attachment_invalid_type', 'missing_or_invalid_extension');
            return ['error' => 'attachment_invalid_type'];
        }

        // Determine extension from filename and normalize
        $nameExt = strtolower((string)pathinfo($originalName, PATHINFO_EXTENSION));
        if ($nameExt === 'jpeg') $nameExt = 'jpg';

        // Check extension is in the accepted list (from admin settings)
        if (!in_array($nameExt, self::acceptedExtensions(), true)) {
            $logFailure('attachment_invalid_type', 'extension_not_accepted:' . $nameExt);
            return ['error' => 'attachment_invalid_type'];
        }

        // Detect MIME type via finfo (reads file magic bytes, not extension)
        $fi = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
        $mime = $fi ? strtolower((string)finfo_file($fi, $tmpPath)) : '';

        if ($mime === '') {
            $logFailure('attachment_upload_failed', 'finfo_unavailable');
            return ['error' => 'attachment_upload_failed'];
        }
        // The Documents compatibility setting cannot permit recognized PHP content.
        if (str_contains($mime, 'php') || $mime === 'application/x-phar') {
            $logFailure('attachment_invalid_type', 'php_content');
            return ['error' => 'attachment_invalid_type'];
        }

        $allowedMimes = self::EXT_ALLOWED_MIMES[$nameExt] ?? [];
        if ($verifyDocumentType !== null) {
            // Generic containers and binary data do not establish the claimed document format.
            $allowedMimes = match ($nameExt) {
                'doc', 'docx', 'odt', 'mp4' => [$allowedMimes[0]],
                default => $allowedMimes,
            };
        }
        $contentVerified = in_array($mime, $allowedMimes, true);
        if (!$contentVerified && $verifyDocumentType !== false) {
            $logFailure('attachment_invalid_type', 'mime_not_allowed_for_ext:' . $mime . '_ext:' . $nameExt);
            return ['error' => 'attachment_invalid_type'];
        }

        $isImage = $contentVerified && self::extensionCategory($nameExt) === 'image';
        $width = null;
        $height = null;
        if ($isImage) {
            $imageInfo = @getimagesize($tmpPath);
            if ($imageInfo === false) {
                $logFailure('attachment_invalid_type', 'getimagesize_failed');
                return ['error' => 'attachment_invalid_type'];
            }

            [$width, $height] = $imageInfo;
            if (!AttachmentBudget::allowsImage($width, $height, $size)) {
                $logFailure('attachment_image_too_large', 'decode_budget');
                return ['error' => 'attachment_image_too_large'];
            }
        }

        return compact('tmpPath', 'size', 'originalName', 'nameExt', 'mime', 'isImage', 'width', 'height', 'contentVerified');
    }

    /** @return resource|false */
    public static function openValidatedUpload(string $tmpPath, string $mime, bool $isImage) {
        $stream = $isImage ? fopen('php://memory', 'w+b') : @fopen($tmpPath, 'rb');
        if (is_resource($stream) && $isImage && !self::writeSanitizedImage($tmpPath, $mime, $stream)) {
            fclose($stream);
            return false;
        }
        return $stream;
    }

    public static function createPendingFromUpload(
        int $chatId, $user, array $file, int $expirySeconds = 0, ?callable $authorize = null, ?int $threadRootId = null
    ): array {
        $expirySeconds = self::normalizeExpirySeconds($expirySeconds);
        $expiresAt = self::expiryTimestampFromSeconds($expirySeconds);
        $attachmentLogging = Setting::get('attachment_logging') === '1';
        $logFailure = function(string $reason, string $step) use ($attachmentLogging, $chatId, $user, $file): void {
            if (!$attachmentLogging) return;
            ErrorHandler::logToDirectory('attachment.log', 'upload_failed', [
                'step' => $step,
                'reason' => $reason,
                'chat_id' => $chatId,
                'user_id' => (int)($user->id ?? 0),
                'original_name' => $file['name'] ?? '',
                'size' => $file['size'] ?? 0,
            ]);
        };

        $maxFileSize = self::maxFileSizeBytes();
        $upload = self::inspectUpload($file, $maxFileSize, $logFailure);
        if (isset($upload['error'])) {
            return $upload;
        }
        ['tmpPath' => $tmpPath, 'size' => $size, 'originalName' => $originalName, 'nameExt' => $nameExt,
            'mime' => $mime, 'isImage' => $isImage, 'width' => $width, 'height' => $height] = $upload;

        $userId = (int)$user->id;
        $userNumber = preg_replace('/\D+/', '', (string)$user->user_number);
        if (!preg_match('/^\d{16}$/', $userNumber)) {
            $logFailure('attachment_upload_failed', 'invalid_user_number');
            return ['error' => 'attachment_upload_failed'];
        }

        $fileHash = hash_file('sha256', $tmpPath) ?: null;
        $busy = ['error' => 'attachment_upload_busy'];
        try {
            $result = AttachmentBudget::locked(static function () use (
                $chatId, $userId, $userNumber, $tmpPath, $size, $originalName, $nameExt,
                $mime, $isImage, $width, $height, $fileHash, $expiresAt, $expirySeconds, $maxFileSize,
                $attachmentLogging, $authorize, $threadRootId
            ): array {
                if ($authorize !== null && ($denial = $authorize()) !== null) {
                    return $denial;
                }
                $available = AttachmentBudget::availableBytes($userId, $chatId);
                $dedup = self::findStoredDuplicate($fileHash, $nameExt);
                // Re-encoding can change the size. Check the stored bytes before committing.
                $incomingSize = $dedup === null ? $size : (int)$dedup->file_size;
                if ($available < AttachmentBudget::MINIMUM_CHARGE
                    || ((!$isImage || $dedup !== null) && $incomingSize > $available)
                ) {
                    return ['error' => 'attachment_quota_exceeded'];
                }
                if ($incomingSize > $maxFileSize) {
                    return ['error' => 'attachment_too_large'];
                }

                $fileBase = self::generateUniqueFileBaseForUser($userId);
                if ($fileBase === null) {
                    return ['error' => 'attachment_upload_failed'];
                }

                $storedSize = $incomingSize;
                $input = null;
                $staged = null;
                $id = null;
                $published = false;
                try {
                    if ($dedup === null) {
                        $input = self::openValidatedUpload($tmpPath, $mime, $isImage);
                        if ($input === false) {
                            return ['error' => 'attachment_upload_failed'];
                        }
                        $storedSize = (int)(fstat($input)['size'] ?? 0);
                        if ($storedSize <= 0 || (!$isImage && $storedSize !== $size)) {
                            return ['error' => 'attachment_upload_failed'];
                        }
                        if ($storedSize > $maxFileSize) {
                            return ['error' => 'attachment_too_large'];
                        }
                        if ($storedSize > $available) {
                            return ['error' => 'attachment_quota_exceeded'];
                        }
                        rewind($input);

                        $dir = self::directoryForUserNumber($userNumber);
                        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                            return ['error' => 'attachment_upload_failed'];
                        }
                        $path = $dir . '/' . $fileBase . '.' . $nameExt;
                        $staged = $path . '.upload';
                        if (!self::isPathWithinAttachmentsRoot($path) || file_exists($path) || is_link($path)
                            || file_exists($staged) || is_link($staged)
                        ) {
                            return ['error' => 'attachment_upload_failed'];
                        }
                    }

                    // Reserve the actual size before placing bytes in attachment storage.
                    Database::query(
                        "INSERT INTO attachments (chat_id, user_id, message_id, original_name, file_name, file_extension, mime_type,
                         file_size, width, height, file_hash, dedup_source_id, status, expires_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)",
                        [$chatId, $userId, $threadRootId, $originalName, $fileBase, $nameExt, $mime, $storedSize,
                            $width, $height, $fileHash, $dedup === null ? null : (int)$dedup->id, $expiresAt]
                    );
                    $id = (int)Database::getInstance()->lastInsertId();
                    if ($staged !== null && !self::publishUpload($input, $storedSize, $staged, $path)) {
                        return ['error' => 'attachment_upload_failed'];
                    }
                    $published = true;
                } finally {
                    if (is_resource($input)) {
                        fclose($input);
                    }
                    if (!$published && $id !== null && $staged !== null) {
                        if (self::safeUnlinkPath($staged)) {
                            Database::query('DELETE FROM attachments WHERE id = ? AND status = ?', [$id, 'pending']);
                        } else {
                            error_log('Could not remove a staged attachment file. Its quota remains reserved.');
                        }
                    }
                }

                if ($attachmentLogging) {
                    ErrorHandler::logToDirectory('attachment.log', 'upload_success', [
                        'chat_id' => $chatId, 'user_id' => $userId, 'original_name' => $originalName,
                        'file_name' => $fileBase . '.' . $nameExt, 'size' => $storedSize,
                        'width' => $width, 'height' => $height, 'dedup' => $dedup !== null,
                    ]);
                }

                return [
                    'success' => true,
                    'attachment' => [
                        'id' => $id,
                        'original_name' => $originalName,
                        'file_name' => $fileBase,
                        'file_extension' => $nameExt,
                        'mime_type' => $mime,
                        'file_size' => $storedSize,
                        'width' => $width,
                        'height' => $height,
                        'expires_at' => $expiresAt,
                        'expiry_seconds' => $expirySeconds,
                        'url' => self::publicUrl($userNumber, $fileBase, $nameExt),
                    ]
                ];
            }, $busy);
            if (isset($result['error'])) {
                $logFailure($result['error'], 'store_attachment');
            }
            return $result;
        } catch (PDOException) {
            $logFailure('attachment_upload_failed', 'database_write');
            return ['error' => 'attachment_upload_failed'];
        }
    }

    private static function findStoredDuplicate(?string $hash, string $ext): ?object {
        if ($hash === null) {
            return null;
        }

        $duplicate = Database::query(
            "SELECT a.id, a.file_size, a.file_name, u.user_number
             FROM attachments a JOIN users u ON u.id = a.user_id
             WHERE a.file_hash = ? AND a.file_extension = ? AND a.dedup_source_id IS NULL
               AND a.deleted_at IS NULL
               AND (a.status = 'pending' OR a.expires_at IS NULL OR a.expires_at > NOW())
             LIMIT 1",
            [$hash, $ext]
        )->fetch();
        if (!$duplicate) {
            return null;
        }

        $path = self::buildAttachmentPath((string)$duplicate->user_number, (string)$duplicate->file_name, $ext);
        return self::isPathWithinAttachmentsRoot($path) && !is_link($path) && is_file($path) ? $duplicate : null;
    }

    /** @param resource $input */
    private static function publishUpload($input, int $size, string $staged, string $path): bool {
        $output = @fopen($staged, 'xb');
        if ($output === false) {
            return false;
        }
        try {
            $complete = @stream_copy_to_stream($input, $output, $size) === $size
                && @fflush($output) && (fstat($output)['size'] ?? null) === $size;
        } finally {
            fclose($output);
        }
        if (!$complete || !self::safeRenameWithinAttachmentsRoot($staged, $path)) {
            return false;
        }
        self::safeChmodPath($path, 0644);
        return true;
    }

    public static function updatePendingExpiryForUser(int $attachmentId, int $userId, int $expirySeconds): bool {
        if ($attachmentId <= 0 || $userId <= 0) {
            return false;
        }

        $expirySeconds = self::normalizeExpirySeconds($expirySeconds);
        $expiresAt = self::expiryTimestampFromSeconds($expirySeconds);

        $statement = Database::query(
            "UPDATE attachments
             SET expires_at = ?
             WHERE id = ? AND user_id = ? AND status = 'pending'",
            [$expiresAt, $attachmentId, $userId]
        );

        if ($statement->rowCount() > 0) {
            return true;
        }

        return (bool)Database::query(
            "SELECT 1 FROM attachments WHERE id = ? AND user_id = ? AND status = 'pending' LIMIT 1",
            [$attachmentId, $userId]
        )->fetch();
    }

    public static function deletePendingByIdForUser(int $attachmentId, int $userId): ?bool {
        return AttachmentBudget::locked(static fn() => self::deletePendingUnderLock($attachmentId, $userId), null);
    }

    private static function deletePendingUnderLock(int $attachmentId, int $userId): bool {
        $attachment = Database::query(
            "SELECT a.id, a.file_name, a.file_extension, a.dedup_source_id, u.user_number
             FROM attachments a
             JOIN users u ON u.id = a.user_id
             WHERE a.id = ? AND a.user_id = ? AND a.status = 'pending'
             LIMIT 1",
            [$attachmentId, $userId]
        )->fetch();

        if (!$attachment) {
            return false;
        }

        if ($attachment->dedup_source_id === null) {
            // This attachment owns a physical file; release it (promoting a referencing attachment if needed)
            $released = self::releaseOwnedFile(
                (string)$attachment->user_number,
                (string)$attachment->file_name,
                (string)$attachment->file_extension,
                $attachmentId
            );
            if (!$released) {
                return false;
            }
        }
        // Dedup references have no physical file of their own — nothing to delete from disk

        Database::query("DELETE FROM attachments WHERE id = ? AND user_id = ? AND status = 'pending'", [$attachmentId, $userId]);
        return true;
    }

    public static function markPendingSubmitted(int $chatId, int $userId, int $messageId, array $attachmentIds, ?int $threadReplyId = null): bool {
        if (count($attachmentIds) === 0) {
            return true;
        }

        return AttachmentBudget::locked(static fn() => self::submitPendingUnderLock(
            $chatId, $userId, $messageId, $attachmentIds, $threadReplyId
        ), false);
    }

    private static function submitPendingUnderLock(
        int $chatId, int $userId, int $messageId, array $attachmentIds, ?int $threadReplyId
    ): bool {
        $safeIds = [];
        foreach ($attachmentIds as $id) {
            $number = (int)$id;
            if ($number > 0) {
                $safeIds[$number] = true;
            }
        }

        if (count($safeIds) === 0) {
            return false;
        }

        $placeholders = implode(',', array_fill(0, count($safeIds), '?'));
        $conversation = $threadReplyId === null ? 'message_id IS NULL' : 'message_id = ?';
        $params = $threadReplyId === null ? [$chatId, $userId] : [$chatId, $userId, $messageId];
        $params = array_merge($params, array_keys($safeIds));
        $files = Database::query(
            "SELECT COALESCE(source.file_name, pending.file_name) AS file_name,
                    COALESCE(source.file_extension, pending.file_extension) AS file_extension, owner.user_number
             FROM attachments pending
             LEFT JOIN attachments source ON source.id = pending.dedup_source_id
             JOIN users owner ON owner.id = COALESCE(source.user_id, pending.user_id)
             WHERE pending.chat_id = ? AND pending.user_id = ? AND pending.status = 'pending'
                AND pending.$conversation AND pending.id IN ($placeholders)",
            $params
        )->fetchAll();
        if (count($files) !== count($safeIds)) {
            return false;
        }
        foreach ($files as $file) {
            $path = self::buildAttachmentPath((string)$file->user_number, (string)$file->file_name, (string)$file->file_extension);
            if (!self::isPathWithinAttachmentsRoot($path) || is_link($path) || !is_file($path)) {
                return false;
            }
        }

        $changed = Database::query(
            "UPDATE attachments
             SET status = 'submitted', message_id = ?, thread_reply_id = ?, submitted_at = NOW()
             WHERE chat_id = ? AND user_id = ? AND status = 'pending' AND $conversation AND id IN ($placeholders)",
            array_merge([$messageId, $threadReplyId], $params)
        );
        return $changed->rowCount() === count($safeIds);
    }

    public static function attachSubmittedToMessages(array &$messages): void {
        self::attachSubmitted($messages, false);
    }

    public static function attachSubmittedToThreadReplies(array &$replies): void {
        self::attachSubmitted($replies, true);
    }

    private static function attachSubmitted(array &$messages, bool $threadReplies): void {
        if (count($messages) === 0) {
            return;
        }

        $messageIds = [];
        foreach ($messages as $message) {
            $message->attachments = [];
            $id = (int)($message->id ?? 0);
            if ($id > 0) {
                $messageIds[$id] = true;
            }
        }

        if (count($messageIds) === 0) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($messageIds), '?'));
        $targetColumn = $threadReplies ? 'thread_reply_id' : 'message_id';
        $threadJoin = $threadReplies
            ? 'JOIN thread_replies r ON r.id = a.thread_reply_id AND r.root_id = a.message_id AND r.deleted_at IS NULL
               JOIN messages m ON m.id = r.root_id AND m.chat_id = a.chat_id'
            : '';
        $rootFilter = $threadReplies ? '' : ' AND a.thread_reply_id IS NULL';
        try {
            $rows = Database::query(
                "SELECT a.id, a.user_id, a.message_id, a.$targetColumn AS target_id, a.original_name, a.file_name, a.file_extension, a.mime_type, a.file_size, a.width, a.height,
                        a.expires_at, a.deleted_at, a.delete_reason, u.user_number
                 FROM attachments a
                 JOIN users u ON u.id = a.user_id
                 $threadJoin
                 WHERE a.status = 'submitted' AND a.$targetColumn IN ($placeholders)$rootFilter
                 ORDER BY a.id ASC",
                array_keys($messageIds)
            )->fetchAll();
        } catch (Throwable $e) {
            return;
        }

        $byMessage = [];
        foreach ($rows as $row) {
            $isExpired = self::isExpiredTimestamp($row->expires_at ?? null);
            $isDeleted = !empty($row->deleted_at) || $isExpired;
            $row->is_deleted = $isDeleted;
            if ($isDeleted) {
                $reason = strtolower(trim((string)($row->delete_reason ?? '')));
                if (!in_array($reason, self::DELETE_REASONS, true)) {
                    $reason = $isExpired ? 'expired' : 'manual';
                }
                $row->delete_reason = $reason;
                $row->url = '';
            } else {
                $row->delete_reason = null;
                $row->url = self::publicUrl((string)$row->user_number, (string)$row->file_name, (string)$row->file_extension);
            }
            $byMessage[(int)$row->target_id][] = $row;
            unset($row->target_id);
        }

        foreach ($messages as $message) {
            $message->attachments = $byMessage[(int)$message->id] ?? [];
        }
    }

    public static function cleanupExpiredForChat(int $chatId): int {
        if ($chatId <= 0) {
            return 0;
        }

        try {
            $rows = Database::query(
                "SELECT id
                 FROM attachments
                 WHERE chat_id = ?
                   AND status = 'submitted'
                   AND deleted_at IS NULL
                   AND expires_at IS NOT NULL
                   AND expires_at <= NOW()
                 ORDER BY expires_at ASC",
                [$chatId]
            )->fetchAll();
        } catch (Throwable $e) {
            return 0;
        }

        $deletedCount = 0;
        foreach ($rows as $row) {
            if (self::deleteSubmittedById((int)$row->id, 'expired')) {
                $deletedCount++;
            }
        }

        return $deletedCount;
    }

    public static function deleteSubmittedById(int $attachmentId, string $reason = 'manual'): bool {
        return AttachmentBudget::locked(static fn() => self::deleteSubmittedUnderLock($attachmentId, $reason), false);
    }

    public static function expireThreadReplyAttachments(int $replyId): void {
        Database::query(
            "UPDATE attachments SET expires_at = NOW()
             WHERE thread_reply_id = ? AND status = 'submitted' AND deleted_at IS NULL",
            [$replyId]
        );
    }

    public static function cleanupDeletedThreadReply(int $replyId): void {
        $ids = Database::query(
            "SELECT a.id FROM attachments a JOIN thread_replies r ON r.id = a.thread_reply_id
             WHERE r.id = ? AND r.deleted_at IS NOT NULL AND a.deleted_at IS NULL",
            [$replyId]
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            self::deleteSubmittedById((int)$id, 'message_deleted');
        }
    }

    /**
     * Release rows that the account deletion would cascade. The caller holds the
     * attachment lock for this batch and through the subsequent database commit.
     */
    public static function releaseForAccountDeletion(int $accountId, bool $retainMessages): bool {
        $target = $retainMessages
            ? "a.user_id = ? AND (a.status = 'pending' OR a.message_id IS NULL)"
            : "(a.user_id = ? OR m.user_id = ? OR r.user_id = ? OR (c.type = 'group' AND c.created_by = ?))";
        $parameters = $retainMessages ? [$accountId] : array_fill(0, 4, $accountId);
        $rows = Database::query(
            "SELECT a.id, a.user_id, a.status FROM attachments a
             JOIN chats c ON c.id = a.chat_id
             LEFT JOIN messages m ON m.id = a.message_id
             LEFT JOIN thread_replies r ON r.id = a.thread_reply_id
             WHERE a.deleted_at IS NULL AND ($target) ORDER BY a.id LIMIT 101",
            $parameters
        )->fetchAll();
        foreach (array_slice($rows, 0, 100) as $row) {
            $id = (int)$row->id;
            $released = $row->status === 'pending'
                ? self::deletePendingUnderLock($id, (int)$row->user_id)
                : self::deleteSubmittedUnderLock($id, 'message_deleted');
            if (!$released) {
                return false;
            }
        }
        return count($rows) <= 100;
    }

    private static function deleteSubmittedUnderLock(int $attachmentId, string $reason): bool {
        if ($attachmentId <= 0) {
            return false;
        }

        $reason = self::normalizeDeleteReason($reason);
        $row = Database::query(
            "SELECT a.id, a.status, a.file_name, a.file_extension, a.dedup_source_id, a.deleted_at, u.user_number
             FROM attachments a
             JOIN users u ON u.id = a.user_id
             WHERE a.id = ?
             LIMIT 1",
            [$attachmentId]
        )->fetch();

        if (!$row || strtolower((string)$row->status) !== 'submitted') {
            return false;
        }

        if (!empty($row->deleted_at)) {
            return true;
        }

        if ($row->dedup_source_id === null) {
            $released = self::releaseOwnedFile(
                (string)$row->user_number,
                (string)$row->file_name,
                (string)$row->file_extension,
                $attachmentId
            );
            if (!$released) {
                return false;
            }
        }

        Database::query(
            "UPDATE attachments
             SET deleted_at = NOW(), delete_reason = ?
             WHERE id = ? AND status = 'submitted' AND deleted_at IS NULL",
            [$reason, $attachmentId]
        );

        return true;
    }

    public static function deleteSubmittedForMessage(int $messageId): bool {
        return AttachmentBudget::locked(static function () use ($messageId): bool {
            if (!self::releaseMessageFiles($messageId)) {
                return false;
            }
            Database::query('DELETE FROM messages WHERE id = ?', [$messageId]);
            return true;
        }, false);
    }

    private static function releaseMessageFiles(int $messageId): bool {
        if ($messageId <= 0) {
            return false;
        }

        try {
            $rows = Database::query(
                "SELECT a.id, a.file_name, a.file_extension, a.dedup_source_id, a.deleted_at, u.user_number
                 FROM attachments a
                 JOIN users u ON u.id = a.user_id
                 WHERE a.message_id = ?",
                [$messageId]
            )->fetchAll();
        } catch (Throwable $e) {
            return false;
        }

        if (count($rows) === 0) {
            return true;
        }

        $deletingIds = [];
        foreach ($rows as $row) {
            $deletingIds[] = (int)$row->id;
        }

        foreach ($rows as $row) {
            if ($row->dedup_source_id !== null || !empty($row->deleted_at)) {
                continue;
            }

            $userNumber = preg_replace('/\D+/', '', (string)($row->user_number ?? ''));
            if (!preg_match('/^\d{16}$/', $userNumber)) {
                continue;
            }

            $released = self::releaseOwnedFile(
                $userNumber,
                (string)$row->file_name,
                (string)$row->file_extension,
                (int)$row->id,
                $deletingIds
            );

            if (!$released) {
                return false;
            }
        }

        return true;
    }

    public static function cleanupPendingForUser($user): void {
        try {
            AttachmentBudget::locked(static fn() => self::cleanupPendingUnderLock($user), null);
        } catch (PDOException) {
            error_log('Could not clean up pending attachments.');
        }
    }

    private static function cleanupPendingUnderLock($user): void {
        $userId = (int)($user->id ?? 0);
        $userNumber = preg_replace('/\D+/', '', (string)($user->user_number ?? ''));
        if ($userId <= 0 || !preg_match('/^\d{16}$/', $userNumber)) {
            return;
        }

        try {
            $pending = Database::query(
                "SELECT id, file_name, file_extension, dedup_source_id FROM attachments WHERE user_id = ? AND status = 'pending'",
                [$userId]
            )->fetchAll();
        } catch (Throwable $e) {
            return;
        }

        $deletingIds = [];
        foreach ($pending as $row) {
            $deletingIds[] = (int)$row->id;
        }

        $failedOwnerIds = [];
        foreach ($pending as $row) {
            if ($row->dedup_source_id !== null) {
                continue; // No physical file owned by this attachment
            }

            $released = self::releaseOwnedFile(
                $userNumber,
                (string)$row->file_name,
                (string)$row->file_extension,
                (int)$row->id,
                $deletingIds
            );
            if (!$released) {
                $failedOwnerIds[] = (int)$row->id;
                continue;
            }
        }

        if (count($failedOwnerIds) === 0) {
            Database::query("DELETE FROM attachments WHERE user_id = ? AND status = 'pending'", [$userId]);
        } else {
            $placeholders = implode(',', array_fill(0, count($failedOwnerIds), '?'));
            Database::query(
                "DELETE FROM attachments WHERE user_id = ? AND status = 'pending' AND id NOT IN ($placeholders)",
                array_merge([$userId], $failedOwnerIds)
            );
        }
    }

    public static function deleteChatWithFiles(int $chatId, callable $deleteChat, ?callable $mayDelete = null): bool {
        return AttachmentBudget::locked(static fn() =>
            ($mayDelete === null || $mayDelete()) && self::releaseChatFiles($chatId) && $deleteChat(), false);
    }

    private static function releaseChatFiles(int $chatId): bool {
        if ($chatId <= 0) {
            return false;
        }

        try {
            $rows = Database::query(
                "SELECT a.id, a.file_name, a.file_extension, a.dedup_source_id, u.user_number
                 FROM attachments a
                 JOIN users u ON u.id = a.user_id
                 WHERE a.chat_id = ?",
                [$chatId]
            )->fetchAll();
        } catch (Throwable $e) {
            return false;
        }

        $deletingIds = [];
        foreach ($rows as $row) {
            $deletingIds[] = (int)$row->id;
        }

        $allReleased = true;
        foreach ($rows as $row) {
            if ($row->dedup_source_id !== null) {
                continue; // No physical file owned by this attachment
            }

            $userNumber = preg_replace('/\D+/', '', (string)($row->user_number ?? ''));
            if (!preg_match('/^\d{16}$/', $userNumber)) {
                continue;
            }

            $released = self::releaseOwnedFile(
                $userNumber,
                (string)$row->file_name,
                (string)$row->file_extension,
                (int)$row->id,
                $deletingIds
            );
            if (!$released) {
                $allReleased = false;
                continue;
            }
        }

        return $allReleased;
    }

    /**
     * Release a physical file owned by an attachment being deleted.
     * If other attachments reference this file via dedup_source_id, the file is
     * copied to the first referencing attachment's location (promoting it to owner)
     * before the source file is removed. Any remaining references are redirected
     * to the new owner. Pass $excludeAttachmentIds to ignore referencing attachments
     * that are also being deleted in the same batch.
     */
    private static function releaseOwnedFile(string $userNumber, string $fileName, string $ext, int $attachmentId, array $excludeAttachmentIds = []): bool {
        if (!preg_match('/^\d{16}$/', $userNumber)) {
            return false;
        }
        if (!self::isSafeAttachmentFileBase($fileName) || !self::isSafeAttachmentExtension($ext)) {
            return false;
        }

        $excludeClause = '';
        $params = [$attachmentId];
        if (count($excludeAttachmentIds) > 0) {
            $excludeClause = ' AND a.id NOT IN (' . implode(',', array_fill(0, count($excludeAttachmentIds), '?')) . ')';
            $params = array_merge($params, $excludeAttachmentIds);
        }

        $referencing = Database::query(
            "SELECT a.id, a.file_name, a.file_extension, u.user_number
             FROM attachments a
             JOIN users u ON u.id = a.user_id
                         WHERE a.dedup_source_id = ?
                             AND a.deleted_at IS NULL
                             AND (
                                        a.status = 'pending'
                                        OR (a.status = 'submitted' AND (a.expires_at IS NULL OR a.expires_at > NOW()))
                             )" . $excludeClause . "
             LIMIT 1",
            $params
        )->fetch();

        $physicalPath = self::buildAttachmentPath($userNumber, $fileName, $ext);
        if ($physicalPath === '') {
            return false;
        }
        if (!self::safeUnlinkPath($physicalPath . '.upload')) {
            return false;
        }

        if (!$referencing) {
            return self::safeUnlinkPath($physicalPath);
        }

        // Promote the referencing attachment: copy the file to its directory so it becomes the new owner.
        // Keep old file intact if anything fails to avoid orphaning live references.
        $newOwnerNumber = preg_replace('/\D+/', '', (string)$referencing->user_number);
        if (!preg_match('/^\d{16}$/', $newOwnerNumber)) {
            return false;
        }

        $newOwnerFileName = (string)$referencing->file_name;
        $newOwnerExt = (string)$referencing->file_extension;
        if (!self::isSafeAttachmentFileBase($newOwnerFileName) || !self::isSafeAttachmentExtension($newOwnerExt)) {
            return false;
        }

        if (!is_file($physicalPath)) {
            return false;
        }

        $newOwnerDir = self::directoryForUserNumber($newOwnerNumber);
        if (!is_dir($newOwnerDir) && !@mkdir($newOwnerDir, 0755, true) && !is_dir($newOwnerDir)) {
            return false;
        }

        $newOwnerPath = self::buildAttachmentPath($newOwnerNumber, $newOwnerFileName, $newOwnerExt);
        if ($newOwnerPath === '') {
            return false;
        }
        $tmpOwnerPath = $newOwnerPath . '.tmp_' . str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        if (!self::safeCopyWithinAttachmentsRoot($physicalPath, $tmpOwnerPath)) {
            self::safeUnlinkPath($tmpOwnerPath);
            return false;
        }

        if (!self::safeRenameWithinAttachmentsRoot($tmpOwnerPath, $newOwnerPath)) {
            self::safeUnlinkPath($tmpOwnerPath);
            return false;
        }

        self::safeChmodPath($newOwnerPath, 0644);

        $pdo = Database::getInstance();
        try {
            $pdo->beginTransaction();

            Database::query(
                "SELECT id FROM attachments WHERE (id = ? OR dedup_source_id = ?)" . str_replace('a.id', 'id', $excludeClause) . " FOR UPDATE",
                array_merge([$attachmentId, $attachmentId], $excludeAttachmentIds)
            );

            Database::query(
                "UPDATE attachments SET dedup_source_id = NULL WHERE id = ? AND dedup_source_id = ?",
                [(int)$referencing->id, $attachmentId]
            );

            Database::query(
                "UPDATE attachments SET dedup_source_id = ? WHERE dedup_source_id = ? AND id <> ?",
                [(int)$referencing->id, $attachmentId, (int)$referencing->id]
            );

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            self::safeUnlinkPath($newOwnerPath);
            return false;
        }

        return self::safeUnlinkPath($physicalPath);
    }

    private static function normalizeOriginalName(string $name): ?string {
        $name = rtrim($name, ". \t\n\r\0\x0B");
        $separator = strrpos($name, '.');
        if ($separator === false) {
            return null;
        }

        $extension = substr($name, $separator + 1);
        if (preg_match('/\A[a-zA-Z0-9]{1,8}\z/', $extension) !== 1) {
            return null;
        }

        // Keep the extension available for type checks while normalizing the displayed stem.
        $stem = mb_scrub(substr($name, 0, $separator), 'UTF-8');
        $stem = trim(preg_replace('/[^\p{L}\p{M}\p{N} _-]+/u', '_', $stem) ?? '');
        $stem = rtrim(mb_strcut($stem, 0, 255 - 1 - strlen($extension), 'UTF-8'));
        return ($stem === '' ? 'file' : $stem) . '.' . $extension;
    }

    /** @param resource $output */
    private static function writeSanitizedImage(string $tmpPath, string $mime, $output): bool {
        if ($mime === 'image/jpeg') {
            if (!function_exists('imagecreatefromjpeg') || !function_exists('imagejpeg')) {
                return false;
            }
            $resource = @imagecreatefromjpeg($tmpPath);
            if (!$resource) {
                return false;
            }
            $ok = @imagejpeg($resource, $output, 90);
            return (bool)$ok;
        }

        if ($mime === 'image/png') {
            if (!function_exists('imagecreatefrompng') || !function_exists('imagepng')) {
                return false;
            }
            $resource = @imagecreatefrompng($tmpPath);
            if (!$resource) {
                return false;
            }
            imagealphablending($resource, false);
            imagesavealpha($resource, true);
            $ok = @imagepng($resource, $output, 6);
            return (bool)$ok;
        }

        if ($mime === 'image/webp') {
            if (!function_exists('imagecreatefromwebp') || !function_exists('imagewebp')) {
                return false;
            }
            $resource = @imagecreatefromwebp($tmpPath);
            if (!$resource) {
                return false;
            }
            imagealphablending($resource, false);
            imagesavealpha($resource, true);
            $ok = @imagewebp($resource, $output, 90);
            return (bool)$ok;
        }

        return false;
    }

    private static function directoryForUserNumber(string $userNumber): string {
        return self::storageBaseDirectory() . '/attachments/' . $userNumber;
    }

    private static function publicUrl(string $userNumber, string $fileName, string $extension): string {
        $userNumber = preg_replace('/\D+/', '', $userNumber);
        return base_url('/a/' . $userNumber . '/' . $fileName . '.' . $extension);
    }

    private static function generateUniqueFileBaseForUser(int $userId): ?string {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $base = str_pad((string)random_int(0, 9999999999999999), 16, '0', STR_PAD_LEFT);
            $exists = Database::query(
                "SELECT id FROM attachments WHERE user_id = ? AND file_name = ? LIMIT 1",
                [$userId, $base]
            )->fetch();
            if (!$exists) {
                return $base;
            }
        }

        return null;
    }

    private static function expiryTimestampFromSeconds(int $expirySeconds): ?string {
        $seconds = self::normalizeExpirySeconds($expirySeconds);
        if ($seconds <= 0) {
            return null;
        }

        return date('Y-m-d H:i:s', time() + $seconds);
    }

    private static function inferExpirySeconds($expiresAt): int {
        if ($expiresAt === null || trim((string)$expiresAt) === '') {
            return 0;
        }

        $expiresAtTs = strtotime((string)$expiresAt);
        if ($expiresAtTs === false) {
            return 0;
        }

        $remaining = $expiresAtTs - time();
        if ($remaining <= 0) {
            return 0;
        }

        $options = array_unique([3600, ...self::expiryOptions(), 86400, 2592000]);
        sort($options, SORT_NUMERIC);
        foreach ($options as $seconds) {
            if ($remaining <= $seconds) return $seconds;
        }
        return $remaining;
    }

    private static function isExpiredTimestamp($expiresAt): bool {
        if ($expiresAt === null || trim((string)$expiresAt) === '') {
            return false;
        }

        $timestamp = strtotime((string)$expiresAt);
        if ($timestamp === false) {
            return false;
        }

        return $timestamp <= time();
    }

    private static function normalizeDeleteReason(string $reason): string {
        $normalized = strtolower(trim($reason));
        return in_array($normalized, self::DELETE_REASONS, true) ? $normalized : 'manual';
    }

    private static function isSafeAttachmentFileBase(string $fileBase): bool {
        return (bool)preg_match('/^\d{16}$/', $fileBase);
    }

    private static function isSafeAttachmentExtension(string $ext): bool {
        $ext = strtolower(trim($ext));
        return isset(self::EXT_ALLOWED_MIMES[$ext]);
    }

    private static function safeUnlinkPath(string $path): bool {
        if (!self::isPathWithinAttachmentsRoot($path)) {
            return false;
        }

        clearstatcache(true, $path);
        return (!file_exists($path) && !is_link($path)) || @unlink($path);
    }

    private static function safeCopyWithinAttachmentsRoot(string $sourcePath, string $destinationPath): bool {
        if (!self::isPathWithinAttachmentsRoot($sourcePath) || !self::isPathWithinAttachmentsRoot($destinationPath)) {
            return false;
        }

        if (!is_file($sourcePath)) {
            return false;
        }

        return (bool)@copy($sourcePath, $destinationPath);
    }

    private static function safeRenameWithinAttachmentsRoot(string $sourcePath, string $destinationPath): bool {
        if (!self::isPathWithinAttachmentsRoot($sourcePath) || !self::isPathWithinAttachmentsRoot($destinationPath)) {
            return false;
        }

        return (bool)@rename($sourcePath, $destinationPath);
    }

    private static function safeChmodPath(string $path, int $mode): void {
        if (!self::isPathWithinAttachmentsRoot($path)) {
            return;
        }

        @chmod($path, $mode);
    }

    private static function isPathWithinAttachmentsRoot(string $path): bool {
        if ($path === '' || strpos($path, "\0") !== false) {
            return false;
        }

        $rootDir = self::storageBaseDirectory() . '/attachments';
        $resolvedRoot = realpath($rootDir);
        $normalizedRoot = self::normalizePathForComparison($resolvedRoot !== false ? $resolvedRoot : $rootDir);
        if ($normalizedRoot === '') {
            return false;
        }

        $candidatePath = self::normalizePathForComparison($path);
        if ($candidatePath === '' || !self::isAbsolutePath($candidatePath)) {
            return false;
        }

        $candidateDir = dirname($candidatePath);
        $resolvedDir = realpath($candidateDir);
        if ($resolvedDir === false) {
            if (strpos($candidatePath, '/../') !== false || substr($candidatePath, -3) === '/..') {
                return false;
            }
            if (strpos($candidatePath, '/./') !== false || substr($candidatePath, -2) === '/.') {
                return false;
            }
            $resolvedCandidatePath = $candidatePath;
        } else {
            $resolvedCandidatePath = self::normalizePathForComparison($resolvedDir) . '/' . basename($candidatePath);
        }

        $normalizedRoot = rtrim($normalizedRoot, '/');
        $resolvedCandidatePath = rtrim($resolvedCandidatePath, '/');

        if ($resolvedCandidatePath === $normalizedRoot) {
            return true;
        }

        $rootPrefix = $normalizedRoot . '/';
        $pathPrefix = $resolvedCandidatePath . '/';

        return strncmp($pathPrefix, $rootPrefix, strlen($rootPrefix)) === 0;
    }

    private static function normalizePathForComparison(string $path): string {
        $normalized = str_replace('\\', '/', trim($path));
        if ($normalized === '') {
            return '';
        }

        $collapsed = preg_replace('#/+#', '/', $normalized);
        return $collapsed === null ? '' : $collapsed;
    }

    private static function isAbsolutePath(string $path): bool {
        if (strpos($path, '/') === 0) {
            return true;
        }

        return (bool)preg_match('/^[A-Za-z]:\//', $path);
    }

    private static function buildAttachmentPath(string $userNumber, string $fileBase, string $ext): string {
        if (!preg_match('/^\d{16}$/', $userNumber)) {
            return '';
        }
        if (!self::isSafeAttachmentFileBase($fileBase) || !self::isSafeAttachmentExtension($ext)) {
            return '';
        }

        return self::directoryForUserNumber($userNumber) . '/' . $fileBase . '.' . strtolower($ext);
    }

    private static function storageBaseDirectory(): string {
        if (defined('STORAGE_FILESYSTEM_ROOT')) {
            $configured = trim((string)STORAGE_FILESYSTEM_ROOT);
            if ($configured !== '') {
                return rtrim($configured, '/');
            }
        }

        return dirname(__DIR__, 3) . '/storage';
    }
}
