<?php

use App\AiSales\AiSalesAgentClient;
use App\AiSales\AiSalesAgentTimeoutException;
use App\AiSales\DraftGenerationDefinitiveException;
use App\AiSales\SalesCompanyRepository;
use App\AiSales\SalesContactRepository;
use App\AiSales\SalesConversationRepository;
use App\AiSales\SalesEmailSender;
use App\AiSales\SalesLeadRepository;
use App\AiSales\SalesMessageRepository;
use App\AiSales\SalesMessageService;
use App\AiSales\SalesOutreachJobRepository;
use App\AiSales\SalesOutreachPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Production regression after PR #37: four regeneration
 * attempts for Rodasi and Pro American failed with
 * OUTREACH_INVALID_DRAFT: missing_meaningful_personalization.
 * Fixtures preserve the actual verified evidence wording
 * visible through the operator interface, not idealized
 * warehouse/branch statements.
 */
final class SalesOutreachPersonalizationConsistencyTest
	extends TestCase
{
	private function company(
		string $name,
		string $activity,
		array $extraClaims = []
	): array {
		$claims = [[
			'field' => 'country',
			'text' => 'República Dominicana',
			'status' => 'verified',
			'strength' => 'official',
			'source_urls' => ['https://example.com/'],
		]];
		foreach ($extraClaims as $claim) {
			$claims[] = $claim;
		}
		return [
			'sales_company_id' => 50,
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
				'claims' => $claims,
				'unknowns' => [],
				'evidence' => [['url' => 'https://example.com/']],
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

	private function contact(): array
	{
		return [
			'sales_contact_id' => 40,
			'sales_company_id' => 50,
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

	private function rodasi(): array
	{
		return $this->company(
			'Rodasi',
			'venta al por mayor de repuestos, piezas y '
				. 'accesorios de vehículos de motor'
		);
	}

	private function proAmerican(): array
	{
		return $this->company(
			'Pro American',
			'Automotive Parts Wholesale and Distribution'
		);
	}

	public function testProductionEvidencePersonalizesInSpanish(): void
	{
		$expected = [
			'Rodasi' => [
				$this->rodasi(),
				'Vimos que Rodasi vende al por mayor '
					. 'repuestos y accesorios de vehículos.',
			],
			'Pro American' => [
				$this->proAmerican(),
				'Vimos que Pro American distribuye al por '
					. 'mayor repuestos automotrices.',
			],
		];
		foreach ($expected as $name => [$company, $sentence]) {
			$context = SalesOutreachPolicy::context(
				$company, $this->contact(), 'es'
			);
			$this->assertSame(
				['field:business_activity'],
				$context['commercial_angle']['usable_evidence_refs'],
				$name
			);
			$this->assertNull(
				$context['commercial_angle']
					['personalization_limitation'],
				$name
			);
			$draft = SalesOutreachPolicy::templateDraft($context);
			$result = SalesOutreachPolicy::validateDraft(
				$draft, $context
			);
			$this->assertTrue(
				$result['valid'],
				$name . ': ' . implode(',', $result['errors'])
					. ' ' . $draft['message']
			);
			$this->assertSame(
				'personalized', $draft['personalization'], $name
			);
			$this->assertStringContainsString(
				$sentence, $draft['message'], $name
			);
			// Assertion-to-evidence mapping is explicit.
			$companyFacts = array_values(array_filter(
				$draft['assertions'],
				static fn ($a) => $a['kind'] === 'company_fact'
			));
			$this->assertCount(1, $companyFacts, $name);
			$this->assertSame(
				$sentence, $companyFacts[0]['text'], $name
			);
			$this->assertSame(
				['field:business_activity'],
				$companyFacts[0]['refs'],
				$name
			);
			$this->assertStringNotContainsString(
				'exploratoria', $draft['message'], $name
			);
			$this->assertStringNotContainsString(
				'almacén', $draft['message'], $name
			);
			$this->assertStringNotContainsString(
				'sucursal', $draft['message'], $name
			);
		}
	}

	public function testProductionEvidenceLanguages(): void
	{
		foreach ([$this->rodasi(), $this->proAmerican()] as $company) {
			foreach (['es', 'en', 'sv'] as $language) {
				$context = SalesOutreachPolicy::context(
					$company, $this->contact(), $language
				);
				$draft = SalesOutreachPolicy::templateDraft(
					$context
				);
				$result = SalesOutreachPolicy::validateDraft(
					$draft, $context
				);
				$this->assertTrue(
					$result['valid'],
					$company['company_name'] . '/' . $language
						. ': ' . implode(',', $result['errors'])
						. ' ' . $draft['message']
				);
				$this->assertSame(
					'personalized',
					$draft['personalization']
				);
			}
		}
	}

	public function testAlternateEvidenceWhenTopUnrenderable(): void
	{
		// Highest-ranked meaningful claim is negated and
		// cannot be phrased affirmatively; the next usable
		// verified evidence must personalize instead.
		$company = $this->company(
			'Rodasi',
			'venta al por mayor de repuestos, piezas y '
				. 'accesorios de vehículos de motor',
			[[
				'field' => 'operations',
				'text' => 'No warehouse distribution of '
					. 'automotive parts inventory',
				'status' => 'verified',
				'strength' => 'official',
				'source_urls' => ['https://example.com/'],
			]]
		);
		$context = SalesOutreachPolicy::context(
			$company, $this->contact(), 'es'
		);
		$contract = SalesOutreachPolicy::personalizationContract(
			$context['evidence'], 'Rodasi', 'es'
		);
		$this->assertNotSame([], $contract['unrenderable_refs']);
		$this->assertContains(
			'field:business_activity', $contract['usable_refs']
		);
		$this->assertNull($contract['limitation']);
		$draft = SalesOutreachPolicy::templateDraft($context);
		$result = SalesOutreachPolicy::validateDraft(
			$draft, $context
		);
		$this->assertTrue(
			$result['valid'], implode(',', $result['errors'])
		);
		$this->assertStringContainsString(
			'vende al por mayor repuestos', $draft['message']
		);
		$this->assertStringNotContainsString(
			'almacén', $draft['message']
		);
	}

	public function testUnrenderableOnlyEvidenceIsExplicitLimitation(): void
	{
		// Meaningful but negated-only evidence: never a
		// silent downgrade to exploratory content.
		$company = $this->company(
			'Negada SRL',
			'No warehouse distribution of automotive '
				. 'parts inventory'
		);
		$context = SalesOutreachPolicy::context(
			$company, $this->contact(), 'es'
		);
		$this->assertSame(
			'personalization_evidence_not_renderable',
			$context['commercial_angle']
				['personalization_limitation']
		);
		$draft = SalesOutreachPolicy::templateDraft($context);
		$this->assertSame(
			'personalization_evidence_not_renderable',
			$draft['personalization_limitation']
		);
		$result = SalesOutreachPolicy::validateDraft(
			$draft, $context
		);
		$this->assertFalse($result['valid']);
		$this->assertContains(
			'missing_meaningful_personalization',
			$result['errors']
		);
		$this->assertContains(
			'personalization_evidence_not_renderable',
			$result['errors']
		);
	}

	public function testUnsupportedPersonalizationStillFails(): void
	{
		$context = SalesOutreachPolicy::context(
			$this->rodasi(), $this->contact(), 'es'
		);
		$draft = SalesOutreachPolicy::templateDraft($context);
		$draft['message'] .= "\n\nRodasi opera desde un "
			. 'almacén con sucursales.';
		$draft['assertions'][] = [
			'text' => 'Rodasi opera desde un almacén '
				. 'con sucursales.',
			'kind' => 'company_fact',
			'refs' => ['field:business_activity'],
		];
		$result = SalesOutreachPolicy::validateDraft(
			$draft, $context
		);
		$this->assertFalse($result['valid']);
		$this->assertContains(
			'unsupported_assertion', $result['errors']
		);
	}

	private function service(
		$messageRepository,
		array $company,
		$agent,
		$emailSender = null
	): SalesMessageService {
		$conversation = $this->createMock(
			SalesConversationRepository::class
		);
		$conversation->method('findById')->willReturn([
			'conversation_id' => 20,
			'sales_lead_id' => 30,
			'sales_contact_id' => 40,
			'channel' => 'EMAIL',
			'status' => 'OPEN',
		]);
		$lead = $this->createMock(SalesLeadRepository::class);
		$lead->method('findById')->willReturn([
			'sales_lead_id' => 30,
			'sales_company_id' => 50,
			'primary_contact_id' => 40,
			'stage' => 'NEW',
		]);
		$companyRepo = $this->createMock(
			SalesCompanyRepository::class
		);
		$companyRepo->method('findById')->willReturn($company);
		$contactRepo = $this->createMock(
			SalesContactRepository::class
		);
		$contactRepo->method('findById')
			->willReturn($this->contact());
		$service = new SalesMessageService(
			$messageRepository,
			$conversation,
			$lead,
			$companyRepo,
			$contactRepo,
			$agent,
			$emailSender
		);
		$service->setSuppressionProvider(static fn () => []);
		return $service;
	}

	private function existingDraft(array $company): array
	{
		$snapshot = SalesOutreachPolicy::snapshot(
			$company, $this->contact(), 'es',
			'template-fallback-v2', null,
			[
				'method' => 'template_fallback',
				'model' => 'template-fallback-v2',
				'failure_category' => 'provider_timeout',
				'correlation_id' => 'b23437b27c514930',
			]
		);
		return [
			'sales_message_id' => 10,
			'conversation_id' => 20,
			'direction' => 'OUTBOUND',
			'sender_type' => 'AI',
			'subject' => 'AllStockControl para '
				. $company['company_name'],
			'message' => 'Hola, borrador anterior.',
			'status' => 'PENDING_APPROVAL',
			'approved' => false,
			'updated_at' => '2026-12-28 10:00:00',
			'outreach_kind' => 'INITIAL',
			'outreach_snapshot' => json_encode($snapshot),
			'outreach_assertions' => '[]',
			'outreach_claim_refs' => '[]',
			'outreach_language' => 'es',
			'outreach_recipient_contact_id' => 40,
			'outreach_company_id' => 50,
			'outreach_channel' => 'EMAIL',
		];
	}

	public function testRegenerationTimeoutFallbackPersonalized(): void
	{
		// Real regeneration service path with a forced
		// provider timeout: deterministic fallback must
		// produce a valid personalized Spanish draft for
		// both production fixtures, exactly once, with no
		// SMTP and no approval.
		foreach ([$this->rodasi(), $this->proAmerican()] as $company) {
			$repo = $this->createMock(
				SalesMessageRepository::class
			);
			$repo->method('findById')
				->willReturn($this->existingDraft($company));
			$captured = null;
			$repo->expects($this->once())
				->method('replaceOutreachDraft')
				->willReturnCallback(
					function (
						$id, $subject, $message, $expected,
						$snapshot, $refs, $model, $assertions
					) use (&$captured): bool {
						$captured = [
							'subject' => $subject,
							'message' => $message,
							'snapshot' => $snapshot,
							'refs' => $refs,
							'model' => $model,
							'assertions' => $assertions,
						];
						return true;
					}
				);
			$agent = $this->createMock(AiSalesAgentClient::class);
			$agent->expects($this->once())
				->method('generateFirstOutreach')
				->willThrowException(
					new AiSalesAgentTimeoutException('timed out')
				);
			$sender = $this->createMock(SalesEmailSender::class);
			$sender->expects($this->never())->method('send');
			$this->assertTrue(
				$this->service($repo, $company, $agent, $sender)
					->regenerateInitialOutreach(
						10, '2026-12-28 10:00:00', [], null
					),
				$company['company_name']
			);
			$this->assertSame(
				'template-fallback-v2', $captured['model']
			);
			$generation = $captured['snapshot']['generation'];
			$this->assertSame(
				'template_fallback', $generation['method']
			);
			$this->assertSame(
				'provider_timeout',
				$generation['failure_category']
			);
			$this->assertSame(
				'personalized', $generation['personalization']
			);
			$this->assertStringContainsString(
				'Vimos que ' . $company['company_name'],
				$captured['message']
			);
			$this->assertEmpty(
				$captured['snapshot']['operator_confirmation']
			);
		}
	}

	public function testFailedRegenerationPreservesDraftAndDiagnostics(): void
	{
		// Unrenderable-only evidence: regeneration fails
		// definitively, the existing draft is not
		// replaced, and safe diagnostics describe the
		// attempt separately from the preserved draft.
		$company = $this->company(
			'Negada SRL',
			'No warehouse distribution of automotive '
				. 'parts inventory'
		);
		$existing = $this->existingDraft($company);
		$repo = $this->createMock(SalesMessageRepository::class);
		$repo->method('findById')->willReturn($existing);
		$repo->expects($this->never())
			->method('replaceOutreachDraft');
		$repo->expects($this->never())
			->method('createAiDraft');
		$agent = $this->createMock(AiSalesAgentClient::class);
		$agent->method('generateFirstOutreach')
			->willThrowException(
				new AiSalesAgentTimeoutException('timed out')
			);
		try {
			$this->service($repo, $company, $agent)
				->regenerateInitialOutreach(
					10, '2026-12-28 10:00:00', [], null
				);
			$this->fail('Regeneration unexpectedly succeeded');
		} catch (DraftGenerationDefinitiveException $e) {
			$diagnostics = $e->diagnostics();
			$this->assertSame(
				'fallback_validation', $diagnostics['stage']
			);
			$this->assertSame(
				'provider_timeout',
				$diagnostics['failure_category']
			);
			$this->assertTrue($diagnostics['fallback_attempted']);
			$this->assertFalse(
				$diagnostics['usable_personalization_evidence']
			);
			$this->assertContains(
				'personalization_evidence_not_renderable',
				$diagnostics['validation_codes']
			);
			$view = SalesOutreachJobRepository::publicView([
				'sales_outreach_job_id' => 99,
				'status' => 'FAILED',
				'attempts' => 1,
				'sales_message_id' => 10,
				'kind' => 'REGENERATE',
				'target_message_id' => 10,
				'last_error' => $e->encodedDiagnostics(),
				'created_at' => null,
				'updated_at' => null,
			]);
			$this->assertSame(
				'fallback_validation',
				$view['failure_diagnostics']['stage']
			);
			$this->assertSame(
				'provider_timeout',
				$view['failure_diagnostics']['failure_category']
			);
			$this->assertTrue(
				$view['failure_diagnostics']['fallback_attempted']
			);
			$this->assertFalse(
				$view['failure_diagnostics']
					['usable_personalization_evidence']
			);
		}
		// Preserved draft metadata is untouched.
		$snapshot = json_decode(
			$existing['outreach_snapshot'], true
		);
		$this->assertSame(
			'b23437b27c514930',
			$snapshot['generation']['correlation_id']
		);
	}
}
