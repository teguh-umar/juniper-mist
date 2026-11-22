<?php

namespace GlpiPlugin\Mist\Mist;

/**
 * The only place that talks HTTP to Mist. GET ONLY (spec D19): the current PGN token has
 * site-level write, and this plugin must never use it. ext-curl, not Guzzle (telegrambot's
 * bundled Guzzle 6 breaks GLPI's Guzzle 7, hub §7 2026-10-01). Proxy = GLPI core settings.
 */
final class Client implements MistSource, LicenseSource
{
    /** @var callable(string, array<string, string>, array<string, mixed>): array{status: int, body: string, headers: array<string, string>} */
    private $transport;

    /**
     * @param string $host  "api.ac2.mist.com", or a full base URL (tests use http://127.0.0.1:port)
     * @param array{host?: string, port?: int, userpwd?: string} $proxy
     */
    public function __construct(
        private string $host,
        private string $token,
        private string $org_key,
        ?callable $transport = null,
        private array $proxy = [],
        private int $timeout = 30,
        private int $page_limit = 1000,
    ) {
        $this->transport = $transport ?? $this->curlTransport(...);
    }

    /** Pure. @param array<string, mixed> $cfg $CFG_GLPI */
    public static function proxyFromGlpi(array $cfg): array
    {
        $name = trim((string) ($cfg['proxy_name'] ?? ''));
        if ($name === '') {
            return [];
        }
        $out = ['host' => $name, 'port' => (int) ($cfg['proxy_port'] ?? 0)];
        $user = (string) ($cfg['proxy_user'] ?? '');
        if ($user !== '') {
            $pass = (string) ($cfg['proxy_passwd_clear'] ?? '');
            $out['userpwd'] = rawurlencode($user) . ':' . rawurlencode($pass);
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function self(): array
    {
        $data = $this->getJson('/api/v1/self');
        if (array_is_list($data)) {
            throw new ClientException('Mist /self has an unexpected shape');
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $self
     * @return list<array{org_id: string, name: string, role: string, scope: string}>
     */
    public function orgPrivileges(array $self): array
    {
        $out = [];
        foreach ((array) ($self['privileges'] ?? []) as $p) {
            if (is_array($p) && in_array($p['scope'] ?? '', ['org', 'orgsites'], true)) {
                $out[] = [
                    'org_id' => (string) ($p['org_id'] ?? ''),
                    'name'   => (string) ($p['name'] ?? ''),
                    'role'   => (string) ($p['role'] ?? ''),
                    'scope'  => (string) $p['scope'],
                ];
            }
        }
        return $out;
    }

    public function sites(): array
    {
        return $this->getAllPages('/api/v1/orgs/' . rawurlencode($this->org()) . '/sites', []);
    }

    public function inventory(): array
    {
        return $this->getAllPages('/api/v1/orgs/' . rawurlencode($this->org()) . '/inventory', []);
    }

    public function stats(): array
    {
        return $this->getAllPages('/api/v1/orgs/' . rawurlencode($this->org()) . '/stats/devices', ['type' => 'all']);
    }

    public function licenses(): array
    {
        $data = $this->getJson('/api/v1/orgs/' . rawurlencode($this->org()) . '/licenses');
        if ($data !== [] && array_is_list($data)) {
            throw new ClientException('Mist /licenses has an unexpected shape');
        }
        return $data;
    }

    public function licenseUsages(): array
    {
        return $this->getAllPages('/api/v1/orgs/' . rawurlencode($this->org()) . '/licenses/usages', []);
    }

    private function org(): string
    {
        if ($this->org_key === '') {
            throw new ClientException('Mist organisation is not set (Setup > Juniper Mist > Test connection)');
        }
        return $this->org_key;
    }

    /**
     * Follows `page`. When Mist sends X-Page-Total (first page), fetches until that many rows
     * are collected and throws only if a page comes back empty before then (a short page is fine, Mist may cap
     * `limit`). Without the header, stops at the first page shorter than the limit. A failure
     * on ANY page throws: a partial list must never reach DeviceSync (hub §4).
     *
     * @param array<string, string> $query
     * @return list<array<string, mixed>>
     */
    private function getAllPages(string $path, array $query): array
    {
        $all   = [];
        $total = null;
        for ($page = 1; $page <= 100; $page++) {
            [$rows, $headers, $body] = $this->fetch($path, $query + ['limit' => (string) $this->page_limit, 'page' => (string) $page]);
            if (!array_is_list($rows) || str_starts_with(ltrim($body), '{')) {
                throw new ClientException("Mist {$path} has an unexpected shape (expected a list)");
            }
            if ($page === 1 && isset($headers['x-page-total']) && ctype_digit(trim((string) $headers['x-page-total']))) {
                $total = (int) trim((string) $headers['x-page-total']);
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw new ClientException("Mist {$path} has an unexpected shape (row is not an object)");
                }
                $all[] = $row;
            }
            if ($total !== null) {
                if (count($all) >= $total) {
                    return $all;
                }
                if (count($rows) === 0) {
                    throw new ClientException(sprintf('Mist %s returned %d of %d rows; refusing a partial list', $path, count($all), $total));
                }
                continue;
            }
            if (count($rows) < $this->page_limit) {
                return $all;
            }
        }
        throw new ClientException("Mist {$path} returned more than 100 pages; refusing a partial list");
    }

    /**
     * @param array<string, string> $query
     * @return array<mixed>
     */
    private function getJson(string $path, array $query = []): array
    {
        return $this->fetch($path, $query)[0];
    }

    /**
     * @param array<string, string> $query
     * @return array{0: array<mixed>, 1: array<string, string>, 2: string} decoded body, lower-cased headers, raw body
     */
    private function fetch(string $path, array $query = []): array
    {
        if ($this->host === '' || $this->token === '') {
            throw new ClientException('Mist host or API token is not configured');
        }
        $base = str_contains($this->host, '://') ? rtrim($this->host, '/') : 'https://' . $this->host;
        $url  = $base . $path . ($query !== [] ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
        try {
            $response = ($this->transport)($url, ['Authorization' => 'Token ' . $this->token, 'Accept' => 'application/json'], $this->proxy);
        } catch (ClientException $e) {
            throw new ClientException($this->redact($e->getMessage()));
        } catch (\Throwable $e) {
            throw new ClientException($this->redact(sprintf('Mist %s failed: %s', $path, $e->getMessage())));
        }
        $data = json_decode($response['body'], true);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $detail = is_array($data) && is_scalar($data['detail'] ?? null) ? ': ' . $data['detail'] : '';
            throw new ClientException($this->redact(sprintf('Mist %s answered HTTP %d%s', $path, $response['status'], $detail)));
        }
        if (!is_array($data)) {
            throw new ClientException("Mist {$path} response is not JSON");
        }
        return [$data, array_change_key_case((array) ($response['headers'] ?? []), CASE_LOWER), $response['body']];
    }

    private function redact(string $text): string
    {
        if ($this->org_key !== '') {
            $text = str_replace([rawurlencode($this->org_key), $this->org_key], '{org}', $text);
        }
        return $this->token === '' ? $text : str_replace($this->token, '***', $text);
    }

    /**
     * @param array<string, string> $headers
     * @param array{host?: string, port?: int, userpwd?: string} $proxy
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function curlTransport(string $url, array $headers, array $proxy): array
    {
        $lines = [];
        $resp_headers = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET        => true,
            CURLOPT_HTTPHEADER     => $lines,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$resp_headers): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $resp_headers[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ];
        if (($proxy['host'] ?? '') !== '') {
            $opts[CURLOPT_PROXY]     = $proxy['host'];
            $opts[CURLOPT_PROXYPORT] = (int) ($proxy['port'] ?? 0);
            if (($proxy['userpwd'] ?? '') !== '') {
                $opts[CURLOPT_PROXYUSERPWD] = $proxy['userpwd'];
            }
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        if ($body === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException($error);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => (string) $body, 'headers' => $resp_headers];
    }
}
