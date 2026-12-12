<?php

namespace App\AiSales;

use PHPMailer\PHPMailer\PHPMailer;

class SalesEmailSender
{
	/**
	 * Normalize a Message-ID to <id> form, or null.
	 */
	public static function normalizeMessageId(
		?string $messageId
	): ?string {
		$id = trim((string)$messageId, " <> \t\n\r");

		return $id === '' ? null : '<' . $id . '>';
	}

	public static function generateMessageId(
		string $fromEmail
	): string {
		$domain = substr(
			strrchr($fromEmail, '@') ?: '@localhost',
			1
		);

		return '<ai-sales-' .
			bin2hex(random_bytes(16)) .
			'@' . $domain . '>';
	}

	/**
	 * References chain for a reply: the source message's
	 * own References plus the source Message-ID, in
	 * order, deduplicated.
	 */
	public static function buildReferences(
		?string $sourceReferences,
		?string $sourceMessageId
	): ?string {
		$ids = [];

		foreach (
			preg_split(
				'/\s+/',
				trim((string)$sourceReferences)
			) ?: [] as $part
		) {
			$normalized = self::normalizeMessageId($part);
			if ($normalized !== null) {
				$ids[$normalized] = true;
			}
		}

		$source = self::normalizeMessageId(
			$sourceMessageId
		);
		if ($source !== null) {
			$ids[$source] = true;
		}

		return $ids === []
			? null
			: implode(' ', array_keys($ids));
	}

	public function send(
		string $to,
		string $subject,
		string $message,
		?string $inReplyTo = null,
		?string $references = null
	): array {
		$to =
			trim(
				$to
			);

		$subject =
			trim(
				$subject
			);

		$message =
			trim(
				$message
			);


		if (
			$to === '' ||
			!filter_var(
				$to,
				FILTER_VALIDATE_EMAIL
			)
		) {
			throw new EmailSendConfirmedFailureException(
				"Invalid sales email recipient."
			);
		}


		if ($subject === '') {
			throw new EmailSendConfirmedFailureException(
				"Sales email subject is required."
			);
		}


		if ($message === '') {
			throw new EmailSendConfirmedFailureException(
				"Sales email message is required."
			);
		}


		$requiredEnv = [
			"SMTP_HOST",
			"SMTP_PORT",
			"SMTP_USER",
			"SMTP_PASS",
			"AI_SALES_FROM_EMAIL",
			"AI_SALES_FROM_NAME"
		];


		foreach ($requiredEnv as $key) {

			if (
				empty(
					$_ENV[$key]
				)
			) {
				throw new EmailSendConfirmedFailureException(
					"Missing email configuration: {$key}."
				);
			}
		}


		$fromEmail =
			trim(
				(string)$_ENV["AI_SALES_FROM_EMAIL"]
			);

		$fromName =
			trim(
				(string)$_ENV["AI_SALES_FROM_NAME"]
			);


		if (
			!filter_var(
				$fromEmail,
				FILTER_VALIDATE_EMAIL
			)
		) {
			throw new EmailSendConfirmedFailureException(
				"Invalid AI Sales sender email."
			);
		}


		$mail =
			new PHPMailer(
				true
			);


		try {

			$mail->isSMTP();

			$mail->Host =
				$_ENV["SMTP_HOST"];

			$mail->SMTPAuth =
				true;

			$mail->Username =
				$_ENV["SMTP_USER"];

			$mail->Password =
				$_ENV["SMTP_PASS"];

			$mail->Port =
				(int)$_ENV["SMTP_PORT"];


			$smtpSecure =
				strtolower(
					trim(
						(string)($_ENV["SMTP_SECURE"] ?? "tls")
					)
				);


			if ($smtpSecure === "ssl") {

				$mail->SMTPSecure =
					PHPMailer::ENCRYPTION_SMTPS;

			} else {

				$mail->SMTPSecure =
					PHPMailer::ENCRYPTION_STARTTLS;
			}


			$mail->CharSet =
				"UTF-8";


			$mail->setFrom(
				$fromEmail,
				$fromName
			);


			$mail->addAddress(
				$to
			);


			$mail->isHTML(
				false
			);


			$mail->Subject =
				$subject;

			$mail->Body =
				$message;

                
            $mail->addCustomHeader(
                "X-AllStockControl-Source",
                "ai-sales"
            );

			$mail->Timeout = 30;

			// We generate and persist the Message-ID so
			// replies can be matched even if local
			// persistence after sending fails.
			$mail->MessageID =
				self::generateMessageId($fromEmail);

			$normalizedInReplyTo =
				self::normalizeMessageId($inReplyTo);

			if ($normalizedInReplyTo !== null) {
				$mail->addCustomHeader(
					"In-Reply-To",
					$normalizedInReplyTo
				);
			}

			$normalizedReferences =
				self::buildReferences(
					$references,
					null
				);

			if ($normalizedReferences !== null) {
				$mail->addCustomHeader(
					"References",
					$normalizedReferences
				);
			}

			$mail->send();


			$providerMessageId =
				self::normalizeMessageId(
					(string)$mail->getLastMessageID()
				) ?? $mail->MessageID;


			return [
				"provider_message_id" =>
					$providerMessageId,
				"in_reply_to" => $normalizedInReplyTo,
				"references" => $normalizedReferences
			];

		} catch (\Throwable $e) {
			// SMTP cannot guarantee exactly-once
			// delivery. Only failures that clearly
			// happen before DATA acceptance are
			// confirmed; everything else is uncertain
			// and must not be retried automatically.
			$detail = strtolower($e->getMessage());

			$confirmedPatterns = [
				'could not connect',
				'connection refused',
				'could not authenticate',
				'authentication failed',
				'invalid address',
				'recipient address rejected',
				'mailbox unavailable',
				'user unknown',
				'could not instantiate mail function'
			];

			foreach ($confirmedPatterns as $pattern) {
				if (str_contains($detail, $pattern)) {
					throw new
						EmailSendConfirmedFailureException(
							'Email delivery failed ' .
							'before provider acceptance.',
							0,
							$e
						);
				}
			}

			throw new EmailSendUncertainException(
				'Email delivery outcome is uncertain.',
				0,
				$e
			);
		}
	}
}