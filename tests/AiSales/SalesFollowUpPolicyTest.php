<?php

use App\AiSales\SalesFollowUpPolicy;
use App\AiSales\SalesOutreachPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Phase 5C-1 deterministic follow-up policy: canonical
 * intervals/limits, delivery-evidence rule and the
 * low-pressure ES/EN/SV templates. No AI, no SMTP.
 */
final class SalesFollowUpPolicyTest extends TestCase
{
	public function testCanonicalDefaults(): void
	{
		$config = SalesFollowUpPolicy::config();
		$this->assertSame(2, $config['max_steps']);
		$this->assertSame(5, $config['first_interval_days']);
		$this->assertSame(7, $config['next_interval_days']);
		$this->assertSame(
			'follow-up-v1', $config['version']
		);
		$this->assertSame(
			5, SalesFollowUpPolicy::intervalDaysForStep(1)
		);
		$this->assertSame(
			7, SalesFollowUpPolicy::intervalDaysForStep(2)
		);
	}

	public function testDueAtCountsCalendarDaysInUtc(): void
	{
		$due = SalesFollowUpPolicy::dueAt(
			1, '2027-01-02 10:30:00'
		);
		$this->assertNotNull($due);
		$this->assertSame(
			'2027-01-07 10:30:00 UTC',
			$due->format('Y-m-d H:i:s T')
		);
		$due2 = SalesFollowUpPolicy::dueAt(
			2, '2027-01-07 10:30:00'
		);
		$this->assertSame(
			'2027-01-14 10:30:00',
			$due2->format('Y-m-d H:i:s')
		);
		// Unknown send time is never estimated.
		$this->assertNull(
			SalesFollowUpPolicy::dueAt(1, null)
		);
		$this->assertNull(
			SalesFollowUpPolicy::dueAt(1, '')
		);
		$this->assertNull(
			SalesFollowUpPolicy::dueAt(1, 'not-a-date')
		);
	}

	public function testDeliveryEvidenceIsRequired(): void
	{
		$sent = [
			'direction' => 'OUTBOUND',
			'status' => 'SENT',
			'provider_message_id' => '<a@example.com>',
			'sent_at' => '2027-01-02 10:00:00',
			'smtp_accepted_at' => '2027-01-02 10:00:00',
		];
		$this->assertTrue(
			SalesFollowUpPolicy::anchorHasDeliveryEvidence(
				$sent
			)
		);
		// Approved but unsent is never an attempt.
		$approved = $sent;
		$approved['status'] = 'APPROVED';
		$this->assertFalse(
			SalesFollowUpPolicy::anchorHasDeliveryEvidence(
				$approved
			)
		);
		// Legacy status-only SENT without SMTP evidence.
		$legacy = $sent;
		$legacy['smtp_accepted_at'] = null;
		$this->assertFalse(
			SalesFollowUpPolicy::anchorHasDeliveryEvidence(
				$legacy
			)
		);
		$noId = $sent;
		$noId['provider_message_id'] = null;
		$this->assertFalse(
			SalesFollowUpPolicy::anchorHasDeliveryEvidence(
				$noId
			)
		);
		$uncertain = $sent;
		$uncertain['status'] = 'SEND_UNCERTAIN';
		$this->assertFalse(
			SalesFollowUpPolicy::anchorHasDeliveryEvidence(
				$uncertain
			)
		);
	}

	public function testNextStepForAnchor(): void
	{
		$this->assertSame(1, SalesFollowUpPolicy::nextStepForAnchor(
			['outreach_kind' => 'INITIAL']
		));
		$this->assertSame(2, SalesFollowUpPolicy::nextStepForAnchor(
			['outreach_kind' => 'FOLLOW_UP',
			 'follow_up_step' => 1]
		));
		$this->assertNull(SalesFollowUpPolicy::nextStepForAnchor(
			['outreach_kind' => 'FOLLOW_UP',
			 'follow_up_step' => 2]
		));
		$this->assertNull(SalesFollowUpPolicy::nextStepForAnchor(
			['outreach_kind' => null]
		));
	}

	public function testTemplatesAllLanguagesAndSteps(): void
	{
		$company = [
			'sales_company_id' => 1,
			'company_name' => 'Rodasi',
		];
		$contact = [
			'sales_contact_id' => 2,
			'sales_company_id' => 1,
			'email' => 'buyer@example.com',
		];
		$anchor = [
			'subject' => 'Control de inventario para Rodasi',
			'sent_at' => '2027-01-02 10:00:00',
		];
		$expectedReference = [
			'es' => 'mi correo anterior del 2027-01-02',
			'en' => 'my previous email of 2027-01-02',
			'sv' => 'mitt tidigare mejl den 2027-01-02',
		];
		foreach (['es', 'en', 'sv'] as $language) {
			$context = SalesOutreachPolicy::context(
				$company, $contact, $language
			);
			foreach ([1, 2] as $step) {
				$draft = SalesFollowUpPolicy::templateDraft(
					$context, $anchor, $step
				);
				$validation =
					SalesOutreachPolicy::validateDraft(
						$draft, $context
					);
				$this->assertTrue(
					$validation['valid'],
					$language . ' step ' . $step . ': '
					. implode(',', $validation['errors'])
				);
				$this->assertStringContainsString(
					$expectedReference[$language],
					$draft['message']
				);
				// Exact previous subject is quoted.
				$this->assertStringContainsString(
					'Control de inventario para Rodasi',
					$draft['message']
				);
				// No placeholders, prices, discounts or
				// urgency; opt-out always present.
				$this->assertDoesNotMatchRegularExpression(
					'/\{\{|\\[[^\\]]+\\]|\\$|€|descuento|'
					. 'discount|rabatt|urgente|urgent|'
					. 'brådskande/iu',
					$draft['message']
				);
				$this->assertMatchesRegularExpression(
					'/(opt.out|unsubscribe|dejar de recibir'
					. '|dejaremos de escribir|avregistrera'
					. '|vill inte ta emot)/iu',
					$draft['message']
				);
				$this->assertSame(
					SalesFollowUpPolicy::TEMPLATE_MODEL,
					$draft['model']
				);
			}
		}
	}

	public function testFinalStepSaysItIsTheLastOne(): void
	{
		$context = SalesOutreachPolicy::context(
			['sales_company_id' => 1,
			 'company_name' => 'Rodasi'],
			['sales_contact_id' => 2,
			 'sales_company_id' => 1,
			 'email' => 'buyer@example.com'],
			'es'
		);
		$anchor = [
			'subject' => 'Control de inventario para Rodasi',
			'sent_at' => '2027-01-02 10:00:00',
		];
		$first = SalesFollowUpPolicy::templateDraft(
			$context, $anchor, 1
		);
		$this->assertStringNotContainsString(
			'último correo', $first['message']
		);
		$second = SalesFollowUpPolicy::templateDraft(
			$context, $anchor, 2
		);
		$this->assertStringContainsString(
			'Este es mi último correo de seguimiento',
			$second['message']
		);
	}
}
