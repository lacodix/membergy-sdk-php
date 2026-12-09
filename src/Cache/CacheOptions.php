<?php

declare(strict_types=1);

namespace Lacodix\MembergySdk\Cache;

use InvalidArgumentException;

final readonly class CacheOptions
{
    public const DEFAULT_WEBSITE_TTL = 900;

    public const MIN_WEBSITE_TTL = 300;

    /** @var array<string, int> */
    public array $resourceTtls;

    /**
     * @param  array<string, int>  $resourceTtls
     */
    public function __construct(
        public string $prefix = 'membergy-sdk',
        public int $defaultTtl = 300,
        public int $staleTtl = 86400,
        array $resourceTtls = [],
        public int $websiteTtl = self::DEFAULT_WEBSITE_TTL,
        public bool $websiteEnabled = true,
    ) {
        if ($this->prefix === '' || preg_match('/^[a-zA-Z0-9._:-]+$/', $this->prefix) !== 1) {
            throw new InvalidArgumentException('The Membergy cache prefix is invalid.');
        }

        if ($this->defaultTtl < 0 || $this->staleTtl < 0) {
            throw new InvalidArgumentException('Membergy cache TTL values cannot be negative.');
        }

        if ($this->websiteEnabled && $this->websiteTtl < self::MIN_WEBSITE_TTL) {
            throw new InvalidArgumentException('The Membergy website cache TTL must be at least 300 seconds when enabled.');
        }

        foreach ($resourceTtls as $resource => $ttl) {
            if (
                ! is_string($resource)
                || preg_match('/^[a-z0-9-]+$/', $resource) !== 1
                || ! is_int($ttl)
                || $ttl < 0
            ) {
                throw new InvalidArgumentException('Membergy resource cache TTLs must be non-negative integers.');
            }
        }

        $this->resourceTtls = $resourceTtls;
    }

    public function ttlFor(string $resource): int
    {
        return $this->resourceTtls[$resource] ?? $this->defaultTtl;
    }
}
