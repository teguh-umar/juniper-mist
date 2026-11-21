<?php

namespace GlpiPlugin\Mist\Sync;

use GlpiPlugin\Mist\Assets\AssetGateway;
use GlpiPlugin\Mist\Assets\AssetPlanner;
use GlpiPlugin\Mist\EntityScope;
use GlpiPlugin\Mist\Matching\Resolver;
use GlpiPlugin\Mist\Mist\MistSource;
use GlpiPlugin\Mist\Mist\Parsers;
use GlpiPlugin\Mist\State;

/** One asset sync (spec §7). All GETs finish before the first write; a failure writes nothing. */
final class DeviceSync
{
    /** @var callable(string): string */
    private $itemtype_for;

    /** @var callable(string): list<string> */
    private $supported_for;

    /** @var list<string> */
    private array $errors = [];

    /**
     * @param list<string> $enabled
     * @param list<int>    $scope
     */
    public function __construct(
        private MistSource $source,
        private SiteStore $sites,
        private DeviceStore $devices,
        private Resolver $resolver,
        private AssetGateway $gateway,
        callable $itemtype_for,
        callable $supported_for,
        private array $enabled,
        private int $connection_entity,
        /** @var list<int> connection entity + descendants */
        private array $scope,
    ) {
        $this->itemtype_for  = $itemtype_for;
        $this->supported_for = $supported_for;
    }

    /** @return list<string> first write errors of the last run (for the log) */
    public function lastErrors(): array
    {
        return array_slice($this->errors, 0, 20);
    }

    /** @return array<string, int> */
    public function run(string $now): array
    {
        // 1. Read everything first (Review Focus 3).
        $sites  = Parsers::sites($this->source->sites());
        $parsed = Parsers::devices($this->source->inventory(), $this->source->stats());

        $c = array_fill_keys(['sites', 'fetched', 'skipped', 'created', 'updated', 'adopted', 'unchanged', 'review', 'site_unmapped', 'trashed', 'pending', 'missing'], 0);
        $c['sites']   = count($sites);
        $c['fetched'] = count($parsed['devices']);
        $c['skipped'] = $parsed['skipped'];

        // 2. Sites.
        $this->sites->upsert($sites, $now);
        $this->sites->markMissing(array_column($sites, 'site_key'), $now);
        $map      = $this->sites->mapping();
        $existing = $this->devices->all();

        // 3. Devices.
        foreach ($parsed['devices'] as $dev) {
            $row = $existing[$dev['device_key']] ?? [];
            $out = $this->one($dev, $row, $map, $now);
            $this->devices->save($out['row']);
            $c[$out['count']]++;
        }

        // 4. Missing - only reached after a complete pull.
        $c['missing'] = $this->devices->markMissing(array_column($parsed['devices'], 'device_key'), $now);
        return $c;
    }

    /**
     * @param array<string, mixed> $dev
     * @param array<string, mixed> $row
     * @param array<string, array{entities_id: int, locations_id: int, is_missing: bool}> $map
     * @return array{row: array<string, mixed>, count: string}
     */
    private function one(array $dev, array $row, array $map, string $now): array
    {
        $link = [
            'itemtype'      => (string) ($row['itemtype'] ?? ''),
            'items_id'      => (int) ($row['items_id'] ?? 0),
            'is_manual'     => (int) ($row['is_manual'] ?? 0),
            'match_source'  => (string) ($row['match_source'] ?? ''),
            'is_adopted'    => (int) ($row['is_adopted'] ?? 0),
            'adoption_diff' => (array) ($row['adoption_diff'] ?? []),
        ];
        $site       = $map[$dev['site_key']] ?? null;
        // A mapping that drifted outside the connection's entities (owner entity changed) counts as unmapped.
        $mapped     = $site !== null && !empty($site['is_mapped']) && !$site['is_missing'] && EntityScope::inScope((int) $site['entities_id'], $this->scope);
        $locations  = $mapped ? (int) $site['locations_id'] : 0;
        $row_entity = EntityScope::stamp((int) ($site['entities_id'] ?? 0), $mapped, $this->connection_entity);
        $target     = ($this->itemtype_for)((string) $dev['device_type']);
        $decision   = $this->resolver->decide($dev + $link, $mapped, $target, $this->scope);

        $signals = [];


        $out = $dev + [
            'entities_id'      => $row_entity,
            'itemtype'         => $decision['itemtype'],
            'items_id'         => $decision['items_id'],
            'match_state'      => $decision['state'],
            'match_source'     => $decision['source'],
            'review_reason'    => $decision['reason'],
            'is_manual'        => $decision['unpin'] ? 0 : $link['is_manual'],
            'is_adopted'       => $link['is_adopted'],
            'adoption_diff'    => $link['adoption_diff'],
            'signals'          => $signals,
            'is_missing'       => 0,
            'missing_since'    => null,
            'last_error'       => '',
            'last_sync'        => $now,
            'status_synced_at' => $now,
        ];
        $count = match ($decision['state']) {
            State::SITE_UNMAPPED => 'site_unmapped',
            State::TRASHED       => 'trashed',
            State::REVIEW        => 'review',
            default              => 'unchanged',
        };

        try {
            $desired = AssetPlanner::desired($dev, $locations);
            if ($decision['action'] === 'create') {
                $supported = ($this->supported_for)($decision['itemtype']);
                $plan = AssetPlanner::plan('create', $desired, null, $this->enabled, $supported, [], []);
                $out['items_id'] = $this->gateway->create($decision['itemtype'], [
                    'entities_id'  => (int) $site['entities_id'],
                    'locations_id' => $locations,
                    'serial'       => (string) $dev['serial'],
                    'model'        => (string) $dev['model'],
                ], $plan['write']);
                $count = 'created';
            } elseif ($decision['action'] === 'update') {
                $supported = ($this->supported_for)($decision['itemtype']);
                $current   = $this->gateway->current($decision['itemtype'], $decision['items_id']);
                $mode      = $decision['adopt'] ? 'adopt' : 'update';
                $plan = AssetPlanner::plan($mode, $desired, $current['values'], $this->enabled, $supported, $mode === 'adopt' ? [] : $link['adoption_diff'], $current['locked']);
                // The asset stays where it is; a different Mist-mapped entity is only reported, and it persists until they match.
                $asset_entity = (int) ($current['values']['_entities_id'] ?? 0);
                if ($asset_entity !== (int) $site['entities_id']) {
                    $signals['entity'] = ['glpi' => (string) $asset_entity, 'mist' => (string) (int) $site['entities_id']];
                }
                $out['signals'] = $plan['signals'] + $signals;
                if ($decision['adopt']) {
                    // Lock first: once the asset is Mist-owned, a human value must already be protected and recorded.
                    if ($plan['lock'] !== []) {
                        $this->gateway->lock($decision['itemtype'], $decision['items_id'], $plan['lock']);
                    }
                    $out['adoption_diff'] = $plan['adoption_diff'];
                    $out['is_adopted']    = 1;
                    $this->gateway->update($decision['itemtype'], $decision['items_id'], $plan['write'], true);
                    $count = 'adopted';
                } else {
                    if ($plan['write'] !== []) {
                        $this->gateway->update($decision['itemtype'], $decision['items_id'], $plan['write'], false);
                    }
                    if ($plan['lock'] !== []) {
                        $this->gateway->lock($decision['itemtype'], $decision['items_id'], $plan['lock']);
                    }
                    $out['adoption_diff'] = $plan['adoption_diff'];
                    $count = $plan['write'] !== [] ? 'updated' : 'unchanged';
                }
            }
        } catch (\Throwable $e) {
            // Any failure is this device's alone: the run must finish and reach markMissing.
            $this->errors[] = $dev['device_key'] . ': ' . $e->getMessage();
            $out['match_state'] = State::PENDING;
            $out['last_error']  = $e->getMessage();
            if ($decision['action'] === 'create') {
                // Nothing was created: fall back to the stored link. An update's asset exists, so its link stays.
                $out['itemtype']     = $link['itemtype'];
                $out['items_id']     = $link['items_id'];
                $out['match_source'] = $link['match_source'];
            }
            $count = 'pending';
        }
        return ['row' => $out, 'count' => $count];
    }
}
