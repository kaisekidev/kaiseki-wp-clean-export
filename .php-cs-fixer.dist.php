<?php

declare(strict_types=1);

use Kaiseki\CodingStandard\PhpCsFixer\Config;
use PhpCsFixer\Finder;

// Without server/export.php: it has to stay valid for PHP 8.1 and runs inside the eval() of WP-CLI.
$finder = Finder::create()
    ->in([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->exclude('tools');

return Config::get($finder);
