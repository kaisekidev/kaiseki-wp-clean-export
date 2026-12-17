<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\CleanExport;

use RuntimeException;

/**
 * Ctrl-C, a closed terminal or a stop signal. As an exception, it passes every place that has to clean up.
 */
final class Interrupted extends RuntimeException
{
}
