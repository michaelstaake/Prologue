<?php

declare(strict_types=1);

require_once __DIR__ . '/../public_html/app/core/DisplayPreferences.php';

use Causette\Localization\Locale;

function base_url(string $path): string
{
    return 'https://causette.test/subfolder' . $path;
}

function base_path(string $path): string
{
    return '/subfolder' . $path;
}

function flash_get(string $key): null
{
    return null;
}

function renderDocuments(string $language, array $query): string
{
    Locale::initializeForAccount($language, '');
    $documentQuery = $query['q'] ?? '';
    $documentType = $query['type'] ?? '';
    $documentGroup = $query['group'] ?? '';
    $documentPage = $query['page'] ?? 1;
    $documentHasMore = $query['more'] ?? false;
    $folderId = $query['folder'] ?? null;
    $folders = [
        ['id' => 7, 'name' => '<Design & Planning>', 'color' => 'violet', 'can_manage' => true],
        ['id' => 8, 'name' => 'Archive', 'color' => 'default', 'can_manage' => false],
    ];
    $csrf = 'synthetic-token';
    $allowedExtensions = ['pdf', 'png'];
    $maxFileSizeBytes = 10485760;
    $maxUploadFiles = 10;
    $maxUploadBatchBytes = 134217728;
    $base = [
        'name' => '<draft>.pdf',
        'size' => 1024,
        'created_at' => '2026-01-03T11:00:00Z',
        'owner_name' => '<owner>',
    ];
    $documents = [
        $base + [
            'id' => '19abcdef19abcdef19abcdef19abcdef',
            'download_url' => '/subfolder/documents/19abcdef19abcdef19abcdef19abcdef/download',
            'preview_url' => '/subfolder/documents/19abcdef19abcdef19abcdef19abcdef/download?preview=1',
            'can_delete' => true,
            'can_move' => true,
            'display_name' => '<Review & approval>',
        ],
    ];
    if ($documentType === '') {
        $documents[] = ['name' => 'team.zip'] + $base + ['id' => '20abcdef20abcdef20abcdef20abcdef', 'download_url' => '/subfolder/documents/20abcdef20abcdef20abcdef20abcdef/download', 'can_delete' => false];
    }
    $groups = match ($documentGroup) {
        'all' => [['id' => 42, 'name' => '<Research>', 'file_count' => 14, 'files' => []]],
        '42' => [['id' => 42, 'name' => '<Research>', 'files' => [
            ['name' => 'Minutes.pdf'] + $base + [
                'download_url' => '/subfolder/documents/group-attachment/10/download?download=1',
                'preview_url' => '/subfolder/documents/group-attachment/10/download?preview=1',
                'message_url' => '/subfolder/c/group?msg=15',
            ],
        ]]],
        default => [],
    };

    ob_start();
    require __DIR__ . '/../public_html/app/views/documents.php';
    return ob_get_clean();
}

function check(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

if (in_array('--render', $argv, true)) {
    echo renderDocuments('fr', []);
    exit;
}

$shared = renderDocuments('fr', ['type' => 'pdf', 'q' => 'DRAFT']);
check(str_contains($shared, 'Fichiers partagés') && str_contains($shared, 'Tous les types'), 'French navigation is localized.');
check(str_contains($shared, '&lt;draft&gt;.pdf') && !str_contains($shared, '<draft>'), 'Untrusted names remain text.');
check(str_contains($shared, '<option value="pdf" selected>PDF</option>'), 'The server-normalized type remains selected.');
check(str_contains($shared, 'action="/subfolder/documents/19abcdef19abcdef19abcdef19abcdef/delete"'), 'The owner can delete a file using its opaque ID and the mounted POST path.');
check(str_contains($shared, 'action="/subfolder/documents/upload"'), 'The file-picker works with a mounted native POST.');
check(str_contains($shared, 'name="file[]" multiple required'), 'The native picker allows multiple files in a single form.');
check(str_contains($shared, 'action="/subfolder/documents/batch"')
    && str_contains($shared, 'name="documents[]"')
    && str_contains($shared, 'data-batch-action="download"')
    && str_contains($shared, 'data-batch-dialog="documents-batch-delete-dialog"'),
    'Shared files support one mounted batch form, selection, and a delete confirmation dialog.');
check(str_contains($shared, 'data-documents-select-all> Tout sélectionner</label>'),
    'The file list select-all control has a short French label.');
check(preg_match('~<div class="documents-file-list">.*?data-documents-select-all.*?<ul class="documents-list"~s', $shared) === 1,
    'Selection controls share a container with file rows and sit outside the folder list.');
foreach (['move' => 'file-export', 'download' => 'download', 'delete' => 'trash'] as $action => $icon) {
    check(preg_match('~data-batch-action="' . $action . '"[^>]*>\s*<i class="fa-solid fa-' . $icon . '" aria-hidden="true"></i>\s*</button>~', $shared) === 1,
        'Each batch action uses the matching file action icon.');
}
check(str_contains($shared, 'data-document-drop-folder="7"')
    && str_contains($shared, 'data-document-drag="19abcdef19abcdef19abcdef19abcdef"'),
    'A movable document can be dragged onto a shared folder.');
check(preg_match('~<progress id="documents-upload-progress"[^>]+\bhidden\b[^>]+aria-label="[^"]+"[^>]*>~', $shared) === 1,
    'Uploads have a hidden, labeled progress indicator.');
check(preg_match('~<progress id="documents-upload-progress"[^>]*\bvalue=~', $shared) === 0,
    'The native upload progress is indeterminate.');
check(str_contains($shared, 'name="ephemeral" value="1">') && str_contains($shared, 'name="allow_member_delete" value="1">'), 'The deposit options default to unchecked.');
check(str_contains($shared, 'name="expiration"') && preg_match('/<option value="month" selected>/', $shared) === 1,
    'Checking Expiration offers the one-month default.');
foreach (['day', 'week', 'month', 'year'] as $duration) {
    check(str_contains($shared, '<option value="' . $duration . '"'), 'The expiration menu contains ' . $duration . '.');
}
check(preg_match('~class="documents-file-name"[^>]+preview=1[^>]+target="_blank"~', $shared) === 1,
    'A previewable shared file opens in a new tab.');
check(preg_match('~class="[^"]*documents-download[^>]+>.*?</a>\s*<details>\s*<summary[^>]+>\s*<i class="fa-solid fa-trash"~s', $shared) === 1,
    'The shared download icon is directly before Delete.');
$allShared = renderDocuments('en', []);
check(str_contains($allShared, 'data-document-tone="rose">PDF</span>')
    && str_contains($allShared, 'data-document-tone="amber">ZIP</span>'), 'File badges distinguish PDF and archive formats.');
check(str_contains($allShared, 'data-document-tone="violet"')
    && str_contains($allShared, 'data-folder-color-edit="7"')
    && !str_contains($allShared, 'data-folder-color-edit="8"'), 'Only the manageable folder has a color action.');
check(str_contains($allShared, 'action="/subfolder/documents/folder/color"')
    && preg_match('~name="color" value="violet"~', $allShared) === 1, 'The mounted palette submits an allowlisted color.');
check(preg_match('~<span class="documents-file-name">team\.zip</span>~', $allShared) === 1
    && preg_match('~class="[^"]*documents-download[^>]+download="team\.zip"~', $allShared) === 1,
    'An archive has a download action without a preview target.');
check(str_contains($allShared, 'action="/subfolder/documents/folder/create"'), 'Shared files at the root offer a mounted folder creation form.');
check(str_contains($allShared, '&lt;Design &amp; Planning&gt;') && !str_contains($allShared, '<Design & Planning>'), 'Folder names are rendered as text.');
check(preg_match('~<button[^>]+data-document-move="19abcdef19abcdef19abcdef19abcdef"[^>]*>.*?</button>\s*<a class="documents-button documents-download"~s', $allShared) === 1,
    'Move precedes Download for a movable file.');
check(!str_contains($allShared, 'data-document-move="20abcdef20abcdef20abcdef20abcdef"'), 'A document without move permission has no move button.');
check(str_contains($allShared, 'action="/subfolder/documents/move"'), 'The shared move dialog submits to the mounted POST path.');
check(preg_match('~class="documents-file-name"[^>]+>&lt;Review &amp; approval&gt;</a>\s*<div class="documents-original-name">\(&lt;draft&gt;\.pdf\)</div>~', $allShared) === 1,
    'The optional name is the escaped preview label and the original filename appears in parentheses directly below.');
check(!str_contains($allShared, '<Review & approval>') && str_contains($allShared, 'download="&lt;draft&gt;.pdf"'),
    'A display name neither injects markup nor overrides the downloaded filename.');
check(preg_match('~<button[^>]+data-document-rename="19abcdef19abcdef19abcdef19abcdef"[^>]*>.*?</button>\s*<button[^>]+data-document-move=~s', $allShared) === 1,
    'Rename appears immediately before Move for a document its owner can organize.');
check(!str_contains($allShared, 'data-document-rename="20abcdef20abcdef20abcdef20abcdef"')
    && !str_contains($allShared, '(team.zip)'), 'An unowned, unnamed document has neither a rename control nor a duplicate filename.');
check(str_contains($allShared, 'action="/subfolder/documents/rename"'), 'The rename dialog submits to the mounted POST path.');
check(!str_contains(preg_replace('~.*?id="documents-upload-form"(.*?)</form>.*~s', '$1', $allShared), 'name="folder"'), 'The upload form sends no destination.');

$customFolder = renderDocuments('en', ['folder' => 7, 'q' => 'DRAFT', 'more' => true]);
check(str_contains($customFolder, 'data-folder-color-edit="7"'), 'The folder header also exposes the palette.');
check(str_contains($customFolder, 'folder=7&amp;q=DRAFT&amp;page=2'), 'The next shared file page preserves the current folder.');
check(str_contains($customFolder, 'type="hidden" name="folder" value="7"'), 'The filter retains the shared folder.');
check(str_contains($customFolder, 'action="/subfolder/documents/folder/delete"'), 'A deletable folder offers a mounted POST form.');
check(!str_contains($customFolder, 'action="/subfolder/documents/folder/create"'), 'Folders can only be created at the root.');
check(str_contains($customFolder, '<option value="0">Root</option>') && !str_contains($customFolder, '<option value="7">'),
    'Move offers the root and excludes the open folder.');
$otherFolder = renderDocuments('en', ['folder' => 8]);
check(!str_contains($otherFolder, 'action="/subfolder/documents/folder/delete"'), 'A folder without delete permission has no delete form.');

$folders = renderDocuments('en', ['group' => 'all', 'q' => 'MINUTES', 'more' => true]);
check(str_contains($folders, '&lt;Research&gt;') && !str_contains($folders, '<Research>'), 'The group name is escaped.');
check(str_contains($folders, 'group=42&amp;q=MINUTES'), 'A group folder retains the search filter.');
check(str_contains($folders, 'Files: 14'), 'The folder uses the server file count without requiring a list of all its files.');
check(str_contains($folders, 'group=all&amp;q=MINUTES&amp;page=2'), 'The next folder page preserves the current filter.');

$group = renderDocuments('en', ['group' => '42', 'q' => 'MINUTES', 'type' => 'pdf', 'page' => 3, 'more' => true]);
check(str_contains($group, 'href="/subfolder/documents/group-attachment/10/download?preview=1"'), 'The group filename links to the protected preview.');
check(preg_match('~class="[^"]*documents-download[^>]+download\?download=1"[^>]*>.*?</a>\s*<a class="documents-button" href="/subfolder/c/group\?msg=15"~s', $group) === 1,
    'The protected group download icon is directly before View message.');
check(!str_contains($group, '/delete"'), 'Group attachments have no document deletion control.');
check(!str_contains($group, 'data-document-move=') && !str_contains($group, '/documents/folder/create'),
    'Group attachments cannot be moved or placed in shared folders.');
check(!str_contains($group, 'data-document-rename='), 'Group attachments keep their existing document actions.');
check(str_contains($group, 'group=42&amp;q=MINUTES&amp;type=pdf&amp;page=2'), 'The previous page preserves the folder and both filters.');
check(str_contains($group, 'group=42&amp;q=MINUTES&amp;type=pdf&amp;page=4'), 'The next page preserves the folder and both filters.');
check(str_contains($group, 'group=all&amp;q=MINUTES&amp;type=pdf'), 'Returning to folders preserves both filters.');
echo "Document views, routing, filters and localization verified.\n";
