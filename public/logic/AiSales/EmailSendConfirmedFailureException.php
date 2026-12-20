<?php
namespace App\AiSales;

/**
 * Email delivery failed before the provider could have
 * accepted the message (validation, configuration,
 * connection, authentication or recipient rejection).
 * Safe to retry manually after fixing the cause.
 */
class EmailSendConfirmedFailureException
    extends \RuntimeException
{
}
