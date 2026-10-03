<?php

namespace GlpiPlugin\Mist\Sync;

interface DeviceStore
{
    /** @return array<string, array<string, mixed>> device_key => row (adoption_diff/signals decoded) */
    public function all(): array;

    /** Upsert by device_key. @param array<string, mixed> $row */
    public function save(array $row): void;

    /** Mark every row NOT in $seen as missing. @param list<string> $seen @return int newly missing */
    public function markMissing(array $seen, string $now): int;
}
