<?php

namespace GlpiPlugin\Mist\Sync;

interface SiteStore
{
    /** @param list<array{site_key: string, name: string, address: string, timezone: string}> $sites */
    public function upsert(array $sites, string $now): void;

    /** @param list<string> $seen */
    public function markMissing(array $seen, string $now): void;

    /** @return array<string, array{entities_id: int, locations_id: int, is_missing: bool}> */
    public function mapping(): array;
}
