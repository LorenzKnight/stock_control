<?php

use App\AiSales\SalesOutreachPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Production-derived commercial-quality regression:
 * Rodasi/Pro American drafts were AI-generated but
 * excessively generic (company name only in the subject).
 * Meaningful evidence must personalize the body; without
 * it the draft is explicitly exploratory.
 */
final class SalesOutreachCommercialQualityTest extends TestCase
{
	private function company(
		string $name,
		string $activity,
		array $extraClaims = []
	): array {
		$claims = [[
			'field' => 'operations',
			'text' => $activity,
			'status' => 'verified',
			'strength' => 'official',
			'source_urls' => ['https://example.com/'],
		]];
		foreach ($extraClaims as $claim) {
			$claims[] = $claim;
		}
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

	private function contact(array $overrides = []): array
	{
		return array_merge([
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
					'source_url' => 'https://example.com/contacto',
				],
			]),
		], $overrides);
	}

	private function rodasiContext(): array
	{
		// Generic identity evidence deliberately first: the
		// angle must rank commercial evidence above it.
		$company = $this->company(
			'Rodasi',
			'Distributes automotive parts from a warehouse',
			[[
				'field' => 'identity',
				'text' => 'Headquarters in Santo Domingo, '
					. 'Dominican Republic',
				'status' => 'verified',
				'strength' => 'official',
				'source_urls' => ['https://example.com/'],
			]]
		);
		return SalesOutreachPolicy::context(
			$company, $this->contact(), 'es'
		);
	}

	private function proAmericanContext(): array
	{
		$company = $this->company(
			'Pro American',
			'Wholesale distribution of automotive parts '
				. 'with branches and warehouse locations'
		);
		return SalesOutreachPolicy::context(
			$company, $this->contact(), 'es'
		);
	}

	public function testAngleRanksCommercialEvidence(): void
	{
		$context = $this->rodasiContext();
		$angle = $context['commercial_angle'];
		$this->assertTrue($angle['meaningful']);
		$this->assertSame('personalized', $angle['classification']);
		$this->assertStringContainsString(
			'Distributes automotive parts',
			(string)$angle['evidence_text']
		);
		// Warehouse evidence connects to multi-location.
		$this->assertSame(
			'product:multi_location', $angle['product_ref']
		);
		$this->assertTrue(
			$context['personalization']['meaningful_evidence_required']
		);
	}

	public function testGenericNameOnlyDraftRejected(): void
	{
		// The exact production defect shape: name only in
		// the subject, generic body, product assertion only.
		$context = $this->rodasiContext();
		$generic = [
			'subject' => 'AllStockControl para Rodasi',
			'message' => "Hola,\n\nAllStockControl es una "
				. "plataforma para gestionar el inventario de "
				. "forma sencilla y fiable. Permite llevar el "
				. "control de existencias en tiempo real, "
				. "registrar movimientos y consultar el stock "
				. "disponible desde cualquier lugar.\n\n"
				. "¿Le interesaría recibir más información?\n\n"
				. "Saludos,\nEquipo de AllStockControl\n\n"
				. 'Si no desea recibir estos correos, responda '
				. 'y dejaremos de escribir.',
			'assertions' => [[
				'text' => 'AllStockControl registra entradas, '
					. 'salidas y ajustes de inventario en '
					. 'tiempo real.',
				'kind' => 'product_capability',
				'refs' => ['product:real_time_movements'],
			]],
			'claim_refs' => ['product:real_time_movements'],
		];
		$result = SalesOutreachPolicy::validateDraft(
			$generic, $context
		);
		$this->assertFalse($result['valid']);
		$this->assertContains(
			'missing_meaningful_personalization',
			$result['errors']
		);
		$this->assertSame(
			'generic_grounded',
			SalesOutreachPolicy::personalizationClassification(
				$context, $generic['assertions']
			)
		);
	}

	public function testRodasiAndProAmericanFallbackPersonalized(): void
	{
		foreach ([
			'Rodasi' => $this->rodasiContext(),
			'Pro American' => $this->proAmericanContext(),
		] as $name => $context) {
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
				'personalized', $draft['personalization']
			);
			// Company-specific fact in the body, not only
			// the subject; interest CTA, never a call.
			$this->assertStringContainsString(
				'Vimos que ' . $name, $draft['message']
			);
			$this->assertStringContainsString(
				'repuestos automotrices', $draft['message']
			);
			$this->assertStringContainsString(
				'¿Le interesaría recibir más información',
				$draft['message']
			);
			$this->assertStringNotContainsString(
				'conversación breve', $draft['message']
			);
			$this->assertStringContainsString(
				'Si no desea recibir', $draft['message']
			);
		}
		$pro = SalesOutreachPolicy::templateDraft(
			$this->proAmericanContext()
		);
		$this->assertStringContainsString(
			'sucursales', $pro['message']
		);
	}

	public function testUnsupportedPersonalizationFails(): void
	{
		$context = $this->rodasiContext();
		$draft = SalesOutreachPolicy::templateDraft($context);
		$draft['message'] .= "\n\nRodasi tiene diez sucursales "
			. 'nuevas en todo el país.';
		$draft['assertions'][] = [
			'text' => 'Rodasi tiene diez sucursales nuevas '
				. 'en todo el país.',
			'kind' => 'company_fact',
			'refs' => [
				$context['commercial_angle']['evidence_ref'],
			],
		];
		$result = SalesOutreachPolicy::validateDraft(
			$draft, $context
		);
		$this->assertFalse($result['valid']);
		$this->assertContains(
			'unsupported_assertion', $result['errors']
		);
	}

	public function testInsufficientEvidenceIsExploratory(): void
	{
		$company = $this->company(
			'Generica SRL',
			'Company based in Santo Domingo'
		);
		$context = SalesOutreachPolicy::context(
			$company, $this->contact(), 'es'
		);
		$this->assertSame(
			'exploratory',
			$context['commercial_angle']['classification']
		);
		$draft = SalesOutreachPolicy::templateDraft($context);
		$this->assertSame('exploratory', $draft['personalization']);
		$this->assertStringContainsString(
			'exploratoria', $draft['message']
		);
		$this->assertStringNotContainsString(
			'Vimos que', $draft['message']
		);
		$result = SalesOutreachPolicy::validateDraft(
			$draft, $context
		);
		$this->assertTrue(
			$result['valid'], implode(',', $result['errors'])
		);
	}

	public function testCallCtaRejectedInContent(): void
	{
		$errors = SalesOutreachPolicy::validateContent(
			'Control de inventario para Rodasi',
			"Hola,\n\n¿Le gustaría una conversación breve?\n\n"
				. 'Si no desea recibir estos correos, responda '
				. 'y dejaremos de escribir.'
		);
		$this->assertContains('call_cta_not_allowed', $errors);
	}

	public function testFallbackLanguagesAndDepartmentGreeting(): void
	{
		$contact = $this->contact([
			'department' => 'Sales',
			'channel_provenance' => json_encode([
				'email' => [
					'status' => 'OFFICIAL_PUBLISHED',
					'source_url' => 'https://example.com/contacto',
				],
				'department' => [
					'status' => 'OFFICIAL_PUBLISHED',
					'value' => 'Sales',
				],
			]),
		]);
		$company = $this->company(
			'Rodasi',
			'Distributes automotive parts from a warehouse'
		);
		foreach (['es', 'en', 'sv'] as $language) {
			$context = SalesOutreachPolicy::context(
				$company, $contact, $language
			);
			$draft = SalesOutreachPolicy::templateDraft($context);
			$result = SalesOutreachPolicy::validateDraft(
				$draft, $context
			);
			$this->assertTrue(
				$result['valid'],
				$language . ': ' . implode(',', $result['errors'])
					. ' ' . $draft['message']
			);
		}
		$es = SalesOutreachPolicy::templateDraft(
			SalesOutreachPolicy::context($company, $contact, 'es')
		);
		$this->assertStringStartsWith(
			'Hola equipo de ventas,', $es['message']
		);
	}

	public function testRelevantCapabilitySelection(): void
	{
		// Branches evidence selects multi-location over the
		// distribution low-stock angle.
		$angle = $this->proAmericanContext()['commercial_angle'];
		$this->assertSame(
			'product:multi_location', $angle['product_ref']
		);
		// Distribution without locations selects low-stock.
		$company = $this->company(
			'Distribuidora',
			'Wholesale distribution of automotive parts'
		);
		$context = SalesOutreachPolicy::context(
			$company, $this->contact(), 'es'
		);
		$this->assertSame(
			'product:low_stock_alerts',
			$context['commercial_angle']['product_ref']
		);
	}
}
