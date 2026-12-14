<?php

declare(strict_types=1);

namespace App\Support\External;

use RuntimeException;

/**
 * A preset file that doesn't parse or breaks the format's rules (D162).
 */
final class ExternalPresetInvalid extends RuntimeException {}
