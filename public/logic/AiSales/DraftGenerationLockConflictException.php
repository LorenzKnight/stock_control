<?php
namespace App\AiSales;

/**
 * The per-conversation advisory lock is held by another
 * generation. Recoverable without consuming a job
 * attempt.
 */
class DraftGenerationLockConflictException
    extends \RuntimeException
{
}
