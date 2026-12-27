<?php

namespace App\AiSales;

/**
 * Centralized, versioned product knowledge for AI outreach.
 *
 * Only functionality confirmed in the application / landing
 * copy is listed. Pricing mirrors the published monthly plans
 * (per month in total). Nothing here claims ERP/WMS
 * replacement, integrations, testimonials or statistics.
 */
final class SalesProductKnowledge
{
	public const VERSION = 'product-v1';

	/** @return array<string,mixed> */
	public static function all(): array
	{
		return [
			'version' => self::VERSION,
			'name' => 'AllStockControl',
			'positioning' =>
				'Cloud inventory and stock control for small '
				. 'businesses that manage physical products.',
			'capabilities' => [
				'multi_location' =>
					'Manage inventory by branch or warehouse and '
					. 'keep stock levels per location in real time.',
				'real_time_movements' =>
					'Track inventory inputs, outputs and '
					. 'adjustments in real time.',
				'transfers' =>
					'Transfer stock between locations with '
					. 'traceability.',
				'low_stock_alerts' =>
					'Set minimum stock levels and receive '
					. 'low-stock alerts.',
				'catalog' =>
					'Organized product catalog with images, '
					. 'descriptions, categories and subcategories.',
				'roles' =>
					'User roles and access control for admins '
					. 'and team members.',
				'search' =>
					'Fast product search and filtering.',
				'cloud' =>
					'Cloud access from laptop, tablet or phone.',
			],
			'plans_usd_per_month_total' => [
				'Starter' => 15,
				'Basic' => 25,
				'Business' => 40,
				'Growth' => 60,
				'Scale' => 85,
				'Enterprise' => 200,
			],
			'languages' => ['es', 'en', 'sv'],
			'markets' =>
				'Small inventory-intensive businesses; initial '
				. 'commercial focus Latin America and Sweden.',
			'not_claimed' => [
				'Does not claim to replace a complete ERP or WMS.',
				'No invented integrations, testimonials, '
					. 'discounts or performance statistics.',
			],
		];
	}

	public static function capabilityText(string $key, string $language): string {
		$texts = [
			'multi_location' => ['es'=>'AllStockControl permite gestionar el inventario por sucursal o almacén y ver los niveles por ubicación en tiempo real.','en'=>'AllStockControl lets you manage inventory by branch or warehouse and see stock levels per location in real time.','sv'=>'AllStockControl låter er hantera lagret per filial eller lagerlokal och se lagernivåer per plats i realtid.'],
			'real_time_movements' => ['es'=>'AllStockControl registra entradas, salidas y ajustes de inventario en tiempo real.','en'=>'AllStockControl tracks inventory inputs, outputs and adjustments in real time.','sv'=>'AllStockControl registrerar lagerinleveranser, utleveranser och justeringar i realtid.'],
			'transfers' => ['es'=>'AllStockControl permite transferir existencias entre ubicaciones con trazabilidad.','en'=>'AllStockControl lets you transfer stock between locations with traceability.','sv'=>'AllStockControl låter er överföra lager mellan platser med spårbarhet.'],
			'low_stock_alerts' => ['es'=>'AllStockControl permite definir niveles mínimos y recibir alertas de stock bajo.','en'=>'AllStockControl lets you set minimum levels and receive low-stock alerts.','sv'=>'AllStockControl låter er ange miniminivåer och få varningar vid lågt lager.'],
			'catalog' => ['es'=>'AllStockControl organiza el catálogo de productos con imágenes, descripciones y categorías.','en'=>'AllStockControl organizes the product catalog with images, descriptions and categories.','sv'=>'AllStockControl organiserar produktkatalogen med bilder, beskrivningar och kategorier.'],
			'roles' => ['es'=>'AllStockControl incluye roles de usuario y control de acceso para el equipo.','en'=>'AllStockControl includes user roles and access control for the team.','sv'=>'AllStockControl har användarroller och åtkomstkontroll för teamet.'],
			'search' => ['es'=>'AllStockControl ofrece búsqueda y filtrado rápido de productos.','en'=>'AllStockControl offers fast product search and filtering.','sv'=>'AllStockControl erbjuder snabb produktsökning och filtrering.'],
			'cloud' => ['es'=>'AllStockControl funciona en la nube desde computadora, tableta o teléfono.','en'=>'AllStockControl works in the cloud from a laptop, tablet or phone.','sv'=>'AllStockControl fungerar i molnet från dator, surfplatta eller telefon.'],
		];
		return $texts[$key][$language] ?? $texts[$key]['en'] ?? '';
	}

	/** Canonical hash of the complete knowledge base. */
	public static function hash(): string
	{
		return hash(
			'sha256',
			json_encode(
				SalesOutreachPolicy::canonicalize(self::all())
			) ?: ''
		);
	}

	/**
	 * Capability keys relevant to evidenced characteristics.
	 * Deterministic; unknown characteristics map to the
	 * generic real-time movements capability only.
	 *
	 * @param string[] $characteristics
	 * @return array<string,string> key => description
	 */
	public static function relevantCapabilities(
		array $characteristics
	): array {
		$all = self::all()['capabilities'];
		$keys = [];
		$text = mb_strtolower(implode(' ', $characteristics));
		if (preg_match(
			'/branch|warehouse|location|sucursal|almac|filial|lager|butik/u',
			$text
		)) {
			$keys[] = 'multi_location';
			$keys[] = 'transfers';
		}
		if (preg_match(
			'/catalog|sku|product|producto|repuesto|sortiment|artikel/u',
			$text
		)) {
			$keys[] = 'catalog';
			$keys[] = 'search';
		}
		if (preg_match(
			'/distribution|distribu|wholesale|mayorista|grossist/u',
			$text
		)) {
			$keys[] = 'low_stock_alerts';
		}
		if ($keys === []) $keys = ['real_time_movements'];
		$out = [];
		foreach (array_unique($keys) as $key) {
			$out[$key] = $all[$key];
		}
		return $out;
	}
}
