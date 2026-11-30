<?php

declare(strict_types=1);

namespace Files\Presentation\Http;

use Closure;
use Edufy\Wire\Server\CredentialStore;
use Files\Application\Downloads\DownloadDenied;
use Files\Application\Downloads\ServeReceipt;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Serves bytes only after the same owner, verdict, expiry, and receipt checks as authorize. */
final class DownloadBytesController extends Controller
{
    private const string CACHE_CONTROL = 'private, no-store';

    public function __construct(
        private readonly CredentialStore $credentials,
        private readonly ServeReceipt $receipts,
    ) {}

    public function __invoke(Request $request, string $receipt): Response
    {
        $caller = $this->credentials->authenticate($request->header('Authorization'));
        if ($caller === null) {
            return new Response('', 401, ['Cache-Control' => self::CACHE_CONTROL]);
        }
        if (! $caller->may('files.downloads.authorize')) {
            return new Response('', 403, ['Cache-Control' => self::CACHE_CONTROL]);
        }
        $principal = $request->header('X-Actor-Credential');
        try {
            $download = $this->receipts->authorizeForDelivery(
                receiptId: $receipt,
                callerService: $caller->service,
                principal: is_string($principal) && $principal !== '' ? $principal : null,
            );
        } catch (DownloadDenied $error) {
            return new Response($error->reason === 'file_scan_not_clean' ? $error->reason : '', 403, ['Cache-Control' => self::CACHE_CONTROL]);
        }

        $headers = [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) $download->sizeBytes,
            'Cache-Control' => self::CACHE_CONTROL,
            'X-Content-Type-Options' => 'nosniff',
            'X-Accel-Buffering' => 'no',
        ];
        $accelEnabled = config('files.storage.accel_redirect', false);
        if ($accelEnabled === true && $download->localAccelPath !== null) {
            $encoded = implode('/', array_map('rawurlencode', explode('/', $download->localAccelPath)));
            $prefix = rtrim((string) config('files.storage.accel_prefix', '/_internal_files'), '/');

            return new Response('', 200, $headers + ['X-Accel-Redirect' => $prefix.'/'.$encoded]);
        }

        $openStream = fn () => $this->receipts->openStream($download);
        try {
            $stream = $openStream();
        } catch (DownloadDenied $error) {
            return new Response($error->reason, 403, ['Cache-Control' => self::CACHE_CONTROL]);
        }

        $send = static function () use ($stream): void {
            $out = null;
            try {
                $out = fopen('php://output', 'wb');
                if (is_resource($out)) {
                    stream_copy_to_stream($stream, $out);
                }
            } finally {
                if (is_resource($out)) {
                    fclose($out);
                }
                fclose($stream);
            }
        };

        return new class($send, $headers, $openStream) extends StreamedResponse
        {
            /**
             * @param  array<string, string>  $headers
             * @param  Closure(): resource  $openStream
             */
            public function __construct(Closure $send, array $headers, private readonly Closure $openStream)
            {
                parent::__construct($send, 200, $headers);
            }

            // In-process callers can read the body independently of HTTP delivery.
            public function getContent(): string|false
            {
                if ($this->streamed) {
                    return false;
                }

                $stream = ($this->openStream)();
                try {
                    return stream_get_contents($stream);
                } finally {
                    fclose($stream);
                }
            }
        };
    }
}
