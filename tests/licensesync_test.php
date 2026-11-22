<?php

require __DIR__ . '/bootstrap.php';
load_src('Mist/ClientException', 'Mist/LicenseSource', 'Mist/Parsers', 'Sync/LicenseSync');

use GlpiPlugin\Mist\Mist\ClientException;
use GlpiPlugin\Mist\Mist\LicenseSource;
use GlpiPlugin\Mist\Sync\LicenseSync;

final class FakeLic implements LicenseSource
{
    public int $calls = 0;
    public function __construct(public ?array $lic = null, public ?array $use = null, public ?string $fail = null)
    {
        $this->lic ??= json_decode((string) file_get_contents(__DIR__ . '/fixtures/licenses.json'), true);
        $this->use ??= json_decode((string) file_get_contents(__DIR__ . '/fixtures/license_usages.json'), true);
    }
    public function licenses(): array { $this->calls++; if ($this->fail === 'licenses') { throw new ClientException('Mist /licenses answered HTTP 403'); } return $this->lic; }
    public function licenseUsages(): array { $this->calls++; if ($this->fail === 'usages') { throw new ClientException('Mist /licenses/usages answered HTTP 500'); } return $this->use; }
}

$saved = [];
$save = static function (array $subs, array $summary, array $usages, string $now) use (&$saved): void {
    $saved[] = compact('subs', 'summary', 'usages', 'now');
};

$r = (new LicenseSync(new FakeLic(), $save))->run('2026-11-22 10:00:00');
check('success saves exactly once', count($saved) === 1);
check('saved the 3 subscriptions, the org summary and 2 site rows', count($saved[0]['subs']) === 3 && $saved[0]['summary']['SUB-MAN'] === 395 && count($saved[0]['usages']) === 2);
check('the sync time is passed through', $saved[0]['now'] === '2026-11-22 10:00:00');
check('run returns the counts', $r === ['subscriptions' => 3, 'sites' => 2]);

foreach (['usages', 'licenses'] as $which) {
    $saved = [];
    try {
        (new LicenseSync(new FakeLic(fail: $which), $save))->run('2026-11-22 10:00:00');
        check("{$which} failing propagates", false);
    } catch (ClientException $e) {
        check("{$which} failing propagates", true);
    }
    check("{$which} failing saves nothing", $saved === []);
}

$saved = [];
$r = (new LicenseSync(new FakeLic(lic: [], use: []), $save))->run('2026-11-22 10:00:00');
check('empty payloads still save, clearing the old data', count($saved) === 1 && $saved[0]['subs'] === [] && $saved[0]['summary'] === [] && $saved[0]['usages'] === [] && $r === ['subscriptions' => 0, 'sites' => 0]);

$saved = [];
$boom = static function (array $s, array $m, array $u, string $n): void { throw new RuntimeException('db down'); };
try {
    (new LicenseSync(new FakeLic(), $boom))->run('2026-11-22 10:00:00');
    check('a failing save propagates', false);
} catch (RuntimeException $e) {
    check('a failing save propagates', true);
}

done();
