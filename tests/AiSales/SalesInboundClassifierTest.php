<?php

use App\AiSales\SalesInboundClassifier;
use PHPUnit\Framework\TestCase;

/**
 * Phase 5A-2 deterministic inbound classification.
 * Fixtures only; no AI, mailbox or network.
 */
final class SalesInboundClassifierTest extends TestCase
{
	private SalesInboundClassifier $classifier;

	protected function setUp(): void
	{
		$this->classifier = new SalesInboundClassifier();
	}

	private function classify(
		string $subject,
		string $body,
		array $headers = [],
		string $from = 'buyer@example.com'
	): array {
		return $this->classifier->classify([
			'subject' => $subject,
			'body_text' => $body,
			'from_email' => $from,
			'headers' => $headers
		]);
	}

	public function testCommercialReplySpanish(): void
	{
		$result = $this->classify(
			'Re: Hola',
			'Gracias, me interesa. ¿Cuánto cuesta?'
		);
		$this->assertSame(
			'COMMERCIAL_REPLY',
			$result['classification']
		);
		$this->assertSame(
			SalesInboundClassifier::POLICY_VERSION,
			$result['policy_version']
		);
	}

	public function testOptOutSpanishEnglishSwedish(): void
	{
		foreach ([
			'Por favor, quiero darme de baja.',
			'Please unsubscribe me from these emails.',
			'Stop emailing me please.',
			'Avregistrera mig tack.',
			'Sluta skicka mejl till mig.',
			'No quiero recibir más correos.'
		] as $body) {
			$this->assertSame(
				'OPT_OUT',
				$this->classify('Re: Hola', $body)
					['classification'],
				$body
			);
		}
		$this->assertSame(
			'OPT_OUT',
			$this->classify('Unsubscribe', '')
				['classification']
		);
		$this->assertSame(
			'opt_out_subject',
			$this->classify('Baja', '')['reason_code']
		);
	}

	public function testOptOutOnlyInQuotedHistoryIgnored(): void
	{
		$body = "Gracias, me interesa el producto.\n\n"
			. "> Si no desea recibir estos correos, "
			. "responda y dejaremos de escribir.\n"
			. "> unsubscribe";
		$this->assertSame(
			'COMMERCIAL_REPLY',
			$this->classify('Re: Hola', $body)
				['classification']
		);

		$body = "Perfecto, hablemos mañana.\n"
			. "El lun, 1 dic 2026 escribió:\n"
			. "Quiero darme de baja, unsubscribe";
		$this->assertSame(
			'COMMERCIAL_REPLY',
			$this->classify('Re: Hola', $body)
				['classification']
		);
	}

	public function testNegatedOptOutIsNotOptOut(): void
	{
		$this->assertSame(
			'COMMERCIAL_REPLY',
			$this->classify(
				'Re: Hola',
				'No quiero darme de baja, '
				. 'sigan enviando información.'
			)['classification']
		);
	}

	public function testOutOfOfficeLanguages(): void
	{
		foreach ([
			'I am out of the office until Monday.',
			'Estoy de vacaciones hasta el lunes.',
			'Jag är på semester till måndag.'
		] as $body) {
			$this->assertSame(
				'OUT_OF_OFFICE',
				$this->classify('Re: Hola', $body)
					['classification'],
				$body
			);
		}
	}

	public function testAutoSubmittedMetadata(): void
	{
		$result = $this->classify(
			'Re: Hola',
			'Gracias por su mensaje.',
			['auto_submitted' => 'auto-replied']
		);
		$this->assertSame(
			'AUTO_REPLY',
			$result['classification']
		);
		$this->assertSame(
			'auto_submitted',
			$result['reason_code']
		);

		$ooo = $this->classify(
			'Automatic reply: Out of office',
			'I am out of the office.',
			['auto_submitted' => 'auto-replied']
		);
		$this->assertSame(
			'OUT_OF_OFFICE',
			$ooo['classification']
		);

		// Auto-Submitted: no is a manual message.
		$manual = $this->classify(
			'Re: Hola',
			'Me interesa, gracias.',
			['auto_submitted' => 'no']
		);
		$this->assertSame(
			'COMMERCIAL_REPLY',
			$manual['classification']
		);
	}

	public function testAutoReplyPhrasesAndListMail(): void
	{
		$this->assertSame(
			'AUTO_REPLY',
			$this->classify(
				'Respuesta automática',
				'Gracias por escribirnos.'
			)['classification']
		);
		$this->assertSame(
			'AUTO_REPLY',
			$this->classify(
				'Newsletter',
				'Contenido del boletín.',
				['precedence' => 'bulk']
			)['classification']
		);
	}

	public function testHardBounceStructuredDsn(): void
	{
		$body = "Delivery to the following recipient "
			. "failed permanently:\n\n"
			. "Final-Recipient: rfc822; "
			. "buyer@example.com\n"
			. "Action: failed\n"
			. "Status: 5.1.1\n";
		$result = $this->classify(
			'Delivery Status Notification (Failure)',
			$body,
			[
				'content_type' =>
					'multipart/report; '
					. 'report-type=delivery-status; '
					. 'boundary="x"'
			],
			'mailer-daemon@googlemail.com'
		);
		$this->assertSame(
			'HARD_BOUNCE',
			$result['classification']
		);
		$this->assertSame(
			'buyer@example.com',
			$result['affected_recipient']
		);
	}

	public function testSoftBounceStructuredDsn(): void
	{
		$body = "Final-Recipient: rfc822; "
			. "buyer@example.com\n"
			. "Action: delayed\n"
			. "Status: 4.2.0\n";
		$result = $this->classify(
			'Delivery delayed',
			$body,
			[],
			'postmaster@example.com'
		);
		$this->assertSame(
			'SOFT_BOUNCE',
			$result['classification']
		);
	}

	public function testIncompleteDsnIsAmbiguous(): void
	{
		$result = $this->classify(
			'Delivery Status Notification',
			'Final-Recipient: rfc822; buyer@example.com',
			[
				'content_type' =>
					'multipart/report; '
					. 'report-type=delivery-status'
			],
			'mailer-daemon@example.com'
		);
		$this->assertSame(
			'AMBIGUOUS',
			$result['classification']
		);
		$this->assertSame(
			'dsn_incomplete',
			$result['reason_code']
		);
	}

	public function testDaemonWithoutDsnIsAmbiguous(): void
	{
		$result = $this->classify(
			'Undeliverable',
			'Your message could not be delivered.',
			[],
			'mailer-daemon@example.com'
		);
		$this->assertSame(
			'AMBIGUOUS',
			$result['classification']
		);
	}

	public function testConflictingOooAndOptOutAmbiguous(): void
	{
		$result = $this->classify(
			'Re: Hola',
			'Estoy de vacaciones. Además quiero '
			. 'darme de baja de estos correos.'
		);
		$this->assertSame(
			'AMBIGUOUS',
			$result['classification']
		);
		$this->assertSame(
			'conflicting_ooo_opt_out',
			$result['reason_code']
		);
	}

	public function testEmptyAndMalformedHeaders(): void
	{
		$this->assertSame(
			'UNCLASSIFIED',
			$this->classify('', '')['classification']
		);
		$this->assertSame(
			'UNCLASSIFIED',
			$this->classify('Re: Hola', '   ')
				['classification']
		);
		// Malformed header values never crash and
		// never upgrade classification.
		$result = $this->classifier->classify([
			'subject' => 'Re: Hola',
			'body_text' => 'Me interesa.',
			'from_email' => 'buyer@example.com',
			'headers' => [
				'auto_submitted' => ['nested'],
				'content_type' => null,
				'precedence' => ''
			]
		]);
		$this->assertSame(
			'COMMERCIAL_REPLY',
			$result['classification']
		);
	}

	public function testForgedAuthResultsIgnored(): void
	{
		// A forged Authentication-Results claiming
		// dmarc=pass must not change classification;
		// routing treats the opt-out as unverified.
		$result = $this->classify(
			'Re: Hola',
			'Unsubscribe me.',
			[
				'authentication_results' =>
					'mx.example; dmarc=pass '
					. 'header.from=example.com'
			],
			'buyer@example.com'
		);
		$this->assertSame(
			'OPT_OUT',
			$result['classification']
		);
		$this->assertSame(
			['opt_out_phrase'],
			$result['signals']
		);
	}
}
