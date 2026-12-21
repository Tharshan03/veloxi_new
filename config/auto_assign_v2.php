<?php

return [
    /*
    | Auto-Assign V2 runtime switch (Phase 3N-A). OFF by default: the historical runtime is unchanged.
    | Independent from app_settings.auto_assign (legacy V1) so V1/V2 can be rolled back separately.
    */
    'enabled' => filter_var(env('AUTO_ASSIGN_V2_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
];
