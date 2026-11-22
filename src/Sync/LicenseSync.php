<?php

namespace GlpiPlugin\Mist\Sync;

use GlpiPlugin\Mist\Mist\LicenseSource;
use GlpiPlugin\Mist\Mist\Parsers;

/**
 * Reads both licence endpoints and parses them FIRST; only then calls $save. Any failure before that
 * leaves the stored set untouched (hub §4: a partial set must never replace a good one).
 */
final class LicenseSync
{
    /** @param callable(list<array<string, mixed>>, array<string, int>, list<array<string, mixed>>, string): void $save */
    public function __construct(private LicenseSource $source, private $save)
    {
    }

    /** @return array{subscriptions: int, sites: int} */
    public function run(string $now): array
    {
        $licenses = Parsers::licenses($this->source->licenses());
        $usages   = Parsers::licenseUsages($this->source->licenseUsages());
        ($this->save)($licenses['subscriptions'], $licenses['summary'], $usages, $now);
        return ['subscriptions' => count($licenses['subscriptions']), 'sites' => count($usages)];
    }
}
