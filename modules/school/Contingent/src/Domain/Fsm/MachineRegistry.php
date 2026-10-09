<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

/** Eight canonical process topologies; declarations confer no permission to execute.
 * Business Guards, Policies and Actions remain P6.3–P6.6.
 */
final readonly class MachineRegistry
{
    /** @return array<string, array<string, array{from: list<string>, to: list<string>}>> */
    public function topologies(): array
    {
        return [
            'transfer' => [
                'transfer.initiate' => ['from' => ['[*]'], 'to' => ['draft']],
                'transfer.submit' => ['from' => ['draft'], 'to' => ['pending_donor']],
                'transfer.submit_external_donor' => ['from' => ['draft'], 'to' => ['pending_recipient']],
                'transfer.donor_release' => ['from' => ['pending_donor'], 'to' => ['pending_recipient']],
                'transfer.donor_release_outbound' => ['from' => ['pending_donor'], 'to' => ['approved']],
                'transfer.accept' => ['from' => ['pending_recipient'], 'to' => ['approved']],
                'transfer.reject' => ['from' => ['pending_recipient'], 'to' => ['cancelled']],
                'transfer.complete' => ['from' => ['approved'], 'to' => ['completed']],
                'transfer.cancel' => ['from' => ['draft', 'pending_donor', 'pending_recipient', 'approved'], 'to' => ['cancelled']],
            ],
            'expulsion' => [
                'expulsion.request' => ['from' => ['active'], 'to' => ['requested']],
                'expulsion.take_in_review' => ['from' => ['requested'], 'to' => ['in_review']],
                'expulsion.approve' => ['from' => ['in_review'], 'to' => ['approved']],
                'expulsion.finalize' => ['from' => ['approved'], 'to' => ['expelled']],
                'expulsion.cancel' => ['from' => ['requested', 'in_review', 'approved'], 'to' => ['cancelled']],
            ],
            'class_transfer' => [
                'class_transfer.request' => ['from' => ['enrolled'], 'to' => ['requested']],
                'class_transfer.approve' => ['from' => ['requested'], 'to' => ['approved']],
                'class_transfer.execute' => ['from' => ['approved'], 'to' => ['reassigned']],
                'class_transfer.cancel' => ['from' => ['requested', 'approved'], 'to' => ['cancelled']],
                'class_transfer.assign_group' => ['from' => ['unassigned'], 'to' => ['assigned']],
                'class_transfer.unassign_group' => ['from' => ['assigned'], 'to' => ['unassigned']],
                'class_transfer.reassign_group' => ['from' => ['assigned'], 'to' => ['assigned']],
            ],
            'relocation' => [
                'relocation.classify' => ['from' => ['[*]'], 'to' => ['resolved_via_transfer', 'resolved_via_remote_form', 'resolved_via_no_action']],
            ],
            'leave' => [
                'leave.grant' => ['from' => ['active'], 'to' => ['academic_leave']],
                'leave.open_episode' => ['from' => ['[*]'], 'to' => ['open']],
                'leave.extend' => ['from' => ['open'], 'to' => ['open']],
                'leave.return' => ['from' => ['academic_leave'], 'to' => ['active']],
                'leave.close_episode' => ['from' => ['open'], 'to' => ['closed']],
            ],
            'promotion' => [
                'promotion.promote_conditionally' => ['from' => ['enrolled_current_year'], 'to' => ['promoted_conditionally']],
                'promotion.clear_debt' => ['from' => ['promoted_conditionally'], 'to' => ['promoted']],
                'promotion.reroute_after_debt' => ['from' => ['promoted_conditionally'], 'to' => ['promoted']],
                'promotion.retain_after_debt' => ['from' => ['promoted_conditionally'], 'to' => ['retained']],
                'promotion.promote' => ['from' => ['enrolled_current_year'], 'to' => ['promoted']],
                'promotion.retain' => ['from' => ['enrolled_current_year'], 'to' => ['retained']],
                'promotion.graduate' => ['from' => ['enrolled_current_year'], 'to' => ['graduated']],
            ],
            'form' => [
                'form.change' => ['from' => ['full_time', 'part_time', 'distance'], 'to' => ['full_time', 'part_time', 'distance']],
                'form.switch_to_alternative' => ['from' => ['full_time', 'part_time', 'distance', 'family', 'self_education'], 'to' => ['family', 'self_education']],
                'form.return_to_regular' => ['from' => ['family', 'self_education'], 'to' => ['full_time']],
                'form.attestation_open' => ['from' => ['[*]'], 'to' => ['attestation_active']],
                'form.attestation_close' => ['from' => ['attestation_active'], 'to' => ['attestation_closed']],
            ],
            'vetting' => [
                'vetting.submit' => ['from' => ['[*]'], 'to' => ['submitted']],
                'vetting.start_prescreen' => ['from' => ['submitted'], 'to' => ['prescreen']],
                'vetting.prescreen_allow' => ['from' => ['prescreen'], 'to' => ['in_review']],
                'vetting.prescreen_hold' => ['from' => ['prescreen'], 'to' => ['prescreen_hold']],
                'vetting.prescreen_reject' => ['from' => ['prescreen'], 'to' => ['changes_requested']],
                'vetting.prescreen_resolved_allow' => ['from' => ['prescreen_hold'], 'to' => ['in_review']],
                'vetting.prescreen_resolved_reject' => ['from' => ['prescreen_hold'], 'to' => ['changes_requested']],
                'vetting.request_changes' => ['from' => ['in_review'], 'to' => ['changes_requested']],
                'vetting.resubmit' => ['from' => ['changes_requested'], 'to' => ['submitted']],
                'vetting.approve' => ['from' => ['in_review'], 'to' => ['approved']],
                'vetting.reject' => ['from' => ['in_review'], 'to' => ['rejected']],
                'vetting.withdraw' => ['from' => ['submitted', 'prescreen', 'prescreen_hold', 'in_review', 'changes_requested'], 'to' => ['withdrawn']],
                'vetting.fast_track_from_existing' => ['from' => ['[*]'], 'to' => ['in_review']],
            ],
        ];
    }
}
