<?php

use App\AiSales\SalesReplyTemplateCatalog;
use PHPUnit\Framework\TestCase;

final class SalesReplyTemplateCatalogTest extends TestCase
{
	public function testAllTemplatesAllLanguagesRender(): void
	{
		foreach (['es', 'en', 'sv'] as $language) {
			$templates = SalesReplyTemplateCatalog::list(
				$language
			);
			$this->assertCount(5, $templates);
			foreach ($templates as $template) {
				$rendered = SalesReplyTemplateCatalog::render(
					$template['key'],
					$language,
					[
						'contact_name' => 'Ana',
						'company_name' => 'Acme',
					],
					'catalog'
				);
				$this->assertStringNotContainsString(
					'{{',
					$rendered['body']
				);
				$this->assertStringContainsString(
					'Ana',
					$rendered['body']
				);
				$this->assertStringNotContainsString(
					'{{',
					$rendered['subject']
				);
			}
		}
	}

	public function testUnknownVariableRejected(): void
	{
		$this->expectException(
			InvalidArgumentException::class
		);
		SalesReplyTemplateCatalog::render(
			'product_information',
			'es',
			['price' => '10'],
			'catalog'
		);
	}

	public function testUnknownTemplateAndCapabilityRejected(): void
	{
		try {
			SalesReplyTemplateCatalog::render(
				'opt_out',
				'es',
				[]
			);
			$this->fail('Unknown template must reject');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString(
				'Unknown reply template',
				$e->getMessage()
			);
		}
		$this->expectException(
			InvalidArgumentException::class
		);
		SalesReplyTemplateCatalog::render(
			'product_information',
			'es',
			[],
			'invented_capability'
		);
	}

	public function testPlaceholderDetection(): void
	{
		$this->expectException(
			InvalidArgumentException::class
		);
		SalesReplyTemplateCatalog::assertNoPlaceholders(
			'Hola {{contact_name}}'
		);
	}

	public function testNoPricesOrDiscountsInTemplates(): void
	{
		foreach (['es', 'en', 'sv'] as $language) {
			foreach (
				SalesReplyTemplateCatalog::list($language)
				as $template
			) {
				$text = mb_strtolower(
					$template['subject']
					. ' ' . $template['body']
				);
				foreach ([
					'precio', 'price', 'pris',
					'descuento', 'discount', 'rabatt',
					'usd', 'eur', 'sek', '$', '€',
				] as $forbidden) {
					$this->assertStringNotContainsString(
						$forbidden,
						$text,
						$template['key'] . '/' . $language
					);
				}
			}
		}
	}
}
