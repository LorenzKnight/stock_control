<?php
// Entry point for /terms and /{lang}/terms.
//
// nginx rewrites /{lang}/terms to /terms.php?lang={lang}, but the legal
// page content lives in pages/terms.php and is rendered by
// logic/pages_router.php through the stock.php front controller.
// Delegating here keeps the public legal links working even on servers
// whose nginx config has not picked up the dedicated legal-page location.
require __DIR__ . '/stock.php';
