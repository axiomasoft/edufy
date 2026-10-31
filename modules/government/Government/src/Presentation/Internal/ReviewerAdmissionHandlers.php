<?php

declare(strict_types=1);

namespace Government\Presentation\Internal;

use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\WireKernel;
use Government\Application\Vetting\ReviewerActorContext;
use Government\Application\Vetting\ReviewerAdmission;
use Government\Application\Vetting\ReviewerCommandRegistry;
use Government\Application\Vetting\ReviewerPreparation;
use Government\Application\Vetting\VettingOwnerReads;
use SensitiveParameter;

final readonly class ReviewerAdmissionHandlers
{
    public function __construct(private ContractCatalog $catalog, private CredentialStore $credentials, private ReviewerAdmission $admission, private ReviewerPreparation $preparation) {}

    public function kernel(#[SensitiveParameter] ?ReviewerActorContext $context): WireKernel
    {
        $handlers = new HandlerRegistry($this->catalog, 'government');
        $initial = $final = null;
        $pending = null;
        $phase = 'authorization';
        $authorize = function (OperationRequest $request) use ($context, &$initial, &$phase): string {
            $phase = 'authorization';
            $initial = $this->admission->observe($request, $context);

            return 'actor:'.$initial['actor']['account_id'];
        };
        $handlers->bind('government.vetting.approve', function (OperationRequest $request) use (&$final) {
            return $this->preparation->approve($request, $final);
        }, $authorize,
            function (OperationRequest $request, string $hash) use (&$pending): void {
                $pending = [$request, $hash];
            }, function (OperationRequest $request) use (&$final): string {
                return $this->preparation->revalidate($request, $final);
            });
        $handlers->bind('government.vetting.approval_status', fn (OperationRequest $request) => $this->preparation->status($request, $context));

        $registry = new ReviewerCommandRegistry(function (callable $run) use ($context, &$initial, &$final, &$pending, &$phase) {
            return app(VettingOwnerReads::class)->run(function () use ($context, &$initial, &$final, &$pending, &$phase): void {
                [$request, $hash] = $pending;
                $final = $this->preparation->prepare($request, $context, $initial, $hash, $phase);
            }, function () use ($run, &$phase) {
                $phase = 'commit';

                return $run();
            }, function () use (&$final): void {
                $this->admission->fresh($final);
            });
        });

        $reporter = null;
        if (getenv('APP_ENV') === 'testing' && getenv('EDUFY_GDET_DIAGNOSTIC') === '1') {
            $reporter = static function (string $event, array $safe) use (&$phase): void {
                if (($safe['operation'] ?? null) !== 'government.vetting.approve'
                    || ! in_array($event, ['wire.handler_failed', 'wire.response_contract_violation'], true)
                    || ! in_array($safe['failure'] ?? null, ['unexpected_exception', 'wire_503', 'response_contract_violation'], true)) {
                    return;
                }
                $failure = $safe['failure'];
                $record = ['event' => 'gdet.owner_failure', 'operation_id' => $safe['operation_id'] ?? null,
                    'operation' => 'government.vetting.approve',
                    'phase' => $failure === 'response_contract_violation' ? 'response_contract' : $phase,
                    'failure' => $failure, 'exception_class' => $safe['exception'] ?? null, 'sqlstate' => $safe['sqlstate'] ?? null];
                if ($failure === 'wire_503') {
                    $record['code'] = $safe['code'];
                    $record['outcome'] = $safe['outcome'];
                }
                @error_log(json_encode($record, JSON_THROW_ON_ERROR));
            };
        }

        return new WireKernel($this->catalog, 'government', $this->credentials, $handlers, $registry, $reporter);
    }
}
