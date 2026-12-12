<?php
namespace App\AiSales;

/**
 * Draft generation cannot succeed for this source
 * message with the current data (missing or inconsistent
 * conversation, lead, company or contact). Retrying
 * would not help; the job ends FAILED.
 */
class DraftGenerationDefinitiveException
    extends \Exception
{
}
