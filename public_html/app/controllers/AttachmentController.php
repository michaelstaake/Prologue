<?php
use Causette\Security\ConversationRead;

require_once __DIR__ . '/../core/ConversationRead.php';

class AttachmentController extends Controller {
    private const EXT_CONTENT_TYPE = [
        'jpg'  => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
        'mp4'  => 'video/mp4',
        'webm' => 'video/webm',
        'mkv'  => 'video/matroska',
        'pdf'  => 'application/pdf',
        'odt'  => 'application/vnd.oasis.opendocument.text',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls'  => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'zip'  => 'application/zip',
        '7z'   => 'application/x-7z-compressed',
    ];

    private const VIDEO_EXTENSIONS = ['mp4', 'webm', 'mkv'];
    private const INLINE_EXTENSIONS = ['jpg', 'png', 'webp', ...self::VIDEO_EXTENSIONS];

    public function serve($params, bool $documentsGroup = false) {
        header('Cache-Control: private, no-store');
        Auth::requireAuth();
        $viewer = Auth::user();
        if (!$viewer) {
            ErrorHandler::abort(404, 'Not found');
        }

        $userNumber = (string)($params['user_number'] ?? '');
        $filename   = (string)($params['filename'] ?? '');

        if (!preg_match('/^\d{16}$/', $userNumber)) {
            ErrorHandler::abort(404, 'Not found');
        }

        if (!preg_match('/\A\d{16}\.([a-z0-9]+)\z/', $filename, $m) || !isset(self::EXT_CONTENT_TYPE[$m[1]])) {
            ErrorHandler::abort(404, 'Not found');
        }

        $ext      = $m[1];
        $fileBase = substr($filename, 0, -strlen($ext) - 1);

        $storageBase = defined('STORAGE_FILESYSTEM_ROOT')
            ? rtrim((string)STORAGE_FILESYSTEM_ROOT, '/')
            : dirname(__DIR__, 3) . '/storage';

        // Look up the attachment record. If it is a dedup reference, resolve the
        // physical file location from the source attachment via the LEFT JOINs.
        $record = Database::query(
            "SELECT a.original_name, a.status, a.deleted_at, a.expires_at, a.user_id,
                    c.type, c.non_member_visibility, c.deleted_at AS chat_deleted_at,
                    cm.user_id AS viewer_member, m.id AS linked_message_id, a.thread_reply_id,
                    tr.id AS linked_reply_id,
                    COALESCE(src.file_name,      a.file_name)      AS physical_file_name,
                    COALESCE(src_u.user_number,  u.user_number)    AS physical_user_number
             FROM attachments a
             JOIN users u          ON u.id      = a.user_id
             JOIN chats c          ON c.id      = a.chat_id
             LEFT JOIN chat_members cm ON cm.chat_id = c.id AND cm.user_id = ?
             LEFT JOIN messages m  ON m.id      = a.message_id AND m.chat_id = c.id
             LEFT JOIN thread_replies tr ON tr.id = a.thread_reply_id AND tr.root_id = m.id AND tr.deleted_at IS NULL
             LEFT JOIN attachments src   ON src.id   = a.dedup_source_id
             LEFT JOIN users       src_u ON src_u.id = src.user_id
             WHERE u.user_number = ? AND a.file_name = ? AND a.file_extension = ?
             LIMIT 1",
            [(int)$viewer->id, $userNumber, $fileBase, $ext]
        )->fetch();

        if (!$record || !empty($record->deleted_at)) {
            ErrorHandler::abort(404, 'Not found');
        }

        $expiresAt = (string)($record->expires_at ?? '');
        if ($expiresAt !== '') {
            $expiresAtTimestamp = strtotime($expiresAt);
            if ($expiresAtTimestamp === false || $expiresAtTimestamp <= time()) {
                ErrorHandler::abort(404, 'Not found');
            }
        }

        $chat = (object) [
            'type' => $record->type,
            'non_member_visibility' => $record->non_member_visibility,
            'deleted_at' => $record->chat_deleted_at,
        ];
        $isMember = $record->viewer_member !== null;
        if ($documentsGroup && (!$isMember || $chat->type !== 'group' || !empty($chat->deleted_at))) {
            ErrorHandler::abort(404, 'Not found');
        }
        $status = strtolower(trim((string)($record->status ?? '')));
        if ($documentsGroup && $status !== 'submitted') {
            ErrorHandler::abort(404, 'Not found');
        }
        $threadAttachment = ($record->thread_reply_id ?? null) !== null;
        $mayDownload = match ($status) {
            'pending' => $isMember && empty($chat->deleted_at) && (int)$record->user_id === (int)$viewer->id,
            'submitted' => $record->linked_message_id !== null
                && ($threadAttachment
                    ? $isMember && empty($chat->deleted_at) && ($record->linked_reply_id ?? null) !== null
                    : ConversationRead::allows($chat, $isMember) || ConversationRead::allowsTrash($chat, $viewer)),
            default => false,
        };
        if (!$mayDownload) {
            ErrorHandler::abort(404, 'Not found');
        }

        $physicalUserNumber = (string)$record->physical_user_number;
        $physicalFileName = (string)$record->physical_file_name;
        if (!preg_match('/\A\d{16}\z/', $physicalUserNumber) || !preg_match('/\A\d{16}\z/', $physicalFileName)) {
            ErrorHandler::abort(404, 'Not found');
        }
        $relativePath = '/attachments/' . $physicalUserNumber . '/' . $physicalFileName . '.' . $ext;
        $filePath = $storageBase . $relativePath;

        $resolvedStorage = realpath($storageBase);
        if (is_link($filePath) || !is_file($filePath) || $resolvedStorage === false
            || str_replace('\\', '/', (string)realpath($filePath)) !== str_replace('\\', '/', $resolvedStorage) . $relativePath
        ) {
            ErrorHandler::abort(404, 'Not found');
        }

        $file = @fopen($filePath, 'rb');
        if ($file === false) {
            ErrorHandler::abort(404, 'Not found');
        }
        $stat = fstat($file);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            fclose($file);
            ErrorHandler::abort(404, 'Not found');
        }
        $mime = self::EXT_CONTENT_TYPE[$ext];
        $name = ((string)$record->original_name !== '') ? (string)$record->original_name : $filename;
        $inline = $documentsGroup && self::documentPreviewRequested($mime);
        if ($documentsGroup) {
            self::sendDocumentHeaders($mime, $name, $inline);
        } else {
            header('Content-Type: ' . $mime);
            header('X-Content-Type-Options: nosniff');
            header('Cross-Origin-Resource-Policy: same-origin');
            if (($_GET['download'] ?? '') === '1' || !in_array($ext, self::INLINE_EXTENSIONS, true)) {
                header('Content-Disposition: ' . self::downloadDisposition($name));
            }
        }
        self::stream($file, $stat['size'], (!$documentsGroup || $inline) && in_array($ext, self::VIDEO_EXTENSIONS, true));
    }

    public static function documentPreviewRequested(string $mime): bool
    {
        return ($_GET['preview'] ?? '') === '1'
            && ($_GET['download'] ?? '') !== '1'
            && Attachment::supportsDocumentPreview($mime);
    }

    public static function sendDocumentHeaders(string $mime, string $name, bool $inline): void
    {
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox; default-src 'none'; frame-ancestors 'none'");
        header('Cross-Origin-Resource-Policy: same-origin');
        header('Content-Disposition: ' . ($inline ? 'inline' : self::downloadDisposition($name)));
    }

    /** @param resource $file */
    public static function stream($file, int $size, bool $allowRanges): never
    {
        $range = null;
        if ($allowRanges) {
            header('Accept-Ranges: bytes');
            $header = $_SERVER['HTTP_RANGE'] ?? '';
            if ($header !== '') {
                $range = self::parseVideoRange($header, $size);
                if ($range === null) {
                    fclose($file);
                    header('Content-Range: bytes */' . $size);
                    http_response_code(416);
                    exit;
                }
                [$first, $last] = $range;
                http_response_code(206);
                header("Content-Range: bytes $first-$last/$size");
            }
        }
        $remaining = $range === null ? $size : $last - $first + 1;
        header('Content-Length: ' . $remaining);

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if ($range !== null) {
            fseek($file, $first);
        }
        while ($remaining > 0 && !feof($file)) {
            $chunk = fread($file, min(65536, $remaining));
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            $remaining -= strlen($chunk);
        }
        fclose($file);
        exit;
    }

    public static function downloadDisposition(string $name): string {
        $fallback = preg_replace('/[^A-Za-z0-9 _.-]/', '_', $name) ?: 'file';
        return 'attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($name);
    }

    /** @return array{int, int}|null */
    public static function parseVideoRange(string $header, int $size): ?array {
        if ($size <= 0 || !preg_match('/\Abytes=(\d{0,19})-(\d{0,19})\z/', trim($header), $parts)) {
            return null;
        }
        [, $start, $end] = $parts;
        if ($start === '') {
            return (int)$end > 0 ? [max(0, $size - (int)$end), $size - 1] : null;
        }
        $first = (int)$start;
        $last = $end === '' ? $size - 1 : min($size - 1, (int)$end);
        return $first <= $last ? [$first, $last] : null;
    }
}
