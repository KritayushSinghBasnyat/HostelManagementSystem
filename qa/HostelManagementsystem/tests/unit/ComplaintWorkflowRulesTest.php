<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../..' . '/hostel/includes/complaint_workflow.php';

final class ComplaintWorkflowRulesTest extends TestCase
{
    public function testOnlyConfiguredAuthorityRolesAreAccepted(): void
    {
        self::assertTrue(hostel_complaint_is_staff_role('chief_warden'));
        self::assertTrue(hostel_complaint_is_staff_role('principal'));
        self::assertFalse(hostel_complaint_is_staff_role('student'));
        self::assertFalse(hostel_complaint_is_staff_role('admin'));
        self::assertFalse(hostel_complaint_is_staff_role('superuser'));
    }

    public function testEscalationHierarchyHasNoPrincipalSuccessor(): void
    {
        self::assertSame('chief_warden', hostel_complaint_next_role('admin'));
        self::assertSame('principal', hostel_complaint_next_role('chief_warden'));
        self::assertNull(hostel_complaint_next_role('principal'));
        self::assertNull(hostel_complaint_next_role('student'));
    }

    public function testOverdueAdminComplaintCanAdvanceOnlyToChiefWarden(): void
    {
        self::assertSame('chief_warden', hostel_complaint_escalation_destination(
            'admin', 'Open', true, 'admin'
        ));
        self::assertSame('chief_warden', hostel_complaint_escalation_destination(
            'admin', 'In Progress', true, 'student'
        ));
    }

    public function testOverdueChiefWardenComplaintCanAdvanceOnlyToPrincipal(): void
    {
        self::assertSame('principal', hostel_complaint_escalation_destination(
            'chief_warden', 'In Progress', true, 'chief_warden'
        ));
        self::assertSame('principal', hostel_complaint_escalation_destination(
            'chief_warden', 'Open', true, 'student'
        ));
    }

    public function testStudentEscalationEligibilityIsCategoryAgnosticAtBothStages(): void
    {
        foreach (['Cleanliness', 'Maintenance', 'Food', 'Facilities', 'Staff', 'Safety', 'Electrical', 'Other'] as $category) {
            $adminComplaint = hostel_complaint_escalation_eligibility([
                'category' => $category,
                'assigned_role' => 'admin',
                'status' => 'Open',
                'workflow_status' => 'Open',
                'is_overdue' => 1,
            ], 'student');
            self::assertTrue($adminComplaint['eligible'], $category . ' should be eligible at the admin stage.');
            self::assertSame('chief_warden', $adminComplaint['destination']);
            self::assertSame('Escalate to Chief Warden', $adminComplaint['button_label']);

            $wardenComplaint = hostel_complaint_escalation_eligibility([
                'category' => $category,
                'assigned_role' => 'chief_warden',
                'status' => 'Reopened (In Progress)',
                'workflow_status' => 'In Progress',
                'is_overdue' => 1,
            ], 'student');
            self::assertTrue($wardenComplaint['eligible'], $category . ' should be eligible at the Chief Warden stage.');
            self::assertSame('principal', $wardenComplaint['destination']);
            self::assertSame('Escalate to Principal', $wardenComplaint['button_label']);
        }
    }

    public function testEscalationEligibilityExplainsDeadlineStatusAndFinalLevel(): void
    {
        self::assertSame('The complaint deadline has not passed yet.', hostel_complaint_escalation_eligibility([
            'assigned_role' => 'admin', 'status' => 'Open', 'is_overdue' => 0,
        ], 'student')['message']);
        self::assertSame('Only open or in-progress complaints may be escalated.', hostel_complaint_escalation_eligibility([
            'assigned_role' => 'admin', 'status' => 'Resolved', 'is_overdue' => 1,
        ], 'student')['message']);
        self::assertSame('The Principal is the final escalation level; no further escalation is available.', hostel_complaint_escalation_eligibility([
            'assigned_role' => 'principal', 'status' => 'Open', 'is_overdue' => 1,
        ], 'student')['message']);
    }

    public function testChiefWardenStaffEscalationIsAllowedBeforeOrAfterTheDeadline(): void
    {
        foreach ([0, 1] as $isOverdue) {
            self::assertNull(hostel_complaint_staff_escalation_error([
                'assigned_role' => 'chief_warden',
                'status' => 'In Progress',
                'is_overdue' => $isOverdue,
            ], 'chief_warden', 'Requires Principal involvement'));
        }
    }

    public function testChiefWardenStaffEscalationRequiresExplanationAndCorrectAssignment(): void
    {
        self::assertSame(
            'A valid escalation explanation is required.',
            hostel_complaint_staff_escalation_error([
                'assigned_role' => 'chief_warden', 'status' => 'Open',
            ], 'chief_warden', '   ')
        );
        self::assertSame(
            'Complaint is not assigned to the Chief Warden.',
            hostel_complaint_staff_escalation_error([
                'assigned_role' => 'admin', 'status' => 'Open',
            ], 'chief_warden', 'Needs Principal involvement')
        );
    }

    public function testOnlyChiefWardenCanUseStaffEscalationAndPrincipalIsFinal(): void
    {
        $complaint = ['assigned_role' => 'chief_warden', 'status' => 'Open'];
        self::assertSame(
            'Only the Chief Warden can use this escalation action.',
            hostel_complaint_staff_escalation_error($complaint, 'student', 'Needs Principal involvement')
        );
        self::assertSame(
            'Only the Chief Warden can use this escalation action.',
            hostel_complaint_staff_escalation_error($complaint, 'principal', 'Needs Principal involvement')
        );
        self::assertSame(
            'Only open or in-progress complaints may be escalated.',
            hostel_complaint_staff_escalation_error([
                'assigned_role' => 'chief_warden', 'status' => 'Resolved',
            ], 'chief_warden', 'Needs Principal involvement')
        );
    }

    public function testStaffEscalationCategoriesAreOptionalAndEnumerated(): void
    {
        self::assertSame([
            'requires_principal_approval' => "Requires Principal's approval",
            'beyond_chief_warden_authority' => "Beyond the Chief Warden's authority",
            'affects_multiple_residents' => 'Affects multiple residents',
            'other' => 'Other',
        ], hostel_complaint_staff_escalation_categories());
        self::assertSame(
            'Explanation: Principal involvement is required.',
            hostel_complaint_staff_escalation_audit_explanation('', ' Principal involvement is required. ')
        );
        self::assertSame(
            "Reason category: Affects multiple residents\n\nExplanation: Escalate for coordinated action.",
            hostel_complaint_staff_escalation_audit_explanation('affects_multiple_residents', 'Escalate for coordinated action.')
        );
        try {
            hostel_complaint_staff_escalation_audit_explanation('unknown', 'Some explanation.');
            self::fail('Unsupported reason categories must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Choose a valid escalation reason category.', $exception->getMessage());
        }
        try {
            hostel_complaint_staff_escalation_audit_explanation('other', '');
            self::fail('An explanation must be mandatory.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('A valid escalation explanation is required.', $exception->getMessage());
        }
    }

    public function testEscalationRejectsNonOverdueComplaint(): void
    {
        $this->expectException(RuntimeException::class);
        hostel_complaint_escalation_destination('admin', 'Open', false, 'admin');
    }

    public function testEscalationRejectsResolvedComplaint(): void
    {
        $this->expectException(RuntimeException::class);
        hostel_complaint_escalation_destination('admin', 'Resolved', true, 'admin');
    }

    public function testEscalationRejectsWrongAuthorityAndPrincipalStage(): void
    {
        try {
            hostel_complaint_escalation_destination('admin', 'Open', true, 'chief_warden');
            self::fail('An authority at a later stage must not take an admin-assigned complaint.');
        } catch (RuntimeException $exception) {
            self::assertSame('Escalation is not authorized at this stage.', $exception->getMessage());
        }

        $this->expectException(RuntimeException::class);
        hostel_complaint_escalation_destination('principal', 'Open', true, 'principal');
    }

    public function testInputValidationRejectsArrays(): void
    {
        $this->expectException(InvalidArgumentException::class);
        hostel_complaint_input_string(['unexpected'], 'Explanation');
    }

    public function testInputValidationPreservesTextExactly(): void
    {
        self::assertSame('  explanation  ', hostel_complaint_input_string('  explanation  ', 'Explanation'));
    }

    public function testHistoryActorLabelPreservesStaffRoleIdentity(): void
    {
        self::assertSame('warden.one (chief warden)', hostel_complaint_actor_label([
            'staff_name' => 'warden.one (chief warden)',
            'actor_role' => 'chief_warden',
            'actor_id' => 4,
        ]));
        self::assertSame('Student (account #12)', hostel_complaint_actor_label([
            'actor_role' => 'student',
            'actor_id' => 12,
        ]));
    }

    public function testComplaintSubmissionValidationUsesCharacterLimits(): void
    {
        self::assertNull(hostel_complaint_submission_error(
            'Maintenance',
            str_repeat("\u{00E9}", 200),
            str_repeat("\u{5B57}", 8000)
        ));
        self::assertSame(8000, hostel_complaint_text_length(str_repeat("\u{5B57}", 8000)));
        self::assertSame(
            'Description must contain 10 to 8,000 characters.',
            hostel_complaint_submission_error('Food', 'Valid subject', str_repeat("\u{5B57}", 8001))
        );
        self::assertSame(
            'Description must contain 10 to 8,000 characters.',
            hostel_complaint_submission_error('Food', 'Valid subject', str_repeat('x', 9))
        );
    }

    public function testComplaintSubmissionValidationNamesTheInvalidField(): void
    {
        self::assertSame(
            'Choose a valid complaint category.',
            hostel_complaint_submission_error('Electrical', 'Valid subject', str_repeat('x', 10))
        );
        self::assertSame(
            'Subject must be between 4 and 200 characters.',
            hostel_complaint_submission_error('Food', 'abc', str_repeat('x', 10))
        );
    }
}
