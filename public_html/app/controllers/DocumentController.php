<?php

declare(strict_types=1);

use Causette\Security\AuthBudget;
use Causette\Storage\Documents;

require_once __DIR__ . '/../core/AuthBudget.php';
require_once __DIR__ . '/../core/Documents.php';

class DocumentController extends Controller
{
    public function index(): void
    {
        $viewer = $this->requireViewer();
        $viewerId = (int)$viewer->id;
        $query = is_string($_GET['q'] ?? null) && mb_check_encoding($_GET['q'], 'UTF-8')
            ? mb_substr(trim($_GET['q']), 0, 150) : '';
        $type = is_string($_GET['type'] ?? null) ? Documents::type($_GET['type']) : '';
        $group = is_string($_GET['group'] ?? null) ? $_GET['group'] : '';
        $groupId = self::positiveNumber($group, PHP_INT_MAX);
        if ($group !== '' && $group !== 'all' && $groupId === null) {
            ErrorHandler::abort(404, 'Not found');
        }
        $page = self::positiveNumber($_GET['page'] ?? '', 10000) ?? 1;

        $documents = $groups = $folders = [];
        $folderId = null;
        if ($groupId !== null) {
            $groups = Documents::groups($viewerId, '', '', 1, $groupId);
            if ($groups === []) {
                ErrorHandler::abort(404, 'Not found');
            }
            $rows = Documents::groupFiles($viewerId, $groupId, $query, $type, $page);
            $groups[0]['files'] = array_slice($rows, 0, Documents::PAGE_SIZE);
        } elseif ($group === 'all') {
            $rows = Documents::groups($viewerId, $query, $type, $page);
            $groups = array_slice($rows, 0, Documents::PAGE_SIZE);
        } else {
            $folders = Documents::folders($viewerId);
            $folder = $_GET['folder'] ?? '0';
            $folderId = self::folderId($folder);
            if ($folder !== '0' && ($folderId === null || !in_array($folderId, array_column($folders, 'id'), true))) {
                $this->finish('documents_folder_not_found', '', '/documents');
            }
            $rows = Documents::sharedFiles($viewerId, $query, $type, $page, $folderId);
            $documents = array_slice($rows, 0, Documents::PAGE_SIZE);
        }

        $this->view('documents', [
            'documents' => $documents,
            'groups' => $groups,
            'folders' => $folders,
            'folderId' => $folderId,
            'allowedExtensions' => Attachment::acceptedExtensions(),
            'maxFileSizeBytes' => Attachment::maxFileSizeBytes(),
            'maxUploadFiles' => Documents::uploadFileLimit(),
            'maxUploadBatchBytes' => Documents::uploadBatchBytes(),
            'documentQuery' => $query,
            'documentType' => $type,
            'documentGroup' => $groupId === null ? $group : (string)$groupId,
            'documentPage' => $page,
            'documentHasMore' => $page < 10000 && count($rows) > Documents::PAGE_SIZE,
        ]);
    }

    public function upload(): void
    {
        $viewer = $this->requireViewer();
        Auth::csrfValidate();
        $ephemeral = self::option('ephemeral', '0');
        $duration = $_POST['expiration'] ?? 'day';
        $expiresAfter = $ephemeral && is_string($duration) ? (Documents::EXPIRATION_SECONDS[$duration] ?? null) : null;
        $allowMemberDelete = self::option('allow_member_delete', '0');
        $file = $_FILES['file'] ?? [];
        $multiple = is_array($file['error'] ?? null) && count($file['error']) > 1;
        $error = $ephemeral === null || ($ephemeral && $expiresAfter === null) || $allowMemberDelete === null
            ? 'documents_invalid_options'
            : Documents::uploadMultipart((int)$viewer->id, is_array($file) ? $file : [], $expiresAfter, $allowMemberDelete);
        $this->finish($error, $multiple ? 'documents_uploaded_many' : 'documents_uploaded', '/documents');
    }

    public function delete(array $params): void
    {
        $viewer = $this->requireViewer();
        Auth::csrfValidate();
        $this->finish(
            Documents::delete((int)$viewer->id, $params['id']),
            'documents_deleted',
            self::folderPath(self::folderId($_POST['source_folder'] ?? null)),
        );
    }

    public function createFolder(): void
    {
        $viewer = $this->requireViewer();
        Auth::csrfValidate();
        $name = $_POST['name'] ?? null;
        $result = is_string($name) ? Documents::createFolder((int)$viewer->id, $name) : 'documents_invalid_folder_name';
        $this->finish(is_string($result) ? $result : null, 'documents_folder_created', self::folderPath(is_int($result) ? $result : null));
    }

    public function deleteFolder(): void
    {
        $viewer = $this->requireViewer();
        Auth::csrfValidate();
        $folderId = self::folderId($_POST['folder'] ?? null);
        $error = $folderId === null ? 'documents_folder_not_found' : Documents::deleteFolder((int)$viewer->id, $folderId);
        $this->finish($error, 'documents_folder_deleted', '/documents');
    }

    public function colorFolder(): void
    {
        $viewer = $this->requireViewer();
        Auth::csrfValidate();
        $folderId = self::folderId($_POST['folder'] ?? null);
        $color = $_POST['color'] ?? null;
        $error = match (true) {
            $folderId === null => 'documents_folder_not_found',
            !is_string($color) => 'documents_invalid_folder_color',
            default => Documents::colorFolder((int)$viewer->id, $folderId, $color),
        };
        $this->finish($error, 'documents_folder_color_saved', self::folderPath(self::folderId($_POST['source_folder'] ?? null)));
    }

    public function move(): void
    {
        $viewer = $this->requireViewer();
        Auth::csrfValidate();
        $id = $_POST['document'] ?? null;
        $destination = $_POST['folder'] ?? null;
        $folderId = self::folderId($destination);
        $error = match (true) {
            !is_string($id) => 'documents_not_found',
            $destination !== '0' && $folderId === null => 'documents_folder_not_found',
            default => Documents::move((int)$viewer->id, $id, $folderId),
        };
        $this->finish($error, 'documents_moved', self::folderPath(self::folderId($_POST['source_folder'] ?? null)));
    }

    public function batch(): void
    {
        $viewer = $this->requireViewer();
        Auth::csrfValidate();
        $viewerId = (int)$viewer->id;
        $path = self::folderPath(self::folderId($_POST['source_folder'] ?? null));
        $ids = $_POST['documents'] ?? null;
        if (!is_array($ids)) {
            $this->finish('documents_invalid_options', '', $path);
        }
        switch ($_POST['action'] ?? null) {
            case 'move':
                $destination = $_POST['folder'] ?? null;
                $folderId = self::folderId($destination);
                $error = $destination !== '0' && $folderId === null
                    ? 'documents_folder_not_found' : Documents::moveBatch($viewerId, $ids, $folderId);
                $this->finish($error, 'documents_moved_many', $path);
            case 'delete':
                $this->finish(Documents::deleteBatch($viewerId, $ids), 'documents_deleted_many', $path);
            case 'download':
                $archive = Documents::downloadBatch($viewerId, $ids);
                if (is_string($archive)) {
                    $this->finish($archive, '', $path);
                }
                $output = fopen('php://output', 'wb');
                if ($output === false) {
                    $this->finish('documents_archive_failed', '', $path);
                }
                AttachmentController::sendDocumentHeaders('application/zip', 'Causette-documents.zip', false);
                header('Content-Length: ' . $archive->size());
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                try {
                    foreach ($archive->chunks() as $chunk) {
                        if (fwrite($output, $chunk) !== strlen($chunk)) {
                            throw new RuntimeException('Could not write the document archive chunk.');
                        }
                    }
                } catch (RuntimeException) {
                    error_log('Could not complete the document archive download.');
                } finally {
                    fclose($output);
                }
                exit;
            default:
                $this->finish('documents_invalid_options', '', $path);
        }
    }

    public function rename(): void
    {
        $viewer = $this->requireViewer();
        Auth::csrfValidate();
        $id = $_POST['document'] ?? null;
        $name = $_POST['display_name'] ?? null;
        $error = match (true) {
            !is_string($id) => 'documents_not_found',
            !is_string($name) => 'documents_invalid_display_name',
            default => Documents::rename((int)$viewer->id, $id, $name),
        };
        $this->finish($error, 'documents_renamed', self::folderPath(self::folderId($_POST['source_folder'] ?? null)));
    }

    public function download(array $params): void
    {
        $viewer = $this->requireViewer();
        $file = Documents::download((int)$viewer->id, $params['id']);
        if ($file === null) {
            ErrorHandler::abort(404, 'Not found');
        }

        $inline = AttachmentController::documentPreviewRequested($file['mime']);
        AttachmentController::sendDocumentHeaders($file['mime'], $file['name'], $inline);
        AttachmentController::stream($file['stream'], $file['size'], $inline && str_starts_with($file['mime'], 'video/'));
    }

    public function downloadGroupAttachment(array $params): void
    {
        $viewer = $this->requireViewer();
        $id = self::positiveNumber($params['id'], PHP_INT_MAX);
        $file = $id === null ? null : Documents::groupAttachment((int)$viewer->id, $id);
        if ($file === null) {
            ErrorHandler::abort(404, 'Not found');
        }
        (new AttachmentController())->serve($file, documentsGroup: true);
    }

    public function settings(): void
    {
        $viewer = $this->requireSettingsAdmin();
        $enabled = self::option('documents_enabled');
        $purge = self::option('purge_documents', '0');
        if ($enabled === null || $purge === null || ($enabled && $purge)) {
            $this->finish('documents_invalid_options', 'documents_settings_saved', '/settings');
        }
        if ($purge) {
            $password = $_POST['current_password'] ?? null;
            if (!AuthBudget::allow('documents_purge', (int)$viewer->id, $_SERVER['REMOTE_ADDR'] ?? '', 8)) {
                $this->finish('documents_password_rate_limited', 'documents_settings_saved', '/settings');
            }
            if (!is_string($password) || strlen($password) > 1024 || !password_verify($password, (string)$viewer->password)) {
                $this->finish('documents_password_invalid', 'documents_settings_saved', '/settings');
            }
        }
        $this->finish(Documents::updateSettings((int)$viewer->id, $enabled, $purge), 'documents_settings_saved', '/settings');
    }

    public function verification(): void
    {
        $viewer = $this->requireSettingsAdmin();
        $enabled = self::option('verify_content');
        $error = $enabled === null ? 'documents_invalid_options' : Documents::updateVerification((int)$viewer->id, $enabled);
        $this->finish($error, 'documents_settings_saved', '/settings');
    }

    private function requireSettingsAdmin(): object
    {
        $viewer = Auth::requireAuth();
        if ($viewer->role !== 'admin') {
            ErrorHandler::abort(403, 'Access denied');
        }
        Auth::csrfValidate();
        return $viewer;
    }

    private function requireViewer(): object
    {
        header('Cache-Control: private, no-store');
        $viewer = Auth::requireAuth();
        if (!Documents::enabled()) {
            ErrorHandler::abort(404, 'Not found');
        }
        return $viewer;
    }

    private static function option(string $key, ?string $default = null): ?bool
    {
        return match ($_POST[$key] ?? $default) {
            '0' => false,
            '1' => true,
            default => null,
        };
    }

    private static function positiveNumber(mixed $value, int $max): ?int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
        return $number === false ? null : $number;
    }

    private static function folderId(mixed $value): ?int
    {
        return is_string($value) ? self::positiveNumber($value, min(PHP_INT_MAX, 4294967295)) : null;
    }

    private static function folderPath(?int $folderId): string
    {
        return $folderId === null ? '/documents' : '/documents?folder=' . $folderId;
    }

    private function finish(?string $error, string $success, string $path): never
    {
        $this->flash($error === null ? 'success' : 'error', $error ?? $success);
        $this->redirect($path);
        exit;
    }
}
