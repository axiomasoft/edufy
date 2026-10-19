<?php

declare(strict_types=1);

namespace Files\Presentation\Http;

use Edufy\Wire\Server\CredentialStore;
use Files\Application\Downloads\DownloadDenied;
use Files\Application\Downloads\ServeReceipt;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/** Serves bytes only after the same owner, verdict, expiry, and receipt checks as authorize. */
final class DownloadBytesController extends Controller
{
    public function __construct(
        private readonly CredentialStore $credentials,
        private readonly ServeReceipt $receipts,
    ) {}

    public function __invoke(Request $request, string $receipt): Response
    {
        $caller = $this->credentials->authenticate($request->header('Authorization'));
        if ($caller === null) {
            return new Response('', 401);
        }
        if (! $caller->may('files.downloads.authorize')) {
            return new Response('', 403);
        }
        $principal = $request->header('X-Actor-Credential');
        try {
            $bytes = $this->receipts->execute(
                receiptId: $receipt,
                callerService: $caller->service,
                principal: is_string($principal) && $principal !== '' ? $principal : null,
            );
        } catch (DownloadDenied) {
            return new Response('', 403);
        }

        return new Response($bytes, 200, ['Content-Type' => 'application/octet-stream']);
    }
}
