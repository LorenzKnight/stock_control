<?php
// Entry point for /gdpr and /{lang}/gdpr.
//
// nginx rewrites /{lang}/gdpr to /gdpr.php?lang={lang}, but the legal
// page content lives in pages/gdpr.php and is rendered by
// logic/pages_router.php through the stock.php front controller.
// Delegating here keeps the public legal links working even on servers
// whose nginx config has not picked up the dedicated legal-page location.
require __DIR__ . '/stock.php';
