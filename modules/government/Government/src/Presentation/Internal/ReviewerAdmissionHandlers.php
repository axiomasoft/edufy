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
        $authorize = function (OperationRequest $request) use ($context, &$initial): string {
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

        $registry = new ReviewerCommandRegistry(function (callable $run) use ($context, &$initial, &$final, &$pending) {
            return app(VettingOwnerReads::class)->run(function () use ($context, &$initial, &$final, &$pending): void {
                [$request, $hash] = $pending;
                $final = $this->preparation->prepare($request, $context, $initial, $hash);
            }, fn () => $run(), function () use (&$final): void {
                ReviewerAdmission::fresh($final);
            });
        });

        return new WireKernel($this->catalog, 'government', $this->credentials, $handlers, $registry);
    }
}
