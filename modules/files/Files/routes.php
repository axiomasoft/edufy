<?php

declare(strict_types=1);

use Files\Presentation\Http\DocumentStreamGrantController;
use Files\Presentation\Http\DownloadBytesController;
use Files\Presentation\Http\UploadBytesController;
use Files\Presentation\Internal\CommerceAssetsGrantHandler;
use Files\Presentation\Internal\DocumentVaultHandlers;
use Files\Presentation\Internal\FilesWireController;
use Illuminate\Support\Facades\Route;

$wire = [
    '/internal/v1/document-uploads/init',
    '/internal/v1/documents/store-immutable',
    '/internal/v1/documents/issue-read-grant',
    '/internal/v1/documents/apply-legal-hold',
    '/internal/v1/documents/verify-integrity',
    '/internal/v1/drive-nodes/list',
    '/internal/v1/crm-vault/ensure-folder',
    '/internal/v1/uploads/create',
    '/internal/v1/attachments/prepare',
    '/internal/v1/attachments/status',
    '/internal/v1/downloads/authorize',
    '/internal/v1/references/visibility',
    '/internal/v1/attach-file/attach',
    '/internal/v1/replace-attachments/replace',
    '/internal/v1/archive-attachments/archive',
    '/internal/v1/archive-attachments/archive-file-if-archived',
    '/internal/v1/archive-attachments/release-expired',
    '/internal/v1/has-attachment/has-attachment',
];

foreach ($wire as $path) {
    Route::post($path, FilesWireController::class);
}

Route::post('/internal/v1/commerce-assets/issue-read-grant', CommerceAssetsGrantHandler::class);

Route::post('/internal/v1/uploads/{upload}/bytes', UploadBytesController::class);
Route::get('/internal/v1/downloads/{receipt}', DownloadBytesController::class);

Route::get('/internal/v1/documents/stream/{grantToken}', DocumentStreamGrantController::class)
    ->name('files.documents.stream');

Route::match(['POST', 'PATCH'], '/internal/v1/document-uploads/{stagedUploadId}/chunks', [DocumentVaultHandlers::class, 'chunk'])
    ->whereUuid('stagedUploadId')->name('files.document-uploads.chunks');
Route::post('/internal/v1/document-uploads/{stagedUploadId}/complete', [DocumentVaultHandlers::class, 'complete'])
    ->whereUuid('stagedUploadId')->name('files.document-uploads.complete');
Route::get('/internal/v1/document-vault/stream/{grantToken}', [DocumentVaultHandlers::class, 'stream'])
    ->name('files.document-vault.stream');
Route::get('/internal/v1/commerce-assets/stream/{grantToken}', [DocumentVaultHandlers::class, 'commerceStream'])
    ->name('files.commerce-assets.stream');
