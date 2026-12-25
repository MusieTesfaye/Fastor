<?php

declare(strict_types=1);

namespace Fastor\Attributes;

/**
 * One instance of the class is shared by all requests of a worker. Without it,
 * every request gets its own. Only for classes that keep no data of a request.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Singleton {}
