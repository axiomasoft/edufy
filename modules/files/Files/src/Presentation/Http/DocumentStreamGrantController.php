<?php

declare(strict_types=1);

namespace Files\Presentation\Http;

use Edufy\Wire\Server\CredentialStore;
use Files\Application\Permissions\CanonicalActor;
use Files\Infrastructure\Vaulter\EncryptedDocumentStreamGrantService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class DocumentStreamGrantController
{
    public function __construct(
        private CredentialStore $credentials,
        private CanonicalActor $actors,
        private EncryptedDocumentStreamGrantService $grants,
    ) {}

    public function __invoke(Request $request, string $grantToken): Response
    {
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        $caller = $this->credentials->authenticate($request->header('Authorization'));
        if ($caller === null) {
            return new Response('', 401, $headers);
        }
        if (! $caller->may('files.documents.issue_read_grant')) {
            return new Response('', 403, $headers);
        }
        $actor = $this->actors->accountId($request->header('X-Actor-Credential'));
        if ($actor === null) {
            return new Response('', 403, $headers);
        }
        try {
            $download = $this->grants->open($grantToken, $actor, $caller->service);
        } catch (AccessDeniedHttpException) {
            return new Response('', 403, $headers);
        }

        $file = $download['stream'];
        $name = str_replace(['/', '\\'], '_', $file->filename);
        $name = preg_replace('/[\x00-\x1f\x7f]/', '', $name) ?: 'document';

        return new StreamedResponse(static function () use ($file): void {
            try {
                fpassthru($file->stream);
            } finally {
                fclose($file->stream);
            }
        }, 200, $headers + [
            'Content-Type' => $download['mime_type'],
            'Content-Length' => (string) $file->size,
            'Content-Disposition' => HeaderUtils::makeDisposition($download['disposition'], $name, 'document'),
            'Referrer-Policy' => 'no-referrer',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
