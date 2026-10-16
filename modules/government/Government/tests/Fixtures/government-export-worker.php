<?php

declare(strict_types=1);

use Edufy\Testing\ServiceWorker;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Government\Application\Ports\Files\StoreGeneratedFile;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Reporting\ContingentExportPublisher;
use Government\Infrastructure\Clients\Files\HttpFilesStoreGeneratedFile;
use Government\Tests\Fixtures\ExportSettings;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\HandlerStack;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 5);
require $root.'/apps/government/vendor/autoload.php';
ServiceWorker::boot(['Government\\Tests\\' => $root.'/modules/government/Government/tests']);
if (DB::selectOne('SELECT session_user AS login')->login !== 'government_runtime') {
    throw new RuntimeException('Export worker requires government_runtime.');
}
app()->instance(SettingsPort::class, new ExportSettings);
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$real = app(StoreGeneratedFile::class);
$cut = $input['cut'] ?? null;
if (is_string($cut) && str_starts_with($cut, 'lost_')) {
    $phase = substr($cut, 5);
    // Real owner mutation/query completes, then transport discards the response before WireClient sees it.
    $stack = HandlerStack::create();
    $stack->push(fn ($handler) => function ($request, array $options) use ($handler, $phase) {
        return $handler($request, $options)->then(function ($response) use ($request, $phase) {
            $path = $request->getUri()->getPath();
            $matches = match ($phase) {
                'upload' => str_ends_with($path, '/uploads/create'),
                'bytes' => str_ends_with($path, '/bytes'),
                'scan' => str_ends_with($path, '/scans/status'),
                'attach' => str_ends_with($path, '/attach-file/attach'),
            };
            if ($matches) {
                throw new TransferException('Explicit F11 lost-response transport fixture.');
            }

            return $response;
        });
    });
    $client = new WireClient(new ContractCatalog($root.'/contracts'), new OwnerEndpoint('government', 'files', getenv('GOVERNMENT_FILES_URL'), getenv('GOVERNMENT_FILES_CREDENTIAL'), true),
        WireClient::BUDGETS, new Client(['handler' => $stack, 'http_errors' => false]));
    $real = new HttpFilesStoreGeneratedFile($client, fn (string $school, string $purpose, ?string $actor): CallContext => new CallContext(
        CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'files', 'id' => $school, 'purpose' => $purpose], $actor));
    app()->instance(StoreGeneratedFile::class, $real);
    $cut = null;
}
if ($cut !== null) {
    app()->instance(StoreGeneratedFile::class, new class($real, $cut) implements StoreGeneratedFile
    {
        public function __construct(private StoreGeneratedFile $real, private string $cut) {}

        private function after(string $phase): void
        {
            if ($this->cut === 'pause_'.$phase) {
                echo "F11 paused\n";
                flush();
                posix_kill(getmypid(), SIGSTOP);
            }
            if ($this->cut === $phase) {
                posix_kill(getmypid(), SIGKILL);
            }
        }

        public function create(string $schoolId, string $purpose, string $contentType, string $sha256, int $sizeBytes, string $operationId): string
        {
            $id = $this->real->create($schoolId, $purpose, $contentType, $sha256, $sizeBytes, $operationId);
            $this->after('upload');

            return $id;
        }

        public function write(string $fileId, string $bytes): void
        {
            $this->real->write($fileId, $bytes);
            $this->after('bytes');
        }

        public function scan(string $schoolId, string $fileId, string $operationId): array
        {
            $scan = $this->real->scan($schoolId, $fileId, $operationId);
            $this->after('scan');

            return $scan;
        }

        public function attach(string $schoolId, string $fileId, string $attachableType, string $attachableId, string $actorCredential, string $operationId): void
        {
            $this->real->attach($schoolId, $fileId, $attachableType, $attachableId, $actorCredential, $operationId);
            $this->after('attach');
        }
    });
}
try {
    $export = app(ContingentExportPublisher::class)->publish($input['school'], $input['account'], $input['ministry'], $input['credential'], $input['key']);
    echo json_encode(['id' => $export->id, 'phase' => $export->phase, 'file' => $export->file_id], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}
