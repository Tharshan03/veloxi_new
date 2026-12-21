<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Auto-Assign V2 configuration is missing or invalid (e.g. app_settings.max_active_orders).
 * The engine must stop instead of substituting a default value.
 */
class AutoAssignV2ConfigurationException extends RuntimeException
{
}
