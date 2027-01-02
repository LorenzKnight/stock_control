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
					SalesFollowUpPolicy::validateDraft(
						$draft, $context, $anchor, $step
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

	private function productionCompany(
		string $name,
		string $activity
	): array {
		return [
			'sales_company_id' => 7,
			'company_name' => $name,
			'industry' => 'Automotive parts',
			'country' => 'Dominican Republic',
			'city' => 'Santo Domingo',
			'language' => 'es',
			'business_activity' => $activity,
			'verified_name' => $name,
			'research_status' => 'COMPLETED',
			'identity_source' => 'VERIFIED',
			'manually_verified_fields' => '[]',
			'research_evidence' => json_encode([
				'identity_fields' => [[
					'field' => 'business_activity',
					'value' => $activity,
					'state' => 'verified',
					'strength' => 'official',
					'source_urls' => ['https://example.com/'],
				]],
				'claims' => [[
					'field' => 'operations',
					'text' => $activity,
					'status' => 'verified',
					'strength' => 'official',
					'source_urls' => ['https://example.com/'],
				]],
				'unknowns' => [],
				'evidence' => [[
					'url' => 'https://example.com/',
				]],
			]),
			'qualification_status' => 'COMPLETED',
			'qualification_level' => 'MEDIUM',
			'qualification_score' => 62,
			'qualification_reason' => 'Inventory relevance.',
			'contact_search_status' => 'COMPLETED',
			'qualification_model_version' => 'evidence-v1',
			'qualification_breakdown' => json_encode([
				'preliminary' => false,
			]),
		];
	}

	private function productionContact(): array {
		return [
			'sales_contact_id' => 11,
			'sales_company_id' => 7,
			'first_name' => null,
			'last_name' => null,
			'department' => null,
			'email' => 'ventas@example.com',
			'language' => 'es',
			'do_not_contact' => false,
			'is_primary' => false,
			'verification_status' => 'OFFICIAL_PUBLISHED',
			'channel_provenance' => json_encode([
				'email' => [
					'status' => 'OFFICIAL_PUBLISHED',
					'source_url' =>
						'https://example.com/contacto',
				],
			]),
		];
	}

	public function testRodasiAndProAmericanFollowUpTemplates(): void
	{
		$cases = [
			'Rodasi' =>
				'Distributes automotive parts from a warehouse',
			'Pro American' =>
				'Wholesale distribution of automotive parts '
				. 'with branches and warehouse locations',
		];
		foreach ($cases as $name => $activity) {
			$context = SalesOutreachPolicy::context(
				$this->productionCompany($name, $activity),
				$this->productionContact(),
				'es'
			);
			$anchor = [
				'subject' => 'Control de inventario para '
					. $name,
				'sent_at' => '2027-01-02 10:00:00',
			];
			foreach ([1, 2] as $step) {
				$draft = SalesFollowUpPolicy::templateDraft(
					$context, $anchor, $step
				);
				$validation =
					SalesFollowUpPolicy::validateDraft(
						$draft, $context, $anchor, $step
					);
				$this->assertTrue(
					$validation['valid'],
					$name . ' step ' . $step . ': '
					. implode(',', $validation['errors'])
					. ' ' . $draft['message']
				);
				// Independent generator: no repeated
				// exploratory introduction, exact
				// reference, grounded company fact.
				$this->assertStringNotContainsString(
					'exploratoria', $draft['message']
				);
				$this->assertStringContainsString(
					'Vimos que ' . $name, $draft['message']
				);
				$this->assertStringContainsString(
					'«Control de inventario para '
					. $name . '»',
					$draft['message']
				);
				$this->assertSame(
					'personalized',
					$draft['personalization']
				);
				$this->assertSame(
					$step === 2,
					str_contains(
						$draft['message'],
						'último correo de seguimiento'
					)
				);
			}
		}
	}

	public function testUnrenderableEvidenceDoesNotFailFollowUp(): void
	{
		// Production Pro American shape: meaningful
		// confirmed evidence that cannot be rendered as
		// a safe affirmative sentence (negation). The
		// INITIAL template contract fails this with
		// missing_meaningful_personalization; the
		// independent follow-up generator must not
		// inherit that failure nor fabricate a fact.
		$context = SalesOutreachPolicy::context(
			$this->productionCompany(
				'Pro American',
				'Distribuye repuestos automotrices al por '
				. 'mayor, sin almacén propio'
			),
			$this->productionContact(),
			'es'
		);
		$this->assertTrue(
			$context['commercial_angle']['meaningful']
		);
		$this->assertSame(
			'personalization_evidence_not_renderable',
			$context['commercial_angle']
				['personalization_limitation']
		);
		$anchor = [
			'subject' =>
				'Control de inventario para Pro American',
			'sent_at' => '2027-01-02 10:00:00',
		];
		$draft = SalesFollowUpPolicy::templateDraft(
			$context, $anchor, 1
		);
		$validation = SalesFollowUpPolicy::validateDraft(
			$draft, $context, $anchor, 1
		);
		$this->assertTrue(
			$validation['valid'],
			implode(',', $validation['errors'])
			. ' ' . $draft['message']
		);
		$this->assertSame(
			'follow_up_reference',
			$draft['personalization']
		);
		$this->assertSame(
			'personalization_evidence_not_renderable',
			$draft['personalization_limitation']
		);
		$this->assertStringNotContainsString(
			'exploratoria', $draft['message']
		);
		$this->assertStringNotContainsString(
			'Vimos que', $draft['message']
		);
		foreach ($draft['assertions'] as $assertion) {
			$this->assertSame(
				'product_capability', $assertion['kind']
			);
		}
		// Phase 4 INITIAL contract is not weakened:
		// the same context still fails INITIAL
		// validation without meaningful personalization.
		$initial = SalesOutreachPolicy::templateDraft(
			$context
		);
		$initialValidation =
			SalesOutreachPolicy::validateDraft(
				$initial, $context
			);
		$this->assertFalse($initialValidation['valid']);
		$this->assertContains(
			'missing_meaningful_personalization',
			$initialValidation['errors']
		);
	}

	public function testGroundingRejectsFabricatedReference(): void
	{
		$context = SalesOutreachPolicy::context(
			$this->productionCompany(
				'Rodasi',
				'Distributes automotive parts from a warehouse'
			),
			$this->productionContact(),
			'es'
		);
		$anchor = [
			'subject' => 'Control de inventario para Rodasi',
			'sent_at' => '2027-01-02 10:00:00',
		];
		$draft = SalesFollowUpPolicy::templateDraft(
			$context, $anchor, 1
		);
		// Fabricated date.
		$bad = $draft;
		$bad['message'] = str_replace(
			'2027-01-02', '2026-12-01', $bad['message']
		);
		$result = SalesFollowUpPolicy::validateDraft(
			$bad, $context, $anchor, 1
		);
		$this->assertFalse($result['valid']);
		$this->assertContains(
			'follow_up_reference_mismatch',
			$result['errors']
		);
		// Fabricated subject.
		$bad = $draft;
		$bad['message'] = str_replace(
			'«Control de inventario para Rodasi»',
			'«Oferta especial para Rodasi»',
			$bad['message']
		);
		$result = SalesFollowUpPolicy::validateDraft(
			$bad, $context, $anchor, 1
		);
		$this->assertFalse($result['valid']);
		$this->assertContains(
			'follow_up_reference_mismatch',
			$result['errors']
		);
		// Final-step closing on a non-final step.
		$bad = $draft;
		$bad['message'] .= "\n\n"
			. SalesFollowUpPolicy::finalSentence('es');
		$result = SalesFollowUpPolicy::validateDraft(
			$bad, $context, $anchor, 1
		);
		$this->assertFalse($result['valid']);
		// Missing final-step closing on the final step.
		$final = SalesFollowUpPolicy::templateDraft(
			$context, $anchor, 2
		);
		$final['message'] = str_replace(
			SalesFollowUpPolicy::finalSentence('es'),
			'Gracias por su tiempo.',
			$final['message']
		);
		$result = SalesFollowUpPolicy::validateDraft(
			$final, $context, $anchor, 2
		);
		$this->assertFalse($result['valid']);
		$this->assertContains(
			'follow_up_reference_mismatch',
			$result['errors']
		);
		// No generic INITIAL bypass: the same follow-up
		// content is rejected by the INITIAL validator.
		$initialResult =
			SalesOutreachPolicy::validateDraft(
				$draft, $context
			);
		$this->assertFalse($initialResult['valid']);
		$this->assertContains(
			'follow_up_reference_in_initial',
			$initialResult['errors']
		);
	}

	public function testInitialApprovalHashUnchanged(): void
	{
		$message = [
			'outreach_recipient_contact_id' => 11,
			'subject' => 'Control de inventario para Rodasi',
			'message' => 'Hola, mensaje.',
		];
		$snapshot = [
			'company_id' => 7,
			'contact_id' => 11,
			'recipient_email' => 'ventas@example.com',
			'channel' => 'EMAIL',
			'hash' => 'abc',
			'operator_confirmation' => ['x' => 1],
		];
		$expected = hash(
			'sha256',
			json_encode(SalesOutreachPolicy::canonicalize([
				'company_id' => 7,
				'contact_id' => 11,
				'recipient_email' => 'ventas@example.com',
				'channel' => 'EMAIL',
				'subject' =>
					'Control de inventario para Rodasi',
				'body' => 'Hola, mensaje.',
				'snapshot_hash' => 'abc',
				'operator_confirmation' => ['x' => 1],
			])) ?: ''
		);
		$this->assertSame(
			$expected,
			SalesOutreachPolicy::approvalHash(
				$message, $snapshot
			)
		);
		// Follow-up binding changes the hash.
		$followUp = $snapshot;
		$followUp['follow_up'] = [
			'step' => 1,
			'anchor_message_id' => 42,
			'policy_version' => 'follow-up-v1',
			'job_id' => 9,
			'anchor_subject' =>
				'Control de inventario para Rodasi',
			'anchor_sent_at' => '2027-01-02 10:00:00',
		];
		$this->assertNotSame(
			$expected,
			SalesOutreachPolicy::approvalHash(
				$message, $followUp
			)
		);
	}
}
