<?php
declare(strict_types=1);

require_once __DIR__ . '/owned-session-store.php';

use Maruderm\Eva\Prototype\Lease;
use Maruderm\Eva\Prototype\LeaseWriter;
use Maruderm\Eva\Prototype\OwnedSession;
use Maruderm\Eva\Prototype\OwnedSessionStore as Store;
use Maruderm\Eva\Prototype\SessionEvidence;

final class SyntheticDatabase
{
    public int $clock = 1000;
    public array $rows = [];
    public ?Closure $beforeWrite = null;
    public ?Closure $afterInsert = null;
    public bool $hideCommit = false;
    public int $writerCalls = 0;
}

class ReaderFixture implements OwnedSession
{
    public bool $exclusive = true;
    public bool $fresh = true;
    public bool $autocommit = true;
    public bool $noReconnect = true;
    public bool $failInspect = false;
    public bool $failRead = false;
    public string $server = 'synthetic-primary';
    public string $schema = 'synthetic-options';
    public function __construct(protected SyntheticDatabase $db, public string $session) {}
    public function inspect(): SessionEvidence
    {
        if ($this->failInspect) { throw new RuntimeException('synthetic private detail'); }
        return new SessionEvidence($this->server, $this->schema, $this->session, $this->exclusive, $this->fresh, $this->autocommit, $this->noReconnect);
    }
    public function dbNow(): int { return $this->db->clock; }
    public function read(string $name): ?string
    {
        if ($this->failRead) { throw new RuntimeException('private synthetic read error'); }
        return $this->db->rows[$name] ?? null;
    }
}

final class WriterFixture extends ReaderFixture implements LeaseWriter
{
    public function insertLease(string $value): bool
    {
        $this->db->writerCalls++;
        if (isset($this->db->rows[Store::LOCK])) { return false; }
        $this->db->rows[Store::LOCK] = $value;
        if ($this->db->afterInsert) { ($this->db->afterInsert)(); }
        return true;
    }
    public function expireLease(string $value, int $expiry): int
    {
        $this->db->writerCalls++;
        if ($this->db->clock < $expiry || $this->read(Store::LOCK) !== $value) { return 0; }
        unset($this->db->rows[Store::LOCK]);
        return 1;
    }
    public function releaseLease(string $value): int
    {
        $this->db->writerCalls++;
        if ($this->read(Store::LOCK) !== $value) { return 0; }
        unset($this->db->rows[Store::LOCK]);
        return 1;
    }
    public function persist(string $name, string $value, string $lease, int $expiry): int
    {
        $this->db->writerCalls++;
        if ($this->db->beforeWrite) { ($this->db->beforeWrite)(); }
        if ($this->read(Store::LOCK) !== $lease || $this->db->clock >= $expiry) { return 0; }
        if ($this->read($name) === $value) { return 0; }
        if (!$this->db->hideCommit) { $this->db->rows[$name] = $value; }
        return 2;
    }
}

$n = 0;
function check(bool $ok, string $label): void
{
    global $n;
    if (!$ok) { fwrite(STDERR, "FAIL: $label\n"); exit(1); }
    ++$n;
}
function blocked(callable $cb, string $label): void
{
    try { $cb(); check(false, $label); }
    catch (RuntimeException|InvalidArgumentException $e) {
        check(!str_contains($e->getMessage(), 'private synthetic'), $label);
    }
}
function fixture(): array
{
    $db = new SyntheticDatabase();
    $w = new WriterFixture($db, 'writer-1');
    $r = new ReaderFixture($db, 'reader-2');
    return [$db, $w, $r, new Store($w, $r)];
}

foreach (['exclusive','fresh','autocommit','noReconnect'] as $field) {
    [$db,$w,$r] = fixture(); $w->$field = false;
    blocked(fn() => new Store($w,$r), "refuse false writer $field");
    [$db,$w,$r] = fixture(); $r->$field = false;
    blocked(fn() => new Store($w,$r), "refuse false reader $field");
}
[$db,$w,$r] = fixture(); $r->session = $w->session;
blocked(fn() => new Store($w,$r), 'same physical session refused');
[$db,$w,$r] = fixture(); $r->server = 'other';
blocked(fn() => new Store($w,$r), 'server mismatch');
[$db,$w,$r] = fixture(); $r->schema = 'other';
blocked(fn() => new Store($w,$r), 'schema mismatch');
[$db,$w,$r] = fixture(); blocked(fn() => new Store($w,$w), 'same object refused');
foreach (['writer','reader'] as $role) {
    [$db,$w,$r] = fixture(); $target=$role==='writer'?$w:$r; $target->failInspect=true;
    try { new Store($w,$r); check(false,"$role constructor inspection failure"); }
    catch (RuntimeException $e) {
        check($e->getMessage()==='EVA owned-session configuration refused' && $e->getPrevious()===null,
            "$role constructor inspection failure masks raw detail and throwable");
    }
}


$a = new Lease('A',1100); $b = new Lease('B',1200);
[$db,$w,$r,$s]=fixture();check(!$s->acquire(new Lease('expired',1000)),'expired acquisition refused');
check(!$s->acquire(new Lease('overlong',1241)),'overlong acquisition refused');
check($db->writerCalls===0,'no invalid acquisition writes');
[$db,$w,$r]=fixture();$w->session='01';$s=new Store($w,$r);$w->session='1';
blocked(fn() => $s->acquire($a),'byte-exact session identity required');check($db->writerCalls===0,'no write on loose numeric alias');
[$db,$w,$r,$s] = fixture();
check($s->acquire($a),'fresh insert lease');
check($s->owns($a,20),'positive owner with reserve');
check(!$s->acquire($b),'contender cannot overwrite');
check($db->rows[Store::LOCK] === $a->bytes(),'original lease preserved');
$s->persist(Store::STATE,'state-A',$a);
check($s->read(Store::STATE)==='state-A','committed state read by independent session');
$s->persist(Store::STATE,'state-A',$a);
check($s->read(Store::STATE)==='state-A','zero-row same value allowed only after readback');
$s->persist(Store::LINKS,'links-A',$a);
check($s->read(Store::LINKS)==='links-A','fenced links independent readback');
check(!$s->expire($a),'valid DB-clock lease not expired');
$db->clock=1080;check(!$s->owns($a,20),'reserve exact boundary rejected');
$db->clock=1100;check(!$s->owns($a),'expiry exact boundary rejected');
check($s->expire($a),'expired lease removed by DB clock');
check($s->acquire($b),'successor acquired');
check(!$s->release($a),'old release does not remove successor');
check($s->owns($b),'successor remains owner');
check($s->release($b),'owner release confirmed');
check(!$s->owns($b),'no owner after release');
blocked(fn() => $s->read(Store::LOCK),'lock not arbitrary external data read');
blocked(fn() => $s->persist('other','x',$a),'arbitrary option rejected');

foreach ([Store::STATE,Store::LINKS] as $name) {
    [$db,$w,$r,$s]=fixture();check($s->acquire($a),'race fixture acquire');
    $db->beforeWrite=function()use($db,$b,$name):void{
        $db->clock=1100;$db->rows[Store::LOCK]=$b->bytes();$db->rows[$name]='successor';
    };
    blocked(fn() => $s->persist($name,'old-owner',$a),'paused former owner rejected');
    check($db->rows[$name]==='successor','successor value preserved');
    $before=$db->writerCalls;
    blocked(fn() => $s->persist($name,'retry',$a),'poisoned run cannot retry');
    check($db->writerCalls===$before,'no retry transport call');
}
[$db,$w,$r,$s]=fixture();check($s->acquire($a),'missing commit fixture');
$db->hideCommit=true;
blocked(fn() => $s->persist(Store::STATE,'uncommitted',$a),'writer claims success but independent reader sees no commit');
check(!isset($db->rows[Store::STATE]),'no committed data claimed');
[$db,$w,$r,$s]=fixture();check($s->acquire($a),'identity fixture acquire');
$db->beforeWrite=function()use($w):void{$w->session='reconnected';};
blocked(fn() => $s->persist(Store::STATE,'ambiguous',$a),'writer identity changed during statement');
$before=$db->writerCalls;blocked(fn() => $s->persist(Store::STATE,'retry',$a),'uncertain reconnect no retry');check($db->writerCalls===$before,'no post-loss write');
[$db,$w,$r,$s]=fixture();$r->session='new-reader';
blocked(fn() => $s->acquire($a),'reader identity changed before action');check($db->writerCalls===0,'no write after reader change');
foreach (['absent','wrong','expired','unreadable'] as $case) {
    [$db,$w,$r,$s]=fixture();
    $db->afterInsert=function()use($db,$r,$a,$b,$case):void {
        if ($case==='absent') { unset($db->rows[Store::LOCK]); }
        elseif ($case==='wrong') { $db->rows[Store::LOCK]=$b->bytes(); }
        elseif ($case==='expired') { $db->clock=$a->expires; }
        else { $r->failRead=true; }
    };
    blocked(fn() => $s->acquire($a),"claimed insert with $case readback poisons run");
    check($db->writerCalls===1,"$case initial write attempted exactly once");
    $before=$db->writerCalls;
    blocked(fn() => $s->acquire($b),"$case cannot acquire again");
    blocked(fn() => $s->persist(Store::STATE,'unsafe',$a),"$case cannot persist");
    blocked(fn() => $s->release($a),"$case cannot release uncertain identity");
    check($db->writerCalls===$before,"$case zero subsequent writer calls");
}
[$db,$w,$r,$s]=fixture();$r->failRead=true;
blocked(fn() => $s->acquire($a),'committed acquire readback unavailable remains blocked');
$before=$db->writerCalls;blocked(fn() => $s->acquire($b),'no retry after readback failure');check($before===$db->writerCalls,'no duplicate acquisition');
[$db,$w,$r,$s]=fixture();$w->autocommit=false;
blocked(fn() => $s->acquire($a),'autocommit changed before write');check($db->writerCalls===0,'no write after transaction guard failure');
[$db,$w,$r,$s]=fixture();$r->failInspect=true;
blocked(fn() => $s->read(Store::STATE),'inspection failure sanitized');
echo "$n/$n synthetic owned-session contract checks passed\n";
