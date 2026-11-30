<?php

declare(strict_types=1);

use Files\Presentation\Http\DocumentStreamGrantController;
use Files\Presentation\Http\DownloadBytesController;
use Files\Presentation\Http\UploadBytesController;
use Files\Presentation\Internal\FilesWireController;
use Illuminate\Support\Facades\Route;

$wire = [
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

Route::post('/internal/v1/uploads/{upload}/bytes', UploadBytesController::class);
Route::get('/internal/v1/downloads/{receipt}', DownloadBytesController::class);

Route::get('/internal/v1/documents/stream/{grantToken}', DocumentStreamGrantController::class)
    ->name('files.documents.stream');
