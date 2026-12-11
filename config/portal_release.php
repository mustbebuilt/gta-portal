<?php

return [
    'build' => env('GTA_PORTAL_BUILD', 'Pack 110'),
    'privacy_statement_url' => env('GTA_PRIVACY_STATEMENT_URL', \App\Support\PortalPrivacy::STATEMENT_URL),
    'cp78_pdf_url' => env('GTA_CP78_PDF_URL', \App\Support\PortalPrivacy::STATEMENT_URL),
];
