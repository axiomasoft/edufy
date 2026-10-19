<?php

declare(strict_types=1);

namespace Files\Presentation\Http;

use Edufy\Wire\Server\CredentialStore;
use Files\Application\Uploads\AcceptBytes;
use Files\Application\Uploads\UploadRejected;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/** Separate byte intake. Authenticated with the same service bearer. Bytes are written only onto the files disk. */
final class UploadBytesController extends Controller
{
    public function __construct(
        private readonly CredentialStore $credentials,
        private readonly AcceptBytes $bytes,
    ) {}

    public function __invoke(Request $request, string $upload): Response
    {
        $caller = $this->credentials->authenticate($request->header('Authorization'));
        if ($caller === null) {
            return new Response('', 401);
        }
        if (! $caller->may('files.uploads.create')) {
            return new Response('', 403);
        }
        try {
            $this->bytes->execute(uploadId: $upload, bytes: $request->getContent(), callerService: $caller->service);
        } catch (UploadRejected $e) {
            $status = match ($e->reason) {
                'missing', 'expired' => 404,
                'immutable' => 409,
                default => 422,
            };

            return new Response('', $status);
        }

        return new Response('', 204);
    }
}
