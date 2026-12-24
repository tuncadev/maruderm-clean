<?php
declare(strict_types=1);

namespace Maruderm\Eva\Prototype;

/**
 * Offline contract only. No production adapter, credentials, connections,
 * WordPress hooks or importer registration exist in this prototype.
 *
 * Transport must own one fresh nonpersistent session exclusively, with
 * autocommit enabled before first query and no transparent reconnect.
 * A session inspection MUST obtain actual server connection identity, not
 * cached client claims. A failed inspection or statement is fatal to the run.
 */
interface OwnedSession
{
    public function inspect(): SessionEvidence;
    public function dbNow(): int;
    public function read(string $name): ?string;
}

interface LeaseWriter extends OwnedSession
{
    /** INSERT IGNORE, unique exact option_name; never overwrite. */
    public function insertLease(string $value): bool;
    /** Exact owner bytes + DB clock >= expiry, atomic conditional deletion. */
    public function expireLease(string $value, int $expiry): int;
    /** Exact owner bytes only, atomic conditional deletion. */
    public function releaseLease(string $value): int;
    /** Exact lease bytes + DB clock < expiry, lease row fenced through commit. */
    public function persist(string $name, string $value, string $lease, int $expiry): int;
}

final readonly class SessionEvidence
{
    public function __construct(
        public string $serverIdentity,
        public string $schemaIdentity,
        public string $sessionIdentity,
        public bool $exclusiveOwned,
        public bool $nonpersistent,
        public bool $autocommit,
        public bool $noTransparentReconnect,
    ) {}

    public function valid(): bool
    {
        return $this->serverIdentity !== '' && $this->schemaIdentity !== '' && $this->sessionIdentity !== ''
            && $this->exclusiveOwned && $this->nonpersistent && $this->autocommit && $this->noTransparentReconnect;
    }

    public function identicalTo(self $expected): bool
    {
        return $this->serverIdentity === $expected->serverIdentity
            && $this->schemaIdentity === $expected->schemaIdentity
            && $this->sessionIdentity === $expected->sessionIdentity
            && $this->exclusiveOwned === $expected->exclusiveOwned
            && $this->nonpersistent === $expected->nonpersistent
            && $this->autocommit === $expected->autocommit
            && $this->noTransparentReconnect === $expected->noTransparentReconnect;
    }
}

final readonly class Lease
{
    public function __construct(public string $owner, public int $expires)
    {
        if ($owner === '' || $expires <= 0) { throw new \InvalidArgumentException('Invalid lease'); }
    }

    public function bytes(): string
    {
        return serialize(['owner' => $this->owner, 'expires' => $this->expires]);
    }
}

/** Only EVA's three exact option identities. All provider actions remain outside. */
final class OwnedSessionStore
{
    public const LOCK = 'maruderm_eva_order_sync_lock';
    public const STATE = 'maruderm_eva_order_sync_state';
    public const LINKS = 'maruderm_eva_order_sync_links';

    private SessionEvidence $writerIdentity;
    private SessionEvidence $readerIdentity;
    private bool $failed = false;

    public function __construct(private readonly LeaseWriter $writer, private readonly OwnedSession $reader,
        ?SessionEvidence $expectedWriter = null, ?SessionEvidence $expectedReader = null)
    {
        try {
            $this->writerIdentity = $writer->inspect();
            $this->readerIdentity = $reader->inspect();
        } catch (\Throwable $e) {
            // Session establishment errors can contain connection configuration.
            // Do not retain the original throwable as a chained exception.
            throw new \RuntimeException('EVA owned-session configuration refused');
        }
        if (($expectedWriter === null) !== ($expectedReader === null)
            || ($expectedWriter !== null && (!$this->writerIdentity->identicalTo($expectedWriter) || !$this->readerIdentity->identicalTo($expectedReader)))
            || !$this->writerIdentity->valid() || !$this->readerIdentity->valid()
            || $this->writerIdentity->serverIdentity !== $this->readerIdentity->serverIdentity
            || $this->writerIdentity->schemaIdentity !== $this->readerIdentity->schemaIdentity
            || $this->writerIdentity->sessionIdentity === $this->readerIdentity->sessionIdentity
            || $writer === $reader) {
            throw new \RuntimeException('EVA owned-session configuration refused');
        }
    }

    private function guarded(callable $action): mixed
    {
        if ($this->failed) { throw new \RuntimeException('EVA owned-session store is blocked'); }
        try {
            $this->assertSessions();
            $result = $action();
            $this->assertSessions();
            return $result;
        } catch (\Throwable $e) {
            // Never retry or reconnect an uncertain statement. Do not disclose transport errors.
            $this->failed = true;
            throw new \RuntimeException('EVA owned-session store blocked');
        }
    }

    private function assertSessions(): void
    {
        $w = $this->writer->inspect();
        $r = $this->reader->inspect();
        if (!$w->valid() || !$r->valid() || !$w->identicalTo($this->writerIdentity) || !$r->identicalTo($this->readerIdentity)) {
            throw new \RuntimeException('EVA session identity changed');
        }
    }

    private function ownsUnwrapped(Lease $lease, int $reserve = 0): bool
    {
        $now = $this->reader->dbNow();
        return $reserve >= 0 && $now > 0 && $lease->expires > $now && $lease->expires - $now > $reserve
            && $this->reader->read(self::LOCK) === $lease->bytes();
    }

    /** Explicit read-side check; caller must still obtain the fenced transport dispatch guard. */
    public function owns(Lease $lease, int $reserve = 0): bool
    {
        return $this->guarded(fn() => $this->ownsUnwrapped($lease, $reserve));
    }

    /** Insert-only acquisition; checked committed from a different physical session. */
    public function acquire(Lease $lease): bool
    {
        return $this->guarded(function () use ($lease): bool {
            $now = $this->writer->dbNow();
            if ($now <= 0 || $lease->expires <= $now || $lease->expires - $now > 240) { return false; }
            $created = $this->writer->insertLease($lease->bytes());
            $this->assertSessions();
            if (!$created) { return false; } // ordinary insert-only contention
            if (!$this->ownsUnwrapped($lease)) {
                // Writer claimed success but independent evidence is missing.
                // Poison the run: acquisition may have committed ambiguously.
                throw new \RuntimeException('Acquisition not independently confirmed');
            }
            return true;
        });
    }

    /** Expiry predicate is part of the atomic writer statement, not PHP wall-clock. */
    public function expire(Lease $lease): bool
    {
        return $this->guarded(function () use ($lease): bool {
            $changed = $this->writer->expireLease($lease->bytes(), $lease->expires);
            if ($changed < 0 || $changed > 1) { throw new \RuntimeException('Invalid expiry result'); }
            $this->assertSessions();
            if ($changed === 1 && $this->reader->read(self::LOCK) === $lease->bytes()) {
                throw new \RuntimeException('Expiry not independently observed');
            }
            return $changed === 1;
        });
    }

    public function release(Lease $lease): bool
    {
        return $this->guarded(function () use ($lease): bool {
            $changed = $this->writer->releaseLease($lease->bytes());
            if ($changed < 0 || $changed > 1) { throw new \RuntimeException('Invalid release result'); }
            $this->assertSessions();
            if ($changed === 1 && $this->reader->read(self::LOCK) === $lease->bytes()) {
                throw new \RuntimeException('Release not independently observed');
            }
            return $changed === 1;
        });
    }

    public function read(string $name): ?string
    {
        self::assertDataName($name);
        return $this->guarded(fn() => $this->reader->read($name));
    }

    public function persist(string $name, string $value, Lease $lease): void
    {
        self::assertDataName($name);
        $this->guarded(function () use ($name, $value, $lease): void {
            if (!$this->ownsUnwrapped($lease)) { throw new \RuntimeException('Lost lease'); }
            $this->assertSessions();
            // Atomic SQL writer predicate must reject stale owner even after this precheck.
            $changed = $this->writer->persist($name, $value, $lease->bytes(), $lease->expires);
            if ($changed < 0 || $changed > 2) { throw new \RuntimeException('Invalid write result'); }
            $this->assertSessions();
            // Zero can mean an identical already committed value, not necessarily rejection.
            // Require exact lease and exact independently committed value regardless of row count.
            if (!$this->ownsUnwrapped($lease) || $this->reader->read($name) !== $value
                || !$this->ownsUnwrapped($lease)) {
                throw new \RuntimeException('Write not independently confirmed');
            }
        });
    }

    private static function assertDataName(string $name): void
    {
        if (!in_array($name, [self::STATE, self::LINKS], true)) {
            throw new \InvalidArgumentException('Unsupported EVA state identity');
        }
    }
}
