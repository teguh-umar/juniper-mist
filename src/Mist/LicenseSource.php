<?php

namespace GlpiPlugin\Mist\Mist;

/** What LicenseSync reads from Mist. GET only; a failure throws, never a partial answer. */
interface LicenseSource
{
    /** @return array<string, mixed> the decoded /licenses object */
    public function licenses(): array;

    /** @return list<array<string, mixed>> every row of /licenses/usages */
    public function licenseUsages(): array;
}
