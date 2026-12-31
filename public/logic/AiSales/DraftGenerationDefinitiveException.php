<?php
namespace App\AiSales;

/**
 * Draft generation cannot succeed for this source
 * message with the current data (missing or inconsistent
 * conversation, lead, company or contact). Retrying
 * would not help; the job ends FAILED.
 *
 * Carries safe structured diagnostics for the failed
 * attempt (stage, failure category, correlation id,
 * validation reason codes, whether the deterministic
 * fallback was attempted and whether usable
 * personalization evidence existed). Diagnostics belong
 * to the job/attempt, never to the preserved existing
 * draft, whose generation metadata is not overwritten.
 * No prompts, credentials or provider responses.
 */
class DraftGenerationDefinitiveException
    extends \Exception
{
    /** @var array<string,mixed> */
    private array $diagnostics;

    /** @param array<string,mixed> $diagnostics */
    public function __construct(
        string $message,
        array $diagnostics = []
    ) {
        parent::__construct($message);
        $this->diagnostics = $diagnostics;
    }

    /** @return array<string,mixed> */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    /**
     * Controlled one-line encoding persisted on the job
     * (last_error) and parsed back by
     * SalesOutreachJobRepository::publicView(). Only
     * allowlisted keys with safe token values survive.
     */
    public function encodedDiagnostics(): string
    {
        $allowed = [
            'stage', 'failure_category', 'correlation_id',
            'validation_codes', 'fallback_attempted',
            'usable_personalization_evidence',
        ];
        $parts = [];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $this->diagnostics)) {
                continue;
            }
            $value = $this->diagnostics[$key];
            if (is_array($value)) {
                $value = implode(',', array_map(
                    static fn ($v) => preg_replace(
                        '/[^A-Za-z0-9_.-]/', '', (string)$v
                    ),
                    $value
                ));
            } elseif (is_bool($value)) {
                $value = $value ? '1' : '0';
            } else {
                $value = preg_replace(
                    '/[^A-Za-z0-9_.-]/', '', (string)$value
                );
            }
            if ($value !== '' && $value !== null) {
                $parts[] = $key . '=' . $value;
            }
        }
        return $parts === []
            ? $this->getMessage()
            : $this->getMessage() . ' | ' . implode(' ', $parts);
    }
}
