<?php

namespace App\AiSales;

/**
 * Deterministic, editable commercial reply templates.
 *
 * No AI provider is involved. Templates only use canonical
 * product knowledge and an allowlist of variables; unresolved
 * or unknown placeholders are rejected instead of persisted.
 * Opt-out handling deliberately has no template here: it stays
 * in the suppression/review workflow.
 */
final class SalesReplyTemplateCatalog
{
	public const VERSION = 'reply-templates-v1';

	/** @var string[] */
	public const KEYS = [
		'acknowledge_interest',
		'product_information',
		'request_clarification',
		'information_request',
		'decline_acknowledgement',
	];

	/** @var string[] */
	public const LANGUAGES = ['es', 'en', 'sv'];

	/** @var string[] */
	private const VARIABLES = [
		'contact_name',
		'company_name',
		'capability_text',
	];

	/**
	 * @return array<int,array{key:string,language:string,
	 *   subject:string,body:string}>
	 */
	public static function list(string $language): array
	{
		$language = self::assertLanguage($language);
		$out = [];
		foreach (self::KEYS as $key) {
			$template = self::templates()[$key][$language];
			$out[] = [
				'key' => $key,
				'language' => $language,
				'subject' => $template['subject'],
				'body' => $template['body'],
			];
		}
		return $out;
	}

	/**
	 * Render one template with allowlisted variables only.
	 *
	 * @param array<string,string> $variables
	 * @return array{key:string,language:string,subject:string,
	 *   body:string,version:string}
	 */
	public static function render(
		string $key,
		string $language,
		array $variables,
		?string $capabilityKey = null
	): array {
		$language = self::assertLanguage($language);
		if (!in_array($key, self::KEYS, true)) {
			throw new \InvalidArgumentException(
				'Unknown reply template.'
			);
		}
		foreach (array_keys($variables) as $name) {
			if (!in_array($name, self::VARIABLES, true)) {
				throw new \InvalidArgumentException(
					'Reply template variable is not allowed: '
					. $name
				);
			}
		}
		if ($capabilityKey !== null) {
			$capabilities = SalesProductKnowledge::all(
			)['capabilities'];
			if (!isset($capabilities[$capabilityKey])) {
				throw new \InvalidArgumentException(
					'Unknown product capability.'
				);
			}
			$variables['capability_text'] =
				SalesProductKnowledge::capabilityText(
					$capabilityKey,
					$language
				);
		}
		$template = self::templates()[$key][$language];
		$subject = self::substitute(
			$template['subject'],
			$variables
		);
		$body = self::substitute(
			$template['body'],
			$variables
		);
		self::assertNoPlaceholders($subject);
		self::assertNoPlaceholders($body);
		return [
			'key' => $key,
			'language' => $language,
			'subject' => $subject,
			'body' => $body,
			'version' => self::VERSION,
		];
	}

	public static function assertNoPlaceholders(
		string $text
	): void {
		if (preg_match(
			'/\{\{[^}]*\}\}|\{[a-z_]+\}|\[[A-Z_]{3,}\]/',
			$text
		) === 1) {
			throw new \InvalidArgumentException(
				'Draft contains unresolved placeholders.'
			);
		}
	}

	private static function assertLanguage(
		string $language
	): string {
		$language = mb_strtolower(trim($language));
		if (!in_array($language, self::LANGUAGES, true)) {
			throw new \InvalidArgumentException(
				'Unsupported reply language.'
			);
		}
		return $language;
	}

	/** @param array<string,string> $variables */
	private static function substitute(
		string $text,
		array $variables
	): string {
		foreach (self::VARIABLES as $name) {
			$value = trim((string)($variables[$name] ?? ''));
			// Single-line, bounded substitution: template
			// variables are names/canonical capability text,
			// never free-form operator or customer content.
			$value = preg_replace(
				'/\s+/u',
				' ',
				$value
			) ?? '';
			if (mb_strlen($value) > 300) {
				throw new \InvalidArgumentException(
					'Reply template variable is too long.'
				);
			}
			$text = str_replace(
				'{{' . $name . '}}',
				$value,
				$text
			);
		}
		// Empty optional greeting/company variables must not
		// leave doubled spaces or dangling punctuation.
		$text = preg_replace('/[ \t]{2,}/', ' ', $text) ?? $text;
		$text = str_replace(
			['Hola ,', 'Hello ,', 'Hej ,', ' ,'],
			['Hola,', 'Hello,', 'Hej,', ','],
			$text
		);
		return trim($text);
	}

	/**
	 * @return array<string,array<string,
	 *   array{subject:string,body:string}>>
	 */
	private static function templates(): array
	{
		return [
			'acknowledge_interest' => [
				'es' => [
					'subject' => 'Gracias por su interés en AllStockControl',
					'body' => "Hola {{contact_name}},\n\nGracias por su interés en AllStockControl. {{capability_text}}\n\nSi le parece bien, cuéntenos qué tipo de productos gestiona {{company_name}} y le indicamos cómo podría encajar en su operación.\n\nSaludos,\nEquipo de AllStockControl",
				],
				'en' => [
					'subject' => 'Thank you for your interest in AllStockControl',
					'body' => "Hello {{contact_name}},\n\nThank you for your interest in AllStockControl. {{capability_text}}\n\nIf you like, tell us what kind of products {{company_name}} manages and we will explain how it could fit your operation.\n\nBest regards,\nAllStockControl Team",
				],
				'sv' => [
					'subject' => 'Tack för ert intresse för AllStockControl',
					'body' => "Hej {{contact_name}},\n\nTack för ert intresse för AllStockControl. {{capability_text}}\n\nBerätta gärna vilken typ av produkter {{company_name}} hanterar så förklarar vi hur det skulle kunna passa er verksamhet.\n\nMed vänliga hälsningar,\nAllStockControl-teamet",
				],
			],
			'product_information' => [
				'es' => [
					'subject' => 'Información sobre AllStockControl',
					'body' => "Hola {{contact_name}},\n\nAllStockControl es una plataforma en la nube de control de inventario para pequeños negocios que gestionan productos físicos. {{capability_text}}\n\n¿Hay alguna parte de su gestión de inventario sobre la que le gustaría recibir más información?\n\nSaludos,\nEquipo de AllStockControl",
				],
				'en' => [
					'subject' => 'Information about AllStockControl',
					'body' => "Hello {{contact_name}},\n\nAllStockControl is a cloud inventory and stock control platform for small businesses that manage physical products. {{capability_text}}\n\nIs there a part of your inventory management you would like more information about?\n\nBest regards,\nAllStockControl Team",
				],
				'sv' => [
					'subject' => 'Information om AllStockControl',
					'body' => "Hej {{contact_name}},\n\nAllStockControl är en molnbaserad plattform för lagerkontroll för små företag som hanterar fysiska produkter. {{capability_text}}\n\nFinns det någon del av er lagerhantering som ni vill veta mer om?\n\nMed vänliga hälsningar,\nAllStockControl-teamet",
				],
			],
			'request_clarification' => [
				'es' => [
					'subject' => 'Una pregunta sobre su operación',
					'body' => "Hola {{contact_name}},\n\nPara responderle con información útil, ¿podría contarnos cómo gestiona actualmente {{company_name}} su inventario y qué le gustaría mejorar?\n\nCon eso podremos indicarle si AllStockControl encaja con su operación.\n\nSaludos,\nEquipo de AllStockControl",
				],
				'en' => [
					'subject' => 'A question about your operation',
					'body' => "Hello {{contact_name}},\n\nTo give you useful information, could you tell us how {{company_name}} currently manages inventory and what you would like to improve?\n\nThat will help us explain whether AllStockControl fits your operation.\n\nBest regards,\nAllStockControl Team",
				],
				'sv' => [
					'subject' => 'En fråga om er verksamhet',
					'body' => "Hej {{contact_name}},\n\nFör att kunna ge er användbar information: hur hanterar {{company_name}} lagret i dag och vad skulle ni vilja förbättra?\n\nDå kan vi förklara om AllStockControl passar er verksamhet.\n\nMed vänliga hälsningar,\nAllStockControl-teamet",
				],
			],
			'information_request' => [
				'es' => [
					'subject' => 'Respuesta a su solicitud de información',
					'body' => "Hola {{contact_name}},\n\nGracias por pedir información. {{capability_text}}\n\nSi nos cuenta qué necesita resolver {{company_name}}, le compartimos los detalles relevantes de AllStockControl.\n\nSaludos,\nEquipo de AllStockControl",
				],
				'en' => [
					'subject' => 'Reply to your information request',
					'body' => "Hello {{contact_name}},\n\nThank you for requesting information. {{capability_text}}\n\nIf you tell us what {{company_name}} needs to solve, we will share the relevant AllStockControl details.\n\nBest regards,\nAllStockControl Team",
				],
				'sv' => [
					'subject' => 'Svar på er informationsförfrågan',
					'body' => "Hej {{contact_name}},\n\nTack för att ni bad om information. {{capability_text}}\n\nBerätta vad {{company_name}} behöver lösa så delar vi relevanta detaljer om AllStockControl.\n\nMed vänliga hälsningar,\nAllStockControl-teamet",
				],
			],
			'decline_acknowledgement' => [
				'es' => [
					'subject' => 'Gracias por su respuesta',
					'body' => "Hola {{contact_name}},\n\nGracias por su respuesta y por su tiempo. Entendemos que ahora no es el momento adecuado para {{company_name}}.\n\nSi más adelante necesitan revisar su control de inventario, estaremos encantados de ayudarles.\n\nSaludos,\nEquipo de AllStockControl",
				],
				'en' => [
					'subject' => 'Thank you for your reply',
					'body' => "Hello {{contact_name}},\n\nThank you for your reply and your time. We understand that now is not the right time for {{company_name}}.\n\nIf you later need to review your inventory control, we will be glad to help.\n\nBest regards,\nAllStockControl Team",
				],
				'sv' => [
					'subject' => 'Tack för ert svar',
					'body' => "Hej {{contact_name}},\n\nTack för ert svar och er tid. Vi förstår att det inte är rätt tidpunkt för {{company_name}} just nu.\n\nOm ni senare behöver se över er lagerkontroll hjälper vi gärna till.\n\nMed vänliga hälsningar,\nAllStockControl-teamet",
				],
			],
		];
	}
}
