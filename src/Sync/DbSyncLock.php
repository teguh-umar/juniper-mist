<?php

namespace GlpiPlugin\Mist\Sync;

/** MySQL named lock, per connection. The name is a plugin constant, never user input. */
final class DbSyncLock
{
    public function __construct(private string $name = 'plugin_mist_sync')
    {
    }

    public function acquire(int $timeout_seconds): bool
    {
        global $DB;

        $result = $DB->doQuery(sprintf("SELECT GET_LOCK('%s', %d) AS l", $this->name, max(0, $timeout_seconds)));
        $row    = $result ? $result->fetch_assoc() : null;
        return (int) ($row['l'] ?? 0) === 1;
    }

    public function release(): void
    {
        global $DB;

        $DB->doQuery(sprintf("SELECT RELEASE_LOCK('%s')", $this->name));
    }
}
