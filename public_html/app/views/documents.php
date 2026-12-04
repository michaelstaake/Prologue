<?php

use Causette\Storage\Documents;

require_once __DIR__ . '/../core/Documents.php';

$locale = \Causette\Localization\Locale::current();
$tr = $locale->html(...);
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$documentsUrl = static fn(array $query = []): string => base_url('/documents' . ($query === []
    ? ''
    : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986)));
$date = static fn(string $value): string => \Causette\Localization\DisplayPreferences::formatTimestamp($value);
$size = static function (int $bytes) use ($locale): string {
    $mb = $bytes >= 1048576;
    $number = number_format($bytes / ($mb ? 1048576 : 1024), 1, $locale->language() === 'fr' ? ',' : '.', '');
    return $locale->text($mb ? 'browser.file_size_mb' : 'browser.file_size_kb', ['size' => $number]);
};
$extension = static fn(array $file): string => strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
$showGroups = $documentGroup !== '';
$showFolders = $documentGroup === 'all';
$showGroupFiles = $showGroups && !$showFolders;
$selected = $showGroupFiles ? ($groups[0] ?? null) : null;
$selectedFolder = null;
if (!$showGroups && $folderId !== null) {
    foreach ($folders as $folder) {
        if ($folder['id'] === $folderId) {
            $selectedFolder = $folder;
            break;
        }
    }
}
$scopeQuery = $showGroups ? ['group' => $documentGroup] : ($selectedFolder === null ? [] : ['folder' => $folderId]);
$filterQuery = array_filter(['q' => $documentQuery, 'type' => $documentType], static fn(string $value): bool => $value !== '');
$pageQuery = $scopeQuery + $filterQuery;
$files = $showGroupFiles ? ($selected['files'] ?? []) : $documents;
$sharedFiles = !$showGroups && $files !== [];
$otherFolders = array_filter($folders, static fn(array $folder): bool => $folder['id'] !== $folderId);
$canRename = !$showGroups && in_array(true, array_column($files, 'can_move'), true);
$canMoveSelection = $canRename && ($selectedFolder !== null || $otherFolders !== []);
$canColorFolders = !$showGroups && ($selectedFolder !== null
    ? $selectedFolder['can_manage'] : in_array(true, array_column($folders, 'can_manage'), true));
$folderColorButton = static function (array $folder) use ($escape, $tr): void { ?>
    <button type="button" class="documents-button documents-folder-color" data-folder-color-edit="<?= $folder['id'] ?>"
            data-folder-name="<?= $escape($folder['name']) ?>" data-folder-color="<?= $escape($folder['color']) ?>"
            aria-haspopup="dialog" aria-controls="documents-folder-color-dialog"
            title="<?= $tr('documents.change_folder_color') ?>"
            aria-label="<?= $tr('documents.change_color_for_folder', ['name' => $folder['name']]) ?>">
        <i class="fa-solid fa-palette" aria-hidden="true"></i>
    </button>
<?php };
$types = [
    'images' => 'documents.type_images',
    'video' => 'documents.type_video',
    'audio' => 'documents.type_audio',
    'pdf' => 'documents.type_pdf',
    'office' => 'documents.type_office',
    'archives' => 'documents.type_archives',
    'other' => 'documents.type_other',
];
$successes = [
    'documents_uploaded' => 'documents.uploaded',
    'documents_uploaded_many' => 'documents.uploaded_many',
    'documents_deleted' => 'documents.deleted',
    'documents_deleted_many' => 'documents.deleted_many',
    'documents_folder_created' => 'documents.folder_created',
    'documents_folder_deleted' => 'documents.folder_deleted',
    'documents_folder_color_saved' => 'documents.folder_color_saved',
    'documents_moved' => 'documents.moved',
    'documents_moved_many' => 'documents.moved_many',
    'documents_renamed' => 'documents.renamed',
];
$errors = [
    'documents_invalid_options' => 'documents.invalid_options',
    'documents_batch_limit' => 'documents.batch_limit',
    'documents_batch_bytes' => 'documents.batch_bytes',
    'documents_archive_failed' => 'documents.archive_failed',
    'documents_busy' => 'documents.busy',
    'documents_not_found' => 'documents.not_found',
    'documents_delete_forbidden' => 'documents.delete_forbidden',
    'documents_delete_failed' => 'documents.delete_failed',
    'documents_invalid_folder_name' => 'documents.invalid_folder_name',
    'documents_folder_exists' => 'documents.folder_exists',
    'documents_folder_not_found' => 'documents.folder_missing',
    'documents_folder_delete_forbidden' => 'documents.folder_delete_forbidden',
    'documents_invalid_folder_color' => 'documents.invalid_folder_color',
    'documents_folder_color_forbidden' => 'documents.folder_color_forbidden',
    'documents_move_forbidden' => 'documents.move_forbidden',
    'documents_rename_forbidden' => 'documents.rename_forbidden',
    'documents_invalid_display_name' => 'documents.invalid_display_name',
    'documents_folder_limit' => 'documents.folder_limit',
];
$success = flash_get('success');
$failure = flash_get('error');
?>
<section class="documents-page" data-documents-page
         data-upload-limit="<?= (int)$maxUploadFiles ?>"
         data-upload-batch-bytes="<?= (int)$maxUploadBatchBytes ?>"
         data-drop-many="<?= $tr('documents.drop_many', ['count' => (string)$maxUploadFiles]) ?>"
         data-batch-bytes="<?= $tr('documents.batch_bytes') ?>"
         data-selection-count="<?= $tr('documents.selection_count') ?>"
         data-drop-unsupported="<?= $tr('documents.drop_unsupported') ?>"
         data-invalid-type="<?= $tr('browser.attachment_invalid_type') ?>"
         data-uploading="<?= $tr('documents.uploading') ?>"
         aria-labelledby="documents-title">
    <header class="documents-header">
        <h1 id="documents-title"><?= $tr('documents.title') ?></h1>
    </header>
    <?php if (is_string($success) && isset($successes[$success])): ?>
        <p class="documents-feedback" role="status"><?= $tr($successes[$success]) ?></p>
    <?php endif; ?>
    <?php if (is_string($failure) && (isset($errors[$failure]) || str_starts_with($failure, 'attachment_'))): ?>
        <?php $errorLabel = $errors[$failure] ?? (isset($locale->catalog('browser')[$failure])
            ? 'browser.' . $failure : 'browser.attachment_upload_failed'); ?>
        <p class="documents-feedback" role="alert"><?= $tr($errorLabel) ?></p>
    <?php endif; ?>
    <details id="documents-upload" class="documents-upload"<?= is_string($failure) && str_starts_with($failure, 'attachment_') ? ' open' : '' ?>>
        <summary><i class="fa-solid fa-plus" aria-hidden="true"></i> <?= $tr('documents.add') ?></summary>
        <form id="documents-upload-form" method="post" enctype="multipart/form-data" action="<?= $escape(base_path('/documents/upload')) ?>">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
            <div class="documents-file-picker">
                <input id="documents-file" type="file" name="<?= $maxUploadFiles > 1 ? 'file[]' : 'file' ?>"<?= $maxUploadFiles > 1 ? ' multiple' : '' ?> required
                       accept="<?= $escape(implode(',', array_map(static fn(string $ext): string => '.' . $ext, $allowedExtensions))) ?>"
                       aria-describedby="documents-upload-limits">
                <label for="documents-file"><?= $tr('documents.choose_file') ?></label>
                <span id="documents-selected-name" aria-hidden="true"></span>
            </div>
            <p id="documents-upload-limits"><?= $tr('documents.upload_limits', [
                'size' => $size($maxFileSizeBytes),
                'types' => implode(', ', $allowedExtensions),
            ]) ?>
                <?php if ($maxUploadFiles > 1): ?>
                    <?= $tr('documents.batch_upload_limits', [
                        'count' => (string)$maxUploadFiles, 'size' => $size($maxUploadBatchBytes),
                    ]) ?>
                <?php endif; ?>
            </p>
            <?php if ($selectedFolder !== null): ?>
                <p><?= $tr('documents.upload_to_root') ?></p>
            <?php endif; ?>
            <label><input type="checkbox" name="ephemeral" value="1"> <?= $tr('documents.ephemeral') ?></label>
            <label class="documents-expiration"><?= $tr('documents.expiration_duration') ?>
                <select name="expiration">
                    <option value="day"><?= $tr('documents.expiration_day') ?></option>
                    <option value="week"><?= $tr('documents.expiration_week') ?></option>
                    <option value="month" selected><?= $tr('documents.expiration_month') ?></option>
                    <option value="year"><?= $tr('documents.expiration_year') ?></option>
                </select>
            </label>
            <label><input type="checkbox" name="allow_member_delete" value="1"> <?= $tr('documents.member_delete') ?></label>
            <div><button type="submit" class="documents-button documents-primary"><?= $tr('documents.upload') ?></button></div>
        </form>
    </details>
    <p class="documents-meta"><?= $tr('documents.drop_hint') ?></p>
    <progress id="documents-upload-progress" hidden aria-label="<?= $tr('documents.uploading') ?>"></progress>
    <p id="documents-upload-status" class="documents-feedback" role="status"></p>

    <nav class="documents-tabs" aria-label="<?= $tr('documents.scope') ?>">
        <a href="<?= $escape($documentsUrl($filterQuery)) ?>"<?= $showGroups ? '' : ' aria-current="page"' ?>><?= $tr('documents.shared') ?></a>
        <a href="<?= $escape($documentsUrl(['group' => 'all'] + $filterQuery)) ?>"<?= $showGroups ? ' aria-current="page"' : '' ?>><?= $tr('documents.groups') ?></a>
    </nav>
    <form id="documents-filter-form" class="documents-filters" method="get" action="<?= $escape(base_path('/documents')) ?>">
        <?php if ($showGroups): ?>
            <input type="hidden" name="group" value="<?= $escape($documentGroup) ?>">
        <?php elseif ($selectedFolder !== null): ?>
            <input type="hidden" name="folder" value="<?= (int)$folderId ?>">
        <?php endif; ?>
        <label><?= $tr('documents.search') ?><input type="search" name="q" maxlength="150" value="<?= $escape($documentQuery) ?>"></label>
        <label><?= $tr('documents.type') ?>
            <select name="type">
                <option value=""><?= $tr('documents.all_types') ?></option>
                <?php foreach ($types as $category => $label): ?>
                    <option value="<?= $escape($category) ?>"<?= $category === $documentType ? ' selected' : '' ?>><?= $tr($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="documents-button" type="submit"><?= $tr('documents.filter') ?></button>
        <?php if ($filterQuery !== []): ?>
            <a class="documents-button" href="<?= $escape($documentsUrl($scopeQuery)) ?>"><?= $tr('documents.clear_filters') ?></a>
        <?php endif; ?>
    </form>

    <?php if ($showGroupFiles): ?>
        <nav class="documents-breadcrumb" aria-label="<?= $tr('documents.folders') ?>">
            <a href="<?= $escape($documentsUrl(['group' => 'all'] + $filterQuery)) ?>"><?= $tr('documents.groups') ?></a>
            <?php if ($selected !== null): ?><span aria-hidden="true">/</span><span aria-current="page"><?= $escape($selected['name']) ?></span><?php endif; ?>
        </nav>
    <?php endif; ?>
    <?php if (!$showGroups && $selectedFolder === null): ?>
        <details class="documents-folder-create"<?= in_array($failure, [
            'documents_invalid_folder_name', 'documents_folder_exists', 'documents_folder_limit',
        ], true) ? ' open' : '' ?>>
            <summary class="documents-button"><i class="fa-solid fa-folder-plus" aria-hidden="true"></i> <?= $tr('documents.new_folder') ?></summary>
            <form method="post" action="<?= $escape(base_path('/documents/folder/create')) ?>">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                <label for="documents-folder-name"><?= $tr('documents.folder_name') ?></label>
                <input id="documents-folder-name" name="name" type="text" maxlength="<?= \Causette\Storage\Documents::FOLDER_NAME_LIMIT ?>" required>
                <div><button class="documents-button documents-primary" type="submit"><?= $tr('documents.create_folder') ?></button></div>
            </form>
        </details>
        <?php if ($folders !== []): ?>
            <ul class="documents-list documents-shared-folders" role="list" aria-label="<?= $tr('documents.shared_folders') ?>">
                <?php foreach ($folders as $folder): ?>
                    <li class="documents-folder-entry"><a class="documents-row documents-folder" data-document-drop-folder="<?= (int)$folder['id'] ?>"
                           href="<?= $escape($documentsUrl(['folder' => $folder['id']] + $filterQuery)) ?>">
                        <span class="documents-kind" data-document-tone="<?= $escape($folder['color']) ?>"><i class="fa-solid fa-folder" aria-hidden="true"></i></span>
                        <strong><?= $escape($folder['name']) ?></strong>
                    </a><?php if ($folder['can_manage']) $folderColorButton($folder); ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    <?php elseif ($selectedFolder !== null): ?>
        <div class="documents-folder-bar">
            <nav class="documents-breadcrumb" aria-label="<?= $tr('documents.shared_folders') ?>">
                <a data-document-drop-folder="0" href="<?= $escape($documentsUrl($filterQuery)) ?>"><?= $tr('documents.root') ?></a>
                <span aria-hidden="true">/</span>
                <span class="documents-current-folder" aria-current="page">
                    <i class="fa-solid fa-folder" data-document-tone="<?= $escape($selectedFolder['color']) ?>" aria-hidden="true"></i>
                    <?= $escape($selectedFolder['name']) ?>
                </span>
            </nav>
            <?php if ($selectedFolder['can_manage']): ?>
                <div class="documents-folder-actions">
                <?php $folderColorButton($selectedFolder); ?>
                <details>
                    <summary class="documents-button documents-danger">
                        <i class="fa-solid fa-trash" aria-hidden="true"></i> <?= $tr('documents.delete_folder') ?>
                    </summary>
                    <form class="documents-folder-delete-form" method="post" action="<?= $escape(base_path('/documents/folder/delete')) ?>">
                        <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                        <input type="hidden" name="folder" value="<?= (int)$folderId ?>">
                        <p><?= $tr('documents.confirm_folder_delete') ?></p>
                        <button class="documents-button documents-danger" type="submit"><?= $tr('ui.delete') ?></button>
                    </form>
                </details>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($canMoveSelection && $otherFolders !== []): ?>
            <details class="documents-folder-create documents-selection-control">
                <summary class="documents-button"><?= $tr('documents.folder_destinations') ?></summary>
                <ul class="documents-list" role="list">
                    <?php foreach ($otherFolders as $folder): ?>
                        <li><a class="documents-row documents-folder" data-document-drop-folder="<?= (int)$folder['id'] ?>"
                               href="<?= $escape($documentsUrl(['folder' => $folder['id']] + $filterQuery)) ?>">
                            <span class="documents-kind" data-document-tone="<?= $escape($folder['color']) ?>"><i class="fa-solid fa-folder" aria-hidden="true"></i></span>
                            <strong><?= $escape($folder['name']) ?></strong>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($showGroupFiles && $selected === null): ?>
        <p class="documents-empty"><?= $tr('documents.folder_missing') ?></p>
    <?php elseif (($showFolders ? $groups : $files) === []): ?>
        <?php $emptyMessage = match (true) {
            $documentPage > 1 => 'documents.no_page_results',
            $filterQuery !== [] => 'documents.no_matches',
            $showFolders => 'documents.no_groups',
            $showGroupFiles => 'documents.no_group_files',
            $selectedFolder !== null => 'documents.no_folder_files',
            default => 'documents.no_shared',
        }; ?>
        <p class="documents-empty"><?= $tr($emptyMessage) ?></p>
    <?php elseif ($showFolders): ?>
        <ul class="documents-list" role="list">
            <?php foreach ($groups as $group): ?>
                <li><a class="documents-row documents-folder"
                       href="<?= $escape($documentsUrl(['group' => $group['id']] + $filterQuery)) ?>">
                    <span class="documents-kind"><i class="fa-solid fa-folder" aria-hidden="true"></i></span>
                    <strong><?= $escape($group['name']) ?></strong>
                    <span class="documents-meta"><?= $tr('documents.file_count', ['count' => (string)$group['file_count']]) ?></span>
                </a></li>
            <?php endforeach; ?>
        </ul>
    <?php else: ?>
        <div class="documents-file-list">
        <?php if ($sharedFiles): ?>
            <form id="documents-batch-form" method="post" action="<?= $escape(base_path('/documents/batch')) ?>" hidden>
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="source_folder" value="<?= (int)$folderId ?>">
                <input type="hidden" name="folder" value="">
            </form>
            <div class="documents-selection-control documents-batch-actions">
                <label><input type="checkbox" data-documents-select-all> <?= $tr('documents.select_all') ?></label>
                <?php if ($canMoveSelection): ?>
                    <button class="documents-button" type="button" data-batch-action="move" disabled
                            data-batch-dialog="documents-batch-move-dialog" aria-haspopup="dialog"
                            aria-label="<?= $tr('documents.move_selected') ?>" title="<?= $tr('documents.move_selected') ?>">
                        <i class="fa-solid fa-file-export" aria-hidden="true"></i>
                    </button>
                <?php endif; ?>
                <button class="documents-button" type="submit" form="documents-batch-form" name="action" value="download"
                        data-batch-action="download" disabled
                        aria-label="<?= $tr('documents.download_selected') ?>" title="<?= $tr('documents.download_selected') ?>">
                    <i class="fa-solid fa-download" aria-hidden="true"></i>
                </button>
                <?php if (in_array(true, array_column($files, 'can_delete'), true)): ?>
                    <button class="documents-button documents-danger" type="button" data-batch-action="delete" disabled
                            data-batch-dialog="documents-batch-delete-dialog" aria-haspopup="dialog"
                            aria-label="<?= $tr('documents.delete_selected') ?>" title="<?= $tr('documents.delete_selected') ?>">
                        <i class="fa-solid fa-trash" aria-hidden="true"></i>
                    </button>
                <?php endif; ?>
                <span class="documents-meta" data-documents-selection-count role="status"></span>
            </div>
        <?php endif; ?>
        <ul class="documents-list" role="list">
            <?php foreach ($files as $file): ?>
                <?php $displayName = $file['display_name'] ?? null; $label = $displayName ?? $file['name']; $fileExtension = $extension($file); ?>
                <li class="documents-row<?= $sharedFiles ? ' documents-selectable-row' : '' ?>"<?php if ($canMoveSelection && !empty($file['can_move'])): ?>
                    data-document-drag="<?= $escape($file['id']) ?>" draggable="true"<?php endif; ?>>
                    <?php if ($sharedFiles): ?>
                        <input class="documents-selection-control" type="checkbox" form="documents-batch-form" name="documents[]" value="<?= $escape($file['id']) ?>"
                               data-document-select data-can-move="<?= (int)!empty($file['can_move']) ?>" data-can-delete="<?= (int)!empty($file['can_delete']) ?>"
                               aria-label="<?= $tr('documents.select_file', ['name' => $label]) ?>">
                    <?php endif; ?>
                    <span class="documents-kind" aria-hidden="true" data-document-tone="<?= Documents::fileTone($fileExtension) ?>"><?= $escape(strtoupper($fileExtension)) ?></span>
                    <div class="documents-file-info">
                        <?php if (!empty($file['preview_url'])): ?>
                            <a class="documents-file-name" href="<?= $escape($file['preview_url']) ?>" target="_blank" rel="noopener" draggable="false"
                               aria-label="<?= $tr('documents.preview_file', ['name' => $label]) ?>"><?= $escape($label) ?></a>
                        <?php else: ?>
                            <span class="documents-file-name"><?= $escape($label) ?></span>
                        <?php endif; ?>
                        <?php if ($displayName !== null): ?>
                            <div class="documents-original-name">(<?= $escape($file['name']) ?>)</div>
                        <?php endif; ?>
                        <div class="documents-meta documents-file-meta">
                            <span><?= $escape($file['owner_name'] ?: $locale->text('documents.unknown_author')) ?></span>
                            <time datetime="<?= $escape($file['created_at']) ?>"><?= $escape($date($file['created_at'])) ?></time>
                            <span><?= $escape($size($file['size'])) ?></span>
                            <?php if (!empty($file['expires_at'])): ?>
                                <span><?= $tr('documents.expires_at', ['time' => $date($file['expires_at'])]) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="documents-file-actions">
                        <?php if (!$showGroups && !empty($file['can_move'])): ?>
                            <button type="button" class="documents-button documents-rename" data-document-rename="<?= $escape($file['id']) ?>"
                                    data-original-name="<?= $escape($file['name']) ?>" data-display-name="<?= $escape($displayName ?? '') ?>"
                                    aria-haspopup="dialog" aria-controls="documents-rename-dialog"
                                    aria-label="<?= $tr('documents.rename_file', ['name' => $label]) ?>"
                                    title="<?= $tr('documents.rename_file', ['name' => $label]) ?>">
                                <i class="fa-solid fa-pen" aria-hidden="true"></i>
                            </button>
                        <?php endif; ?>
                        <?php if (!$showGroups && $folders !== [] && !empty($file['can_move'])): ?>
                            <button type="button" class="documents-button documents-move" data-document-move="<?= $escape($file['id']) ?>"
                                    data-document-name="<?= $escape($label) ?>" aria-haspopup="dialog" aria-controls="documents-move-dialog"
                                    aria-label="<?= $tr('documents.move_file', ['name' => $label]) ?>"
                                    title="<?= $tr('documents.move_file', ['name' => $label]) ?>">
                                <i class="fa-solid fa-file-export" aria-hidden="true"></i>
                            </button>
                        <?php endif; ?>
                        <a class="documents-button documents-download" download="<?= $escape($file['name']) ?>" href="<?= $escape($file['download_url']) ?>"
                           aria-label="<?= $tr('documents.download_file', ['name' => $file['name']]) ?>"
                           title="<?= $tr('documents.download_file', ['name' => $file['name']]) ?>">
                            <i class="fa-solid fa-download" aria-hidden="true"></i>
                        </a>
                        <?php if (!empty($file['message_url'])): ?>
                            <a class="documents-button" href="<?= $escape($file['message_url']) ?>"><?= $tr('documents.open_message') ?></a>
                        <?php endif; ?>
                        <?php if (!empty($file['can_delete'])): ?>
                            <details>
                                <summary class="documents-button" aria-label="<?= $tr('documents.delete_file', ['name' => $file['name']]) ?>">
                                    <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                </summary>
                                <form class="documents-delete-form" method="post" action="<?= $escape(base_path('/documents/' . rawurlencode($file['id']) . '/delete')) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                                    <?php if ($selectedFolder !== null): ?>
                                        <input type="hidden" name="source_folder" value="<?= (int)$folderId ?>">
                                    <?php endif; ?>
                                    <p><?= $tr('documents.confirm_delete') ?></p>
                                    <button type="submit" class="documents-button documents-danger"><?= $tr('ui.delete') ?></button>
                                </form>
                            </details>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
        </div>
    <?php endif; ?>
    <?php if ($documentPage > 1 || $documentHasMore): ?>
        <nav class="documents-pagination" aria-label="<?= $tr('documents.pagination') ?>">
            <?php if ($documentPage > 1): ?>
                <a class="documents-button" rel="prev" href="<?= $escape($documentsUrl($pageQuery + ['page' => $documentPage - 1])) ?>"><?= $tr('documents.previous_page') ?></a>
            <?php endif; ?>
            <span class="documents-meta" aria-current="page"><?= $tr('documents.page_number', ['page' => $documentPage]) ?></span>
            <?php if ($documentHasMore): ?>
                <a class="documents-button" rel="next" href="<?= $escape($documentsUrl($pageQuery + ['page' => $documentPage + 1])) ?>"><?= $tr('documents.next_page') ?></a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
    <?php if ($canColorFolders): ?>
        <dialog id="documents-folder-color-dialog" class="documents-move-dialog" aria-labelledby="documents-folder-color-title">
            <h2 id="documents-folder-color-title"><?= $tr('documents.change_folder_color') ?></h2>
            <p data-folder-color-name></p>
            <form method="post" action="<?= $escape(base_path('/documents/folder/color')) ?>">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="folder" value="">
                <input type="hidden" name="source_folder" value="<?= (int)$folderId ?>">
                <fieldset class="documents-palette" aria-label="<?= $tr('documents.folder_palette') ?>">
                    <?php foreach (Documents::FOLDER_COLORS as $color): ?>
                        <label class="documents-palette-option">
                            <input type="radio" name="color" value="<?= $color ?>" required>
                            <i class="fa-solid fa-folder documents-swatch" data-document-tone="<?= $color ?>" aria-hidden="true"></i>
                            <span><?= $tr('documents.color_' . $color) ?></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <div class="documents-dialog-actions">
                    <button class="documents-button" type="button" data-folder-color-cancel><?= $tr('ui.cancel') ?></button>
                    <button class="documents-button documents-primary" type="submit"><?= $tr('ui.save') ?></button>
                </div>
            </form>
        </dialog>
    <?php endif; ?>
    <?php if ($canRename): ?>
        <dialog id="documents-rename-dialog" class="documents-move-dialog" aria-labelledby="documents-rename-title">
            <h2 id="documents-rename-title"><?= $tr('documents.rename_title') ?></h2>
            <p data-document-rename-original></p>
            <form method="post" action="<?= $escape(base_path('/documents/rename')) ?>">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="document" value="">
                <input type="hidden" name="source_folder" value="<?= (int)$folderId ?>">
                <label for="documents-display-name"><?= $tr('documents.display_name') ?></label>
                <input type="text" id="documents-display-name" name="display_name"
                       maxlength="<?= 2 * \Causette\Storage\Documents::DISPLAY_NAME_LIMIT ?>" aria-describedby="documents-display-name-hint" autofocus>
                <p id="documents-display-name-hint"><?= $tr('documents.display_name_hint') ?></p>
                <div class="documents-dialog-actions">
                    <button class="documents-button" type="button" data-document-rename-cancel><?= $tr('ui.cancel') ?></button>
                    <button class="documents-button documents-primary" type="submit"><?= $tr('ui.save') ?></button>
                </div>
            </form>
        </dialog>
    <?php endif; ?>
    <?php if (!$showGroups && $folders !== []): ?>
        <dialog id="documents-move-dialog" class="documents-move-dialog" aria-labelledby="documents-move-title">
            <h2 id="documents-move-title"><?= $tr('documents.move_title') ?></h2>
            <p data-document-move-name></p>
            <form method="post" action="<?= $escape(base_path('/documents/move')) ?>">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="document" value="">
                <input type="hidden" name="source_folder" value="<?= (int)$folderId ?>">
                <label for="documents-move-destination"><?= $tr('documents.destination') ?></label>
                <select id="documents-move-destination" name="folder" required autofocus>
                    <option value="" selected disabled><?= $tr('documents.choose_destination') ?></option>
                    <?php if ($selectedFolder !== null): ?>
                        <option value="0"><?= $tr('documents.root') ?></option>
                    <?php endif; ?>
                    <?php foreach ($folders as $folder): ?>
                        <?php if ($folder['id'] !== $folderId): ?>
                            <option value="<?= (int)$folder['id'] ?>"><?= $escape($folder['name']) ?></option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
                <div class="documents-dialog-actions">
                    <button class="documents-button" type="button" data-document-move-cancel><?= $tr('ui.cancel') ?></button>
                    <button class="documents-button documents-primary" type="submit"><?= $tr('documents.move') ?></button>
                </div>
            </form>
        </dialog>
    <?php endif; ?>
    <?php if ($canMoveSelection): ?>
        <dialog id="documents-batch-move-dialog" class="documents-move-dialog" aria-labelledby="documents-batch-move-title">
            <h2 id="documents-batch-move-title"><?= $tr('documents.move_selected') ?></h2>
            <label for="documents-batch-destination"><?= $tr('documents.destination') ?></label>
            <select id="documents-batch-destination" data-batch-destination autofocus>
                <option value="" selected disabled><?= $tr('documents.choose_destination') ?></option>
                <?php if ($selectedFolder !== null): ?>
                    <option value="0"><?= $tr('documents.root') ?></option>
                <?php endif; ?>
                <?php foreach ($otherFolders as $folder): ?>
                    <option value="<?= (int)$folder['id'] ?>"><?= $escape($folder['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="documents-dialog-actions">
                <button class="documents-button" type="button" data-batch-cancel><?= $tr('ui.cancel') ?></button>
                <button class="documents-button documents-primary" type="submit" form="documents-batch-form" name="action" value="move"
                        data-batch-move-confirm disabled><?= $tr('documents.move') ?></button>
            </div>
        </dialog>
    <?php endif; ?>
    <?php if ($sharedFiles && in_array(true, array_column($files, 'can_delete'), true)): ?>
        <dialog id="documents-batch-delete-dialog" class="documents-move-dialog" aria-labelledby="documents-batch-delete-title">
            <h2 id="documents-batch-delete-title"><?= $tr('documents.delete_selected') ?></h2>
            <p><?= $tr('documents.confirm_delete_selected') ?></p>
            <div class="documents-dialog-actions">
                <button class="documents-button" type="button" data-batch-cancel autofocus><?= $tr('ui.cancel') ?></button>
                <button class="documents-button documents-danger" type="submit" form="documents-batch-form" name="action" value="delete"><?= $tr('ui.delete') ?></button>
            </div>
        </dialog>
    <?php endif; ?>
</section>
