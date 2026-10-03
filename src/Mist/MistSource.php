<?php

namespace GlpiPlugin\Mist\Mist;

/** What DeviceSync reads from Mist. Each method returns every page, or throws. */
interface MistSource
{
    /** @return list<array<string, mixed>> */
    public function sites(): array;

    /** @return list<array<string, mixed>> */
    public function inventory(): array;

    /** @return list<array<string, mixed>> */
    public function stats(): array;
}
