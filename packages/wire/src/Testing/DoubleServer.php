<?php

declare(strict_types=1);

namespace Edufy\Wire\Testing;

use Edufy\Wire\Client\OwnerEndpoint;
use RuntimeException;

/**
 * Serves a ContractDouble over real HTTP (php -S on 127.0.0.1, several workers) so consumer adapters are exercised through their
 * actual HTTP client. Plan (scenario per operation) and idempotency records live in a run-owned directory.
 */
final class DoubleServer
{
    /** @var resource|null */
    private $process = null;

    private int $port = 0;

    private string $credential;

    public function __construct(
        private readonly string $contractsDir,
        private readonly string $owner,
        private readonly string $caller,
        private readonly string $runDir,
        private readonly string $autoload,
    ) {
        $this->credential = 'wire-double-'.bin2hex(random_bytes(24));
    }

    public function start(): self
    {
        is_dir($this->runDir) || mkdir($this->runDir, 0700, true);
        $this->plan([]);
        for ($attempt = 0; $attempt < 5 && $this->process === null; $attempt++) {
            $port = random_int(20000, 60000);
            $env = ['EDUFY_WIRE_CONTRACTS' => $this->contractsDir, 'EDUFY_WIRE_OWNER' => $this->owner, 'EDUFY_WIRE_CALLER' => $this->caller,
                'EDUFY_WIRE_STATE' => $this->runDir, 'EDUFY_WIRE_AUTOLOAD' => $this->autoload, 'EDUFY_WIRE_CREDENTIAL_SHA256' => hash('sha256', $this->credential),
                'PHP_CLI_SERVER_WORKERS' => '4', 'PATH' => (string) getenv('PATH')];
            $cmd = [PHP_BINARY, '-S', "127.0.0.1:{$port}", dirname(__DIR__, 2).'/bin/double-router.php'];
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $this->runDir.'/server.log', 'a'], 2 => ['file', $this->runDir.'/server.log', 'a']], $pipes, null, $env);
            if (! is_resource($proc)) {
                continue;
            }
            for ($i = 0; $i < 1000; $i++) {
                $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
                if ($sock !== false) {
                    fclose($sock);
                    $this->process = $proc;
                    $this->port = $port;
                    break;
                }
                if (! proc_get_status($proc)['running']) {
                    break;
                }
                usleep(5_000);
            }
            if ($this->process === null) {
                proc_terminate($proc);
            }
        }
        if ($this->process === null) {
            throw new RuntimeException('contract double server did not start');
        }

        return $this;
    }

    /** @param array<string, array{scenario: string, data?: array<string, mixed>, delay_ms?: int}> $plan */
    public function plan(array $plan): void
    {
        file_put_contents($this->runDir.'/plan.json.tmp', json_encode($plan, JSON_THROW_ON_ERROR));
        rename($this->runDir.'/plan.json.tmp', $this->runDir.'/plan.json');
    }

    public function endpoint(): OwnerEndpoint
    {
        return new OwnerEndpoint($this->caller, $this->owner, "http://127.0.0.1:{$this->port}", $this->credential, testing: true);
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            $status = proc_get_status($this->process);
            // php -S with workers: terminate the whole process group of the master.
            if ($status['running']) {
                @exec('pkill -TERM -P '.(int) $status['pid']);
                proc_terminate($this->process);
            }
            proc_close($this->process);
            $this->process = null;
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}
