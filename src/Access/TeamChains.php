<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Access;

use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Database\Eloquent\Model;
use Ipsocode\Acl\Contracts\Team;
use Ipsocode\Acl\Support\Config as AclConfig;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tenant;

/**
 * The chain of teams a team inherits, and the teams that inherit it, cached until the tree changes.
 */
class TeamChains
{
    public const CHAIN_CACHE_KEY_PREFIX = 'acl:team-chain:';

    public const DEPENDENTS_CACHE_KEY_PREFIX = 'acl:team-dependents:';

    public function __construct(protected CacheRepository $cache)
    {
    }

    /**
     * Get the keys of the teams that inherit a team, however far down, stopping at a cycle.
     *
     * Cached until a team below it is added, removed or moved; see forgetDependentsAbove().
     *
     * @param Model&Team $team
     * @return list<int|string>
     */
    public function dependents(Team $team): array
    {
        /** @var list<int|string> $dependents */
        $dependents = $this->cache->rememberForever(self::DEPENDENTS_CACHE_KEY_PREFIX . $team->getKey(), function () use ($team): array {
            $column = AclConfig::teamsInheritKey();
            $seen = [(string) $team->getKey() => true];
            $queue = [$team->getKey()];
            $found = [];

            // Unscoped, so the cached list is the same whichever tenant builds it.
            /** @var string $keyName */
            $keyName = $team->getKeyName();

            while ($queue !== []) {
                foreach (Teams::query()->withoutGlobalScope(Teams::TENANT_SCOPE)->where($column, array_pop($queue))->pluck($keyName) as $key) {
                    if (! isset($seen[(string) $key])) {
                        $seen[(string) $key] = true;
                        $queue[] = $key;
                        $found[] = $key;
                    }
                }
            }

            return $found;
        });

        return $dependents;
    }

    /**
     * Forget the cached dependents of a team and of every team it inherits: a team was added
     * below it, removed from below it, or moved.
     *
     * @param null|int|string $key the key of the team the changed team inherits, or did
     */
    public function forgetDependentsAbove(int|string|null $key): void
    {
        $team = $key === null ? null : Teams::query()->withoutGlobalScope(Teams::TENANT_SCOPE)->whereKey($key)->first();

        if ($team === null) {
            return;
        }

        foreach ($this->chainOf($team) as $above) {
            $this->cache->forget(self::DEPENDENTS_CACHE_KEY_PREFIX . $above);
        }
    }

    /**
     * Get the keys of a team and of the teams it inherits, however far up, stopping at a cycle.
     *
     * Cached until the team or one it inherits changes its inherited team; see forgetChains().
     *
     * @param Model&Team $team
     * @return list<int|string>
     */
    public function chainOf(Team $team): array
    {
        /** @var list<int|string> $chain */
        $chain = $this->cache->rememberForever(self::CHAIN_CACHE_KEY_PREFIX . $team->getKey(), function () use ($team): array {
            $column = AclConfig::teamsInheritKey();
            $chain = [$team->getKey()];
            $seen = [(string) $team->getKey() => true];

            // Unscoped, so the cached chain is the same whichever tenant builds it.
            for ($parent = $team->getAttribute($column); $parent !== null && ! isset($seen[(string) $parent]); $parent = Teams::query()->withoutGlobalScope(Teams::TENANT_SCOPE)->whereKey($parent)->value($column)) {
                $seen[(string) $parent] = true;
                $chain[] = $parent;
            }

            return $chain;
        });

        return $chain;
    }

    /**
     * Forget the cached chains of a team and of every team that inherits it.
     *
     * @param Model&Team $team
     */
    public function forgetChains(Team $team): void
    {
        foreach ([$team->getKey(), ...$this->dependents($team)] as $key) {
            $this->cache->forget(self::CHAIN_CACHE_KEY_PREFIX . $key);
        }
    }
}
