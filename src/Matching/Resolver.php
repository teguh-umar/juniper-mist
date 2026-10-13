<?php

namespace GlpiPlugin\Mist\Matching;

use GlpiPlugin\Mist\EntityScope;
use GlpiPlugin\Mist\State;

/** Spec §6.3 rules 1-8, first match wins. Pure apart from the injected lookup. */
final class Resolver
{
    public function __construct(private AssetLookup $lookup, private int $mist_aus_id)
    {
    }

    /**
     * @param array<string, mixed> $device
     * @param list<int>|null $scope connection entity + descendants; null = no scope check
     * @return array{action: string, state: string, reason: string, source: string, itemtype: string, items_id: int, adopt: bool, unpin: bool}
     */
    public function decide(array $device, bool $site_mapped, string $target_itemtype, ?array $scope = null): array
    {
        $itemtype = (string) ($device['itemtype'] ?? '');
        $items_id = (int) ($device['items_id'] ?? 0);
        $source   = (string) ($device['match_source'] ?? '');
        $unpin    = false;

        if (!$site_mapped) {
            return self::d('none', State::SITE_UNMAPPED, '', $source, $itemtype, $items_id);
        }
        if ($target_itemtype === '') {
            return self::d('none', State::REVIEW, State::R_ITEMTYPE_UNSET, $source, $itemtype, $items_id);
        }

        if (!empty($device['is_manual']) && $items_id > 0) {
            $state = $this->lookup->linkState($itemtype, $items_id);
            if ($state === 'live') {
                $owner = $this->lookup->owner($itemtype, $items_id);
                if ($owner !== null && $this->isOtherSource($owner)) {
                    // A human pinned it: keep the link, but never write over another source.
                    return self::d('none', State::LINKED, State::R_OTHER_SOURCE, State::S_MANUAL, $itemtype, $items_id);
                }
                return self::d('update', State::LINKED, '', State::S_MANUAL, $itemtype, $items_id, $owner === null || !$this->isOurs($owner));
            }
            if ($state === 'trashed') {
                return self::d('none', State::TRASHED, '', State::S_MANUAL, $itemtype, $items_id);
            }
            $unpin = true;
        } elseif ($items_id > 0) {
            $state = $this->lookup->linkState($itemtype, $items_id);
            if ($state === 'live') {
                $owner = $this->lookup->owner($itemtype, $items_id) ?? ['itemtype' => $itemtype, 'items_id' => $items_id, 'is_dynamic' => true, 'autoupdatesystems_id' => $this->mist_aus_id];
                if (self::outOfScope($owner, $scope)) {
                    // The asset left the connection's entities: keep the link, write nothing (spec §6.3).
                    return self::d('none', State::REVIEW, State::R_OTHER_ENTITY, $source, $itemtype, $items_id);
                }
                if ($this->isOtherSource($owner)) {
                    // Another inventory source took the asset: keep our stored link so we never re-create.
                    return self::d('none', State::REVIEW, State::R_OTHER_SOURCE, $source, $itemtype, $items_id);
                }
                return $this->linkTo($owner, $source !== '' ? $source : State::S_CREATED, null, $target_itemtype);
            }
            if ($state === 'trashed') {
                return self::d('none', State::TRASHED, '', $source, $itemtype, $items_id);
            }
        }

        if (!empty($device['is_manual']) && $items_id <= 0) {
            $unpin = true; // stale manual flag with no pinned asset
        }

        $serial = trim((string) ($device['serial'] ?? ''));
        if ($serial !== '') {
            $hits = $this->lookup->bySerial($serial);
            if (count($hits) === 1) {
                return ['unpin' => $unpin] + $this->linkTo($hits[0], State::S_SERIAL, $scope, $target_itemtype);
            }
            if (count($hits) > 1) {
                return ['unpin' => $unpin] + self::d('none', State::REVIEW, State::R_SERIAL_MULTI, '', '', 0);
            }
        }

        $mac = (string) ($device['mac'] ?? '');
        if ($mac !== '') {
            $hits = $this->lookup->byMac($mac);
            if (count($hits) === 1) {
                return ['unpin' => $unpin] + $this->linkTo($hits[0], State::S_MAC, $scope, $target_itemtype);
            }
            if (count($hits) > 1) {
                return ['unpin' => $unpin] + self::d('none', State::REVIEW, State::R_MAC_MULTI, '', '', 0);
            }
        }

        if ($this->lookup->nameOrIpTaken((string) ($device['name'] ?? ''), (string) ($device['ip_address'] ?? ''))) {
            return ['unpin' => $unpin] + self::d('none', State::REVIEW, State::R_NAME_IP, '', '', 0);
        }

        return ['unpin' => $unpin] + self::d('create', State::LINKED, '', State::S_CREATED, $target_itemtype, 0);
    }

    /**
     * @param array{itemtype: string, items_id: int, is_dynamic: bool, autoupdatesystems_id: int, entities_id?: int} $owner
     * @param list<int>|null $scope
     * @param string $target_itemtype the itemtype this device type is currently configured for; '' skips the check
     *        (callers that already represent a human decision - e.g. a live manual pin - never pass it, so that
     *        choice is never second-guessed; only an auto-match by serial/MAC is flagged, hub §4 "human decides").
     */
    private function linkTo(array $owner, string $source, ?array $scope, string $target_itemtype = ''): array
    {
        if (self::outOfScope($owner, $scope)) {
            return self::d('none', State::REVIEW, State::R_OTHER_ENTITY, '', '', 0);
        }
        if ($this->isOtherSource($owner)) {
            return self::d('none', State::REVIEW, State::R_OTHER_SOURCE, '', '', 0);
        }
        $reason = ($target_itemtype !== '' && $owner['itemtype'] !== $target_itemtype) ? State::R_WRONG_ITEMTYPE : '';
        return self::d('update', State::LINKED, $reason, $source, $owner['itemtype'], $owner['items_id'], !$this->isOurs($owner));
    }

    /** An owner without an entity (legacy fallback) is never flagged. @param list<int>|null $scope */
    private static function outOfScope(array $owner, ?array $scope): bool
    {
        return $scope !== null && isset($owner['entities_id']) && !EntityScope::inScope((int) $owner['entities_id'], $scope);
    }

    private function isOurs(array $owner): bool
    {
        return $owner['is_dynamic'] && $owner['autoupdatesystems_id'] === $this->mist_aus_id;
    }

    private function isOtherSource(array $owner): bool
    {
        return $owner['is_dynamic'] && $owner['autoupdatesystems_id'] !== $this->mist_aus_id;
    }

    private static function d(string $action, string $state, string $reason, string $source, string $itemtype, int $items_id, bool $adopt = false): array
    {
        return ['action' => $action, 'state' => $state, 'reason' => $reason, 'source' => $source, 'itemtype' => $itemtype, 'items_id' => $items_id, 'adopt' => $adopt, 'unpin' => false];
    }
}
