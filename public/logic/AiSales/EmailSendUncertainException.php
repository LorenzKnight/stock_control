<?php
namespace App\AiSales;

/**
 * The provider outcome is unknown: the message may or
 * may not have been accepted. SMTP cannot guarantee
 * exactly-once delivery, so uncertain sends are never
 * retried automatically and require manual resolution.
 */
class EmailSendUncertainException
    extends \RuntimeException
{
}
