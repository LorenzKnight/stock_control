<?php

namespace App\AiSales;

/**
 * The agent request exceeded the timeout slice allocated to
 * its workflow stage. Distinct from other agent failures so
 * callers can defer the stage (restore its previous status
 * for a later retry) instead of marking it failed when the
 * request simply ran out of its global time budget.
 */
class AiSalesAgentTimeoutException extends \RuntimeException
{
}
