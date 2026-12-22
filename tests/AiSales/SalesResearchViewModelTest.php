<?php

use App\AiSales\SalesResearchViewModel;
use PHPUnit\Framework\TestCase;

/**
 * Canonical research presentation contract, driven by
 * sanitized production-derived fixtures (PR #25 validation):
 * contradictory indicators, duplicate claims/sources and a
 * historical verified profile next to an insufficient latest
 * attempt must be resolved once, in PHP.
 */
final class SalesResearchViewModelTest extends TestCase
{
	private function fixture(string $key): array
	{
		$all = json_decode(
			(string)file_get_contents(
				__DIR__ . '/fixtures/production-research-companies.json'
			),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		return $all[$key];
	}

	private function fieldsByName(array $viewModel): array
	{
		$byField = [];
		foreach ($viewModel['fields'] as $field) {
			$byField[$field['field']] = $field;
		}
		return $byField;
	}

	public function testRodasiCountsMatchRenderedItemsAndSourcesUnique(): void
	{
		$vm = SalesResearchViewModel::fromCompany(
			$this->fixture('rodasi')
		);
		$fields = $this->fieldsByName($vm);
		$this->assertSame('verified', $fields['city']['state']);
		$this->assertSame('Santo Domingo', $fields['city']['value']);

		// Duplicate activity/country claims collapse to one,
		// strongest state kept; unknown city claim pruned.
		$texts = array_column($vm['claims']['verified'], 'text');
		$this->assertSame(
			1,
			count(array_filter(
				$texts,
				static fn ($t) => stripos($t, 'distribution of auto parts') !== false
			))
		);
		$this->assertSame([], array_filter(
			$vm['claims']['inferred'],
			static fn ($c) => $c['field'] === 'country'
		));
		foreach (['verified', 'inferred', 'unknown'] as $state) {
			$this->assertSame(
				count($vm['claims'][$state]),
				$vm['counts'][$state],
				"count must equal rendered $state items"
			);
		}
		$unknownTexts = array_column($vm['claims']['unknown'], 'text');
		$this->assertNotContains(
			'Verified city could not be established from the evidence.',
			$unknownTexts
		);

		// Unique source registry; every reference resolves.
		$urls = array_column($vm['sources'], 'url');
		$this->assertSame($urls, array_values(array_unique($urls)));
		$ids = array_column($vm['sources'], 'id');
		foreach ($vm['claims']['verified'] as $claim) {
			foreach ($claim['source_ids'] as $id) {
				$this->assertContains($id, $ids);
			}
			$this->assertSame('last_successful', $claim['attempt']);
		}
		$this->assertTrue($vm['qualification']['stale']);
		$this->assertSame(73, $vm['qualification']['score']);
	}

	public function testProAmericanVerifiedCountryCityNoContradictoryUnknowns(): void
	{
		$vm = SalesResearchViewModel::fromCompany(
			$this->fixture('pro_american')
		);
		$fields = $this->fieldsByName($vm);
		$this->assertSame('verified', $fields['country']['state']);
		$this->assertSame('verified', $fields['city']['state']);
		// Country verified does not fabricate a country code.
		$this->assertSame('unknown', $fields['country_code']['state']);
		$unknownTexts = implode(
			' ',
			array_column($vm['claims']['unknown'], 'text')
		);
		$this->assertStringNotContainsString(
			'Verified country could not',
			$unknownTexts
		);
		$this->assertStringNotContainsString(
			'Verified city could not',
			$unknownTexts
		);
		$this->assertTrue($vm['qualification']['stale']);
		$this->assertSame(88, $vm['qualification']['score']);
	}

	public function testOneluxHistoricalSeparateFromInsufficientLatestAttempt(): void
	{
		$vm = SalesResearchViewModel::fromCompany(
			$this->fixture('onelux')
		);
		$this->assertSame(
			'Oneluxcar',
			$vm['last_successful_research']['fields']['verified_name']['value']
		);
		$this->assertSame(
			'INSUFFICIENT_EVIDENCE',
			$vm['latest_attempt']['status']
		);
		$this->assertFalse($vm['latest_attempt']['succeeded']);
		// Historical verification is never presented as a
		// successful latest attempt.
		$this->assertSame(
			'last_successful',
			$vm['claims']['verified'][0]['attempt']
		);
		$codes = array_column($vm['diagnostics'], 'code');
		$this->assertContains('name_mismatch', $codes);
		foreach ($vm['diagnostics'] as $diagnostic) {
			$this->assertArrayHasKey('message_key', $diagnostic);
		}
		// Manual city preserved as verified/manual.
		$fields = $this->fieldsByName($vm);
		$this->assertSame('verified', $fields['city']['state']);
		$this->assertSame('manual', $fields['city']['strength']);
		$this->assertTrue($vm['qualification']['stale']);
		$this->assertSame(82, $vm['qualification']['score']);
		$this->assertSame(
			'INSUFFICIENT_EVIDENCE',
			$vm['job']['status']
		);
	}

	public function testUnsupportedFlatValueNeverVerified(): void
	{
		$vm = SalesResearchViewModel::fromCompany([
			'company_name' => 'Legacy Co',
			'verified_name' => 'Legacy Co SRL',
			'country' => 'Panama',
			'identity_source' => 'VERIFIED',
			'research_status' => 'COMPLETED',
			'research_evidence' => ['claims' => [], 'unknowns' => []]
		]);
		$fields = $this->fieldsByName($vm);
		$this->assertSame('inferred', $fields['verified_name']['state']);
		$this->assertSame('inferred', $fields['country']['state']);
		$this->assertSame('Legacy Co SRL', $vm['profile']['verified_name']);
	}
}
