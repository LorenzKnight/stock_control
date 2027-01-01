<?php

namespace App\AiSales;

/**
 * Deterministic inbound email classification
 * (Phase 5A-2). No AI provider is involved: the same
 * input always yields the same classification, reason
 * code and policy version.
 *
 * Classification is deliberately separate from match
 * status and processing status. This class only says
 * WHAT a message is; SalesMailboxProcessor decides
 * routing (commercial lifecycle, quarantine, hold or
 * suppression) from classification + matching.
 *
 * Precedence (first match wins):
 * 1. Structured delivery status (MIME DSN:
 *    multipart/report + delivery-status fields, or
 *    Final-Recipient/Action/Status lines). Status 5.x
 *    is HARD_BOUNCE, 4.x is SOFT_BOUNCE; a DSN shell
 *    without a usable status is AMBIGUOUS.
 * 2. Trusted automatic-mail metadata
 *    (Auto-Submitted != no): OUT_OF_OFFICE when strong
 *    absence phrases are present, else AUTO_REPLY.
 * 3. Strong out-of-office phrases (ES/EN/SV) in the
 *    subject or the unquoted body, unless a strong
 *    opt-out phrase is also present (conflicting
 *    manual signals are AMBIGUOUS, never guessed).
 * 4. Strong opt-out phrases (ES/EN/SV) in the subject
 *    or the unquoted body. Quoted previous messages
 *    never count: our own opt-out footer quoted back
 *    is not an opt-out request.
 * 5. Automatic-reply phrases, or list/bulk metadata
 *    (Precedence: bulk/list/junk, List-Id).
 * 6. Meaningful unquoted text: COMMERCIAL_REPLY.
 *    Routing still requires a matched conversation
 *    and the expected sender before any commercial
 *    action; an unmatched "commercial" message is
 *    quarantined, never acted on.
 * 7. Nothing meaningful: UNCLASSIFIED.
 *
 * Identity is never inferred here: the From header
 * and any Authentication-Results header are untrusted
 * input. Authentication-Results is not even read, so
 * a forged "dmarc=pass" cannot upgrade an opt-out or
 * bounce into an irreversible suppression. That
 * decision belongs to routing + human review.
 */
class SalesInboundClassifier
{
    public const POLICY_VERSION =
        'inbound-classifier-v1';

    public const COMMERCIAL_REPLY = 'COMMERCIAL_REPLY';
    public const OPT_OUT = 'OPT_OUT';
    public const OUT_OF_OFFICE = 'OUT_OF_OFFICE';
    public const AUTO_REPLY = 'AUTO_REPLY';
    public const HARD_BOUNCE = 'HARD_BOUNCE';
    public const SOFT_BOUNCE = 'SOFT_BOUNCE';
    public const AMBIGUOUS = 'AMBIGUOUS';
    public const UNCLASSIFIED = 'UNCLASSIFIED';

    /** @var string[] */
    public const CLASSIFICATIONS = [
        self::COMMERCIAL_REPLY,
        self::OPT_OUT,
        self::OUT_OF_OFFICE,
        self::AUTO_REPLY,
        self::HARD_BOUNCE,
        self::SOFT_BOUNCE,
        self::AMBIGUOUS,
        self::UNCLASSIFIED
    ];

    /**
     * @param array{
     *   subject?:?string, body_text?:?string,
     *   from_email?:?string,
     *   headers?:array<string,mixed>
     * } $message
     * @return array{
     *   classification:string, reason_code:string,
     *   policy_version:string, signals:string[],
     *   affected_recipient:?string
     * }
     */
    public function classify(array $message): array
    {
        $headers = [];
        foreach (
            ($message['headers'] ?? []) as $name => $value
        ) {
            if (is_string($value)) {
                $headers[strtolower(
                    str_replace('-', '_', (string)$name)
                )] = trim($value);
            }
        }

        $subject = trim((string)($message['subject'] ?? ''));
        $body = (string)($message['body_text'] ?? '');
        $fromEmail = strtolower(trim(
            (string)($message['from_email'] ?? '')
        ));
        $unquoted = self::unquotedText($body);
        $signals = [];

        // 1. Structured delivery status notification.
        $dsn = self::deliveryStatus(
            $headers,
            $body,
            $fromEmail
        );
        if ($dsn !== null) {
            return $this->result(
                $dsn['classification'],
                $dsn['reason_code'],
                $dsn['signals'],
                $dsn['affected_recipient']
            );
        }

        $autoSubmitted = strtolower(
            $headers['auto_submitted'] ?? ''
        );
        $isAutomatic = $autoSubmitted !== ''
            && !str_starts_with($autoSubmitted, 'no');
        if ($isAutomatic) {
            $signals[] = 'auto_submitted';
        }

        $ooo = self::matchesAny(
            self::OOO_PATTERNS,
            $subject . "\n" . $unquoted
        );
        $optOut = self::optOutSignal($subject, $unquoted);

        // 2. Trusted automatic metadata wins over body
        // phrases: an auto-reply quoting an opt-out
        // footer is still an auto-reply.
        if ($isAutomatic) {
            if ($ooo) {
                $signals[] = 'ooo_phrase';
                return $this->result(
                    self::OUT_OF_OFFICE,
                    'auto_submitted_ooo',
                    $signals
                );
            }
            return $this->result(
                self::AUTO_REPLY,
                'auto_submitted',
                $signals
            );
        }

        // 3/4. Manual absence vs opt-out. Both strong
        // signals together are conflicting: quarantine
        // for a human instead of guessing.
        if ($ooo && $optOut !== null) {
            return $this->result(
                self::AMBIGUOUS,
                'conflicting_ooo_opt_out',
                ['ooo_phrase', $optOut]
            );
        }
        if ($ooo) {
            return $this->result(
                self::OUT_OF_OFFICE,
                'ooo_phrase',
                ['ooo_phrase']
            );
        }
        if ($optOut !== null) {
            return $this->result(
                self::OPT_OUT,
                $optOut,
                [$optOut]
            );
        }

        // 5. Automatic-reply phrases / list metadata.
        if (self::matchesAny(
            self::AUTO_REPLY_PATTERNS,
            $subject . "\n" . $unquoted
        )) {
            return $this->result(
                self::AUTO_REPLY,
                'auto_reply_phrase',
                ['auto_reply_phrase']
            );
        }

        $precedence = strtolower(
            $headers['precedence'] ?? ''
        );
        if (
            in_array(
                $precedence,
                ['bulk', 'list', 'junk'],
                true
            )
            || ($headers['list_id'] ?? '') !== ''
        ) {
            return $this->result(
                self::AUTO_REPLY,
                'list_or_bulk_mail',
                ['list_or_bulk_metadata']
            );
        }

        if (
            str_starts_with($fromEmail, 'mailer-daemon@')
            || str_starts_with($fromEmail, 'postmaster@')
        ) {
            // A daemon address without structured DSN
            // fields proves nothing about delivery.
            return $this->result(
                self::AMBIGUOUS,
                'daemon_without_dsn',
                ['daemon_sender']
            );
        }

        // 6/7. Meaningful text vs nothing.
        if (self::meaningfulText($unquoted) !== '') {
            return $this->result(
                self::COMMERCIAL_REPLY,
                'no_automatic_signals',
                []
            );
        }

        return $this->result(
            self::UNCLASSIFIED,
            trim($subject) === ''
                ? 'empty_message'
                : 'empty_body',
            []
        );
    }

    /**
     * @param string[] $signals
     * @return array{
     *   classification:string, reason_code:string,
     *   policy_version:string, signals:string[],
     *   affected_recipient:?string
     * }
     */
    private function result(
        string $classification,
        string $reasonCode,
        array $signals,
        ?string $affectedRecipient = null
    ): array {
        return [
            'classification' => $classification,
            'reason_code' => $reasonCode,
            'policy_version' => self::POLICY_VERSION,
            'signals' => array_values(array_unique($signals)),
            'affected_recipient' => $affectedRecipient
        ];
    }

    /**
     * Parse structured DSN fields. Returns null when
     * the message carries no delivery-status structure
     * at all; a DSN shell without a usable status is
     * AMBIGUOUS, never a guessed bounce.
     *
     * @param array<string,string> $headers
     * @return ?array{
     *   classification:string, reason_code:string,
     *   signals:string[], affected_recipient:?string
     * }
     */
    private static function deliveryStatus(
        array $headers,
        string $body,
        string $fromEmail
    ): ?array {
        $contentType = strtolower(
            $headers['content_type'] ?? ''
        );
        $isReport = str_contains(
            $contentType,
            'multipart/report'
        ) && str_contains(
            $contentType,
            'delivery-status'
        );

        $finalRecipient = null;
        if (preg_match(
            '/^Final-Recipient:\s*(?:rfc822;\s*)?'
            . '([^\s;<>]+@[^\s;<>]+)/mi',
            $body,
            $match
        ) === 1) {
            $finalRecipient = strtolower(trim($match[1]));
        }

        $status = null;
        if (preg_match(
            '/^Status:\s*([245])\.(\d{1,3})\.(\d{1,3})/mi',
            $body,
            $match
        ) === 1) {
            $status = $match[1] . '.' . $match[2]
                . '.' . $match[3];
        }

        $action = null;
        if (preg_match(
            '/^Action:\s*(failed|delayed|delivered|'
            . 'relayed|expanded)/mi',
            $body,
            $match
        ) === 1) {
            $action = strtolower($match[1]);
        }

        $xFailed = strtolower(trim(
            $headers['x_failed_recipients'] ?? ''
        ));

        $structured = $isReport
            || ($finalRecipient !== null && $status !== null)
            || ($action !== null && $status !== null);

        if (!$structured) {
            if (
                $finalRecipient !== null
                || $xFailed !== ''
            ) {
                return [
                    'classification' => self::AMBIGUOUS,
                    'reason_code' => 'dsn_incomplete',
                    'signals' => ['dsn_incomplete'],
                    'affected_recipient' =>
                        $finalRecipient
                        ?? self::firstEmail($xFailed)
                ];
            }
            return null;
        }

        $recipient = $finalRecipient
            ?? self::firstEmail($xFailed);
        $signals = ['dsn_structured'];
        if ($isReport) {
            $signals[] = 'dsn_multipart_report';
        }

        if ($status !== null && $status[0] === '5') {
            return [
                'classification' => self::HARD_BOUNCE,
                'reason_code' => 'dsn_status_5xx',
                'signals' => $signals,
                'affected_recipient' => $recipient
            ];
        }
        if ($status !== null && $status[0] === '4') {
            return [
                'classification' => self::SOFT_BOUNCE,
                'reason_code' => 'dsn_status_4xx',
                'signals' => $signals,
                'affected_recipient' => $recipient
            ];
        }
        if ($action === 'failed') {
            return [
                'classification' => self::HARD_BOUNCE,
                'reason_code' => 'dsn_action_failed',
                'signals' => $signals,
                'affected_recipient' => $recipient
            ];
        }
        if ($action === 'delayed') {
            return [
                'classification' => self::SOFT_BOUNCE,
                'reason_code' => 'dsn_action_delayed',
                'signals' => $signals,
                'affected_recipient' => $recipient
            ];
        }

        return [
            'classification' => self::AMBIGUOUS,
            'reason_code' => 'dsn_incomplete',
            'signals' => $signals,
            'affected_recipient' => $recipient
        ];
    }

    private static function firstEmail(
        string $value
    ): ?string {
        if (preg_match(
            '/[^\s;<>]+@[^\s;<>]+/',
            $value,
            $match
        ) === 1) {
            return strtolower($match[0]);
        }
        return null;
    }

    /**
     * Strong opt-out signal code, or null. Subject-only
     * unsubscribe words count; body phrases must be in
     * unquoted text and not negated ("no quiero darme
     * de baja" is the opposite request).
     */
    private static function optOutSignal(
        string $subject,
        string $unquoted
    ): ?string {
        $normalizedSubject = self::normalize($subject);
        if (preg_match(
            '/^(re|fw|fwd|sv|vb)\s*:\s*/u',
            $normalizedSubject
        ) === 1) {
            $normalizedSubject = trim((string)preg_replace(
                '/^(re|fw|fwd|sv|vb)\s*:\s*/u',
                '',
                $normalizedSubject
            ));
        }
        if (in_array($normalizedSubject, [
            'unsubscribe', 'baja', 'darme de baja',
            'avregistrera', 'avregistrering', 'stop',
            'remove me', 'opt out', 'opt-out'
        ], true)) {
            return 'opt_out_subject';
        }

        foreach (self::OPT_OUT_PATTERNS as $pattern) {
            if (preg_match(
                $pattern,
                $unquoted,
                $match,
                PREG_OFFSET_CAPTURE
            ) !== 1) {
                continue;
            }
            $before = mb_substr(
                $unquoted,
                max(0, $match[0][1] - 40),
                min(40, $match[0][1])
            );
            if (preg_match(
                '/\b(no|not|never|nunca|inte|aldrig)\s+'
                . '(quiero|deseo|want|wish|vill|'
                . 'önskar)?\s*$/iu',
                trim($before)
            ) === 1) {
                continue;
            }
            return 'opt_out_phrase';
        }

        return null;
    }

    /**
     * Strip quoted history: ">" lines and everything
     * after common reply separators (ES/EN/SV). What
     * remains is what this sender actually wrote.
     */
    public static function unquotedText(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $lines = [];
        foreach (explode("\n", $body) as $line) {
            if (preg_match(
                '/^\s*>/',
                $line
            ) === 1) {
                continue;
            }
            if (preg_match(
                '/^(-{2,}\s*(Original Message|'
                . 'Mensaje original|Ursprungligt '
                . 'meddelande)\s*-{2,}|'
                . 'On .+ wrote:|El .+ escribió:|'
                . 'Den .+ skrev:)\s*$/iu',
                trim($line)
            ) === 1) {
                break;
            }
            $lines[] = $line;
        }
        return trim(implode("\n", $lines));
    }

    private static function meaningfulText(
        string $unquoted
    ): string {
        $text = trim((string)preg_replace(
            '/\s+/u',
            ' ',
            $unquoted
        ));
        // A signature-only or punctuation-only body is
        // not a commercial reply.
        return preg_match('/[\p{L}\p{N}]{2,}/u', $text) === 1
            ? $text
            : '';
    }

    private static function normalize(string $value): string
    {
        return trim(mb_strtolower((string)preg_replace(
            '/\s+/u',
            ' ',
            $value
        )));
    }

    /** @param string[] $patterns */
    private static function matchesAny(
        array $patterns,
        string $text
    ): bool {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }
        return false;
    }

    /** @var string[] */
    private const OOO_PATTERNS = [
        // EN
        '/\bout of (the )?office\b/iu',
        '/\b(on|away on) (annual )?leave\b/iu',
        '/\baway from (my )?(desk|office|email)\b/iu',
        '/\b(i am|i\'m) (currently )?(away|on vacation|'
            . 'on holiday)\b/iu',
        '/\breturn(ing)? to (the )?office on\b/iu',
        // ES
        '/\bfuera de la oficina\b/iu',
        '/\bestoy de vacaciones\b/iu',
        '/\bde vacaciones hasta\b/iu',
        '/\bno estaré en la oficina\b/iu',
        '/\bausente de la oficina\b/iu',
        '/\brespuesta automática:?\s*(fuera|ausencia)/iu',
        // SV
        '/\bfrånvarande från kontoret\b/iu',
        '/\bjag är på semester\b/iu',
        '/\bpå semester till\b/iu',
        '/\bär frånvarande\b/iu',
        '/\båterkommer (den|till kontoret)\b/iu',
        '/\bautomatiskt svar:?\s*(frånvaro|semester)/iu'
    ];

    /** @var string[] */
    private const AUTO_REPLY_PATTERNS = [
        '/\bauto(matic|mated)?[-\s]?reply\b/iu',
        '/\bauto[-\s]?response\b/iu',
        '/\bthis is an automated (message|response|'
            . 'email)\b/iu',
        '/\bdo not reply to this (email|message)\b/iu',
        '/\brespuesta automática\b/iu',
        '/\bmensaje automático\b/iu',
        '/\bno responda a este (correo|mensaje)\b/iu',
        '/\bautomatiskt svar\b/iu',
        '/\bdetta är ett automatiskt (meddelande|svar)\b/iu',
        '/\bsvara inte på detta (mejl|meddelande)\b/iu'
    ];

    /** @var string[] */
    private const OPT_OUT_PATTERNS = [
        // EN
        '/\bunsubscribe( me)?\b/iu',
        '/\bremove me from\b/iu',
        '/\bstop (emailing|sending|contacting) (me|us)\b/iu',
        '/\bdo not (email|contact) (me|us) again\b/iu',
        '/\bopt[-\s]?out\b/iu',
        // ES
        '/\bdarme de baja\b/iu',
        '/\bquiero (la )?baja\b/iu',
        '/\bdejen de (escribir|enviar|contactar)/iu',
        '/\bno quiero recibir (más )?'
            . '(correos|emails|mensajes|comunicaciones)\b/iu',
        '/\bno me (escriban|envíen|contacten) más\b/iu',
        '/\bborren mi (correo|email|dirección)\b/iu',
        // SV
        '/\bavregistrera mig\b/iu',
        '/\bsluta skicka\b/iu',
        '/\bjag vill inte (få|ha) (fler )?'
            . '(mejl|e-post|meddelanden)\b/iu',
        '/\bta bort mig från\b/iu',
        '/\bavsluta prenumerationen\b/iu'
    ];
}
