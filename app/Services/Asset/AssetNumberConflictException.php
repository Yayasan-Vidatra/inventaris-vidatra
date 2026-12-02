<?php

namespace App\Services\Asset;

use RuntimeException;

/**
 * The generator could not find a free automatic number (every candidate it
 * tried is already taken), or a duplicate-number race outlived every retry.
 * {@see AssetWriteService} turns it into HTTP 409 — never a 500.
 */
class AssetNumberConflictException extends RuntimeException
{
}
