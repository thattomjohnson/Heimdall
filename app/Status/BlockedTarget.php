<?php

namespace App\Status;

use RuntimeException;

/**
 * heimdall-gusgato: a status check address the checker refuses to call.
 */
class BlockedTarget extends RuntimeException
{
}
