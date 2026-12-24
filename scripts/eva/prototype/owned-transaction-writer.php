<?php
declare(strict_types=1);
namespace Maruderm\Eva\Prototype;
require_once __DIR__.'/owned-session-store.php';

/** Synthetic contract only; real owned native transaction port not implemented. */
final readonly class LockedOption
{
    public function __construct(public string $name,public string $value,public string $autoload){}
}
final readonly class TriggerEvidence
{
    public function __construct(public bool $metadataVisible,public bool $tableMetadataLocked,
        public int $insert,public int $update,public int $delete){}
    public function safe():bool{return $this->metadataVisible&&$this->tableMetadataLocked&&$this->insert===0&&$this->update===0&&$this->delete===0;}
}
/**
 * Port must own one fresh physical session exclusively; never uses shared WP.
 * lockOption uses the full unique collation index and SELECT FOR UPDATE, holds
 * row/gap and table metadata locks through commit; exact byte name is returned
 * even for a collated alias. RR required, duplicate collision still fatal.
 * triggerEvidence requires positively proven visibility of all relevant
 * triggers on the locked table, not merely an empty privilege-filtered result.
 * All DML is prepared, plain INSERT or byte-exact conditional UPDATE/DELETE;
 * no INSERT IGNORE, ODKU or automatic retry/reconnect.
 */
interface OwnedTransactionPort extends OwnedSession
{
    public function active():bool;
    public function begin():void;
    public function lockOption(string $name):?LockedOption;
    public function triggerEvidence():TriggerEvidence;
    public function insertExact(string $name,string $value,string $autoload):int;
    public function updateExact(LockedOption $old,string $value,string $autoload):int;
    public function deleteExact(LockedOption $old,?int $expireAt=null):int;
    public function commit():void;
    public function rollback():void;
    public function close():void;
}

/** Bounded transaction state machine; retained offline until actual native port proof. */
final class TransactionalLeaseWriter implements LeaseWriter
{
    private SessionEvidence $identity;
    private bool $failed=false;
    private const RESERVE=2; // seconds, DB-clock floor; not a guarantee against commit stall
    public function __construct(private readonly OwnedTransactionPort $port)
    {
        try{
            $this->identity=$port->inspect();
            if(!$this->identity->valid()||$port->active())throw new \RuntimeException();
        }catch(\Throwable){$this->poison();throw new \RuntimeException('EVA owned transaction writer refused');}
    }
    private function __clone(){}
    public function __serialize():array{throw new \LogicException('Owned transaction writer cannot be serialized');}
    public function __unserialize(array $data):void{throw new \LogicException('Owned transaction writer cannot be unserialized');}
    private function poison():void{$this->failed=true;try{$this->port->close();}catch(\Throwable){}}
    private function verify(bool $active):void
    {
        if($this->failed||!$this->port->inspect()->identicalTo($this->identity)||$this->port->active()!==$active)throw new \RuntimeException('EVA private transaction identity lost');
    }
    private function idle(callable $fn):mixed
    {
        try{$this->verify(false);$v=$fn();$this->verify(false);return $v;}
        catch(\Throwable){$this->poison();throw new \RuntimeException('EVA owned transaction writer blocked');}
    }
    public function inspect():SessionEvidence{return $this->idle(fn()=>$this->identity);}
    public function dbNow():int{return $this->idle(fn()=>$this->port->dbNow());}
    public function read(string $name):?string{
        if(!in_array($name,[OwnedSessionStore::LOCK,OwnedSessionStore::STATE,OwnedSessionStore::LINKS],true))throw new \InvalidArgumentException('Unsupported option identity');
        return $this->idle(fn()=>$this->port->read($name));
    }

    private function transaction(callable $operation,?callable $beforeCommit=null):mixed
    {
        $begun=false;$commitAttempted=false;
        try{
            $this->verify(false);
            $this->port->begin();$begun=true;
            $this->verify(true);
            $result=$operation();
            $this->verify(true);
            if($beforeCommit!==null)$beforeCommit($result);
            $this->verify(true);
            $commitAttempted=true;$this->port->commit();$begun=false;
            $this->verify(false);
            return $result;
        }catch(\Throwable){
            // Roll back only a positively identified active transaction owned
            // by this port, and never after uncertain COMMIT or identity loss.
            if($begun&&!$commitAttempted){try{$this->verify(true);$this->port->rollback();}catch(\Throwable){}}
            $this->poison();throw new \RuntimeException('EVA owned transaction writer blocked');
        }
    }
    private function lock(string $name):?LockedOption
    {
        $this->verify(true);
        $row=$this->port->lockOption($name);
        $this->verify(true);
        if($row!==null&&$row->name!==$name)throw new \RuntimeException('Option alias refused');
        return $row;
    }
    private function safeTable():void
    {
        $this->verify(true);
        if(!$this->port->triggerEvidence()->safe())throw new \RuntimeException('Trigger visibility or absence unproved');
        $this->verify(true);
    }
    private function reserve(int $expiry):void
    {
        $this->verify(true);$now=$this->port->dbNow();$this->verify(true);
        if($now<=0||$expiry<=$now||$expiry-$now<=self::RESERVE||$expiry-$now>240)throw new \RuntimeException('Lease expires before safe commit reserve');
    }
    private function expired(int $expiry):bool
    {
        $this->verify(true);$now=$this->port->dbNow();$this->verify(true);
        if($now<=0)throw new \RuntimeException('DB clock unavailable');
        return $now>=$expiry;
    }
    private static function lease(string $bytes):Lease
    {
        $a=@unserialize($bytes,['allowed_classes'=>false]);
        if(!is_array($a)||!is_string($a['owner']??null)||!is_int($a['expires']??null))throw new \InvalidArgumentException('Invalid lease bytes');
        $l=new Lease($a['owner'],$a['expires']);
        if($l->bytes()!==$bytes)throw new \InvalidArgumentException('Invalid lease bytes');
        return $l;
    }

    public function insertLease(string $value):bool
    {
        $lease=self::lease($value);
        return $this->transaction(function()use($value,$lease):bool{
            if($this->lock(OwnedSessionStore::LOCK)!==null)return false;
            $this->reserve($lease->expires);$this->safeTable();$this->reserve($lease->expires);
            $this->verify(true);
            if($this->port->insertExact(OwnedSessionStore::LOCK,$value,'off')!==1)throw new \RuntimeException('Lease insert not exact');
            return true;
        },function(bool $created)use($lease):void{if($created)$this->reserve($lease->expires);});
    }
    public function expireLease(string $value,int $expiry):int
    {
        if(self::lease($value)->expires!==$expiry)throw new \InvalidArgumentException('Lease expiry mismatch');
        return $this->transaction(function()use($value,$expiry):int{
            $row=$this->lock(OwnedSessionStore::LOCK);
            if($row===null||$row->value!==$value||!$this->expired($expiry))return 0;
            $this->safeTable();if(!$this->expired($expiry))throw new \RuntimeException('DB clock regressed');
            $this->verify(true);
            if($this->port->deleteExact($row,$expiry)!==1)throw new \RuntimeException('Lease expiry not exact');
            return 1;
        },function(int $count)use($expiry):void{if($count===1&&!$this->expired($expiry))throw new \RuntimeException('DB clock regressed');});
    }
    public function releaseLease(string $value):int
    {
        self::lease($value);
        return $this->transaction(function()use($value):int{
            $row=$this->lock(OwnedSessionStore::LOCK);
            if($row===null||$row->value!==$value)return 0;
            $this->safeTable();
            $this->verify(true);
            if($this->port->deleteExact($row)!==1)throw new \RuntimeException('Lease release not exact');
            return 1;
        });
    }
    public function persist(string $name,string $value,string $lease,int $expiry):int
    {
        if(!in_array($name,[OwnedSessionStore::STATE,OwnedSessionStore::LINKS],true)||self::lease($lease)->expires!==$expiry)throw new \InvalidArgumentException('Invalid fenced target');
        return $this->transaction(function()use($name,$value,$lease,$expiry):int{
            $owner=$this->lock(OwnedSessionStore::LOCK);
            if($owner===null||$owner->value!==$lease)throw new \RuntimeException('Lease lost');
            $this->reserve($expiry);
            $target=$this->lock($name);
            $this->reserve($expiry);$this->safeTable();$this->reserve($expiry);
            // No write at all for identical bytes and autoload.
            if($target!==null&&$target->value===$value&&$target->autoload==='off')return 0;
            $this->verify(true);
            $count=$target===null?$this->port->insertExact($name,$value,'off'):$this->port->updateExact($target,$value,'off');
            if($count!==1)throw new \RuntimeException('State DML result refused');
            return 1;
        },fn(int $count)=>$this->reserve($expiry));
    }
}
