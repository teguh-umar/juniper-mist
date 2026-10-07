<?php

namespace GlpiPlugin\Mist;

/** Pure validation of a connection form (spec §5, §9.1). Callers inject the session and crypto. */
final class ConnectionInput
{
    /**
     * @param array<string, mixed>      $post
     * @param array<string, mixed>|null $stored      the existing row, or null when adding
     * @param callable(int): bool       $entity_ok   Session::haveAccessToEntity()
     * @param callable(string): string  $encrypt     GLPIKey::encrypt()
     * @param list<string>              $hosts
     * @return array{values: array<string, mixed>, errors: list<string>}
     */
    public static function sanitize(array $post, ?array $stored, callable $entity_ok, callable $encrypt, array $hosts): array
    {
        $values = [];
        $errors = [];

        $name = trim((string) ($post['name'] ?? ($stored['name'] ?? '')));
        if ($name === '') {
            $errors[] = __('A connection needs a name', 'mist');
        } else {
            $values['name'] = mb_substr($name, 0, 255);
        }

        // Root (0) may own a connection: the holding can run the shared organisation. A posted
        // entity is never trusted (suite rule 6).
        $entity = (int) ($post['entities_id'] ?? ($stored['entities_id'] ?? -1));
        if ($entity < 0 || !$entity_ok($entity)) {
            $errors[] = __('You cannot own a connection in that entity', 'mist');
        } else {
            $values['entities_id'] = $entity;
        }

        $host = trim((string) ($post['mist_host'] ?? ($stored['mist_host'] ?? '')));
        if (!in_array($host, $hosts, true)) {
            $errors[] = __('Unknown Mist API host', 'mist');
        } else {
            $values['mist_host'] = $host;
        }

        // The stored token is never echoed back: blank = keep, tick = clear.
        if (!empty($post['api_token_clear'])) {
            $values['api_token'] = '';
        } else {
            $token = trim((string) preg_replace('/^Token\s+/i', '', trim((string) ($post['api_token'] ?? ''))));
            if ($token !== '') {
                $values['api_token'] = $encrypt($token);
            }
        }

        // Absent key keeps the stored value (rename, massive action); an add defaults to active.
        $values['is_active'] = (int) !empty($post['is_active'] ?? ($stored['is_active'] ?? 1));

        return ['values' => $values, 'errors' => $errors];
    }
}
