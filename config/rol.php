<?php

return [
    // Keep production weekly RoL scoring restricted to designated fictional learners until GTA approves live use.
    'production_enabled' => (bool) env('GTA_ROL_PRODUCTION_ENABLED', false),
];
