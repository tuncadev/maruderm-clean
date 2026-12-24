<?php
declare(strict_types=1);
require_once __DIR__.'/owned-transaction-writer.php';
require_once __DIR__.'/owned-mysqli-factory.php';
use Maruderm\Eva\Prototype\{LockedOption,TriggerEvidence,OwnedTransactionPort,TransactionalLeaseWriter,SessionEvidence,OwnedSession,OwnedSessionStore as Store,Lease,NativeOwnedMysqliDialer,MysqliOwnedConfig,MysqliOwnedCredentials};

final class TxDatabase
{
    public int $now=1000;
    public array $rows=[];
}
final class TxPort implements OwnedTransactionPort
{
    public bool $tx=false;public bool $closed=false;public string $id='writer1';
    public array $pending=[];public array $calls=[];
    public bool $visible=true;public bool $mdl=true;public array $triggers=[0,0,0];
    public ?Closure $onLock=null;public ?Closure $onClock=null;public ?Closure $beforeDml=null;public ?Closure $afterDml=null;
    public bool $failBegin=false;public bool $commitUncertain=false;public bool $rollbackFails=false;
    public function __construct(private TxDatabase $db){}
    public function inspect():SessionEvidence{if($this->closed)throw new RuntimeException('private error');return new SessionEvidence('primary','schema',$this->id,true,true,true,true);}
    public function active():bool{return $this->tx;}
    public function dbNow():int{if($this->onClock)($this->onClock)();return $this->db->now;}
    public function read(string $name):?string{return $this->db->rows[$name]->value??null;}
    public function begin():void{$this->calls[]='begin';if($this->failBegin)throw new RuntimeException('private error');if($this->tx)throw new LogicException('nested');$this->tx=true;$this->pending=$this->db->rows;}
    public function lockOption(string $name):?LockedOption{
        $this->calls[]='lock:'.$name;if($this->onLock)($this->onLock)($name);
        foreach($this->pending as $n=>$row)if(strtolower(rtrim($n))===strtolower(rtrim($name)))return $row;
        return null;
    }
    public function triggerEvidence():TriggerEvidence{$this->calls[]='trigger-proof';return new TriggerEvidence($this->visible,$this->mdl,...$this->triggers);}
    private function before():void{if($this->beforeDml)($this->beforeDml)();if(!$this->tx)throw new LogicException('not owned tx');}
    private function after():void{if($this->afterDml)($this->afterDml)();}
    public function insertExact(string $name,string $value,string $autoload):int{
        $this->calls[]='insert';$this->before();
        foreach($this->pending as $n=>$r)if(strtolower(rtrim($n))===strtolower(rtrim($name)))throw new RuntimeException('duplicate synthetic');
        $this->pending[$name]=new LockedOption($name,$value,$autoload);$this->after();return 1;
    }
    public function updateExact(LockedOption $old,string $value,string $autoload):int{
        $this->calls[]='update';$this->before();if(($this->pending[$old->name]??null)!==$old)return 0;
        $this->pending[$old->name]=new LockedOption($old->name,$value,$autoload);$this->after();return 1;
    }
    public function deleteExact(LockedOption $old,?int $expireAt=null):int{
        $this->calls[]='delete';$this->before();if(($this->pending[$old->name]??null)!==$old||($expireAt!==null&&$this->db->now<$expireAt))return 0;
        unset($this->pending[$old->name]);$this->after();return 1;
    }
    public function commit():void{
        $this->calls[]='commit';$this->db->rows=$this->pending;$this->pending=[];$this->tx=false;
        if($this->commitUncertain)throw new RuntimeException('private error');
    }
    public function rollback():void{$this->calls[]='rollback';if($this->rollbackFails)throw new RuntimeException('private error');$this->pending=[];$this->tx=false;}
    public function close():void{$this->calls[]='close';$this->closed=true;$this->pending=[];$this->tx=false;}
}
final class TxReader implements OwnedSession
{
    public function __construct(private TxDatabase $db){}
    public function inspect():SessionEvidence{return new SessionEvidence('primary','schema','reader2',true,true,true,true);}
    public function dbNow():int{return $this->db->now;}
    public function read(string $name):?string{return $this->db->rows[$name]->value??null;}
}
$n=0;function check(bool $ok,string $label):void{global $n;if(!$ok){fwrite(STDERR,"FAIL $label\n");exit(1);}++$n;}
function refused(callable $fn,string $label):void{try{$fn();check(false,$label);}catch(Throwable $e){check(!str_contains($e->getMessage(),'private error')&&$e->getPrevious()===null,$label);}}
function fixture():array{$db=new TxDatabase();$p=new TxPort($db);$w=new TransactionalLeaseWriter($p);$r=new TxReader($db);return [$db,$p,$w,$r,new Store($w,$r)];}
function countCall(TxPort $p,string $op):int{return count(array_filter($p->calls,fn($v)=>$v===$op));}
$a=new Lease('A',1100);$b=new Lease('B',1200);
[$db,$p,$w,$r,$s]=fixture();
check($s->acquire($a),'plain acquire confirmed');
check(countCall($p,'insert')===1&&countCall($p,'commit')===1,'acquire single insert and commit');
check(!$s->acquire($b),'contention returns false');
check(countCall($p,'insert')===1,'contender performs no DML');
$s->persist(Store::STATE,'state-A',$a);
check($r->read(Store::STATE)==='state-A','independent committed state');
$s->persist(Store::STATE,'state-A',$a);
check(countCall($p,'update')===0,'identical state/autoload causes no UPDATE');
$s->persist(Store::STATE,'state-B',$a);
check(countCall($p,'update')===1&&$r->read(Store::STATE)==='state-B','changed exact state explicit update');
$db->rows[Store::LINKS]=new LockedOption(Store::LINKS,'links','yes');
$s->persist(Store::LINKS,'links',$a);
check(countCall($p,'update')===2&&$db->rows[Store::LINKS]->autoload==='off','autoload-only change explicit update');
check(!$w->expireLease($a->bytes(),$a->expires),'early expiry refused');
$db->now=1100;check($w->expireLease($a->bytes(),$a->expires)===1,'exact expiry removed');
check($s->acquire($b),'successor acquired');check($w->releaseLease($a->bytes())===0,'old release no mutation');
check($s->release($b),'exact successor release');

foreach(['invisible','unlocked','insert','update','delete'] as $kind){
    [$db,$p,$w,$r,$s]=fixture();
    if($kind==='invisible')$p->visible=false;elseif($kind==='unlocked')$p->mdl=false;
    else $p->triggers[array_search($kind,['insert','update','delete'],true)]=1;
    refused(fn()=>$s->acquire($a),"missing trigger evidence $kind");
    check(countCall($p,'insert')===0&&countCall($p,'rollback')===1&&$p->closed,'trigger gate pre-DML rollback close');
}
foreach([Store::LOCK,Store::STATE,Store::LINKS] as $name){
    foreach([strtoupper($name),$name.' '] as $alias){
        [$db,$p,$w,$r,$s]=fixture();
        if($name!==Store::LOCK)check($s->acquire($a),'fixture lock acquired');
        $db->rows[$alias]=new LockedOption($alias,'old','yes');
        $before=countCall($p,'insert')+countCall($p,'update')+countCall($p,'delete');
        refused(fn()=>$name===Store::LOCK?$w->insertLease($a->bytes()):$w->persist($name,'new',$a->bytes(),$a->expires),'collated lock/target alias refused');
        check(countCall($p,'insert')+countCall($p,'update')+countCall($p,'delete')===$before,'alias no DML');
        check($db->rows[$alias]->value==='old'&&$db->rows[$alias]->autoload==='yes','alias exact bytes preserved');
    }
}
[$db,$p,$w,$r,$s]=fixture();check($s->acquire($a),'duplicate fixture acquired');
$p->beforeDml=function()use($p){$p->pending[strtoupper(Store::STATE)]=new LockedOption(strtoupper(Store::STATE),'collision','yes');};
refused(fn()=>$w->persist(Store::STATE,'unsafe',$a->bytes(),$a->expires),'plain insert duplicate collision rejected');
check(countCall($p,'update')===0&&countCall($p,'rollback')===1,'collision no UPDATE path rollback');
$before=countCall($p,'insert');refused(fn()=>$w->persist(Store::STATE,'retry',$a->bytes(),$a->expires),'poisoned duplicate retry refused');check(countCall($p,'insert')===$before,'no retry DML');
[$db,$p,$w,$r,$s]=fixture();check($s->acquire($a),'wait expiry fixture');
$p->onLock=function($name)use($db){if($name===Store::STATE)$db->now=1099;};
refused(fn()=>$w->persist(Store::STATE,'stale',$a->bytes(),$a->expires),'expiry after target lock wait');
check(!isset($db->rows[Store::STATE])&&countCall($p,'rollback')===1,'expiry rollback before DML');
[$db,$p,$w,$r,$s]=fixture();check($s->acquire($a),'commit reserve fixture');
$p->afterDml=function()use($db){$db->now=1099;};
refused(fn()=>$w->persist(Store::STATE,'stale',$a->bytes(),$a->expires),'reserve lost before commit');
check(!isset($db->rows[Store::STATE])&&countCall($p,'rollback')===1,'uncommitted state rolled back');
[$db,$p,$w,$r,$s]=fixture();check($s->acquire($a),'uncertain commit fixture');
$p->commitUncertain=true;
refused(fn()=>$w->persist(Store::STATE,'possibly-committed',$a->bytes(),$a->expires),'uncertain commit closes and poisons');
check($r->read(Store::STATE)==='possibly-committed'&&countCall($p,'rollback')===0,'no rollback after ambiguous commit');
$before=countCall($p,'insert');refused(fn()=>$w->persist(Store::STATE,'retry',$a->bytes(),$a->expires),'uncertain commit no retry');check(countCall($p,'insert')===$before,'no extra DML after ambiguous');
[$db,$p,$w,$r,$s]=fixture();check($s->acquire($a),'identity loss fixture');
$p->onLock=function($name)use($p){$p->id='reconnected';};
refused(fn()=>$w->persist(Store::STATE,'unsafe',$a->bytes(),$a->expires),'identity changes during lock');
check(countCall($p,'rollback')===0&&$p->closed,'no rollback on different physical session');
[$db,$p,$w,$r,$s]=fixture();check($s->acquire($a),'timeout fixture');
$p->beforeDml=function(){throw new RuntimeException('private error');};
refused(fn()=>$w->persist(Store::STATE,'timeout',$a->bytes(),$a->expires),'lock/DML timeout fails closed');
check(countCall($p,'rollback')===1&&$p->closed&&!isset($db->rows[Store::STATE]),'known error rolls back only owned transaction');
[$db,$p,$w,$r,$s]=fixture();$p->failBegin=true;refused(fn()=>$w->insertLease($a->bytes()),'uncertain begin closes');
check(countCall($p,'rollback')===0&&$p->closed,'no rollback when begin not confirmed');
[$db,$p,$w,$r,$s]=fixture();$p->tx=true;refused(fn()=>new TransactionalLeaseWriter($p),'preexisting transaction rejected');
check($p->closed,'untrusted active transaction closed, not manipulated');
// Drift exactly during the authoritative DB clock read, after the precheck.
foreach(['identity','active'] as $drift){
    foreach(['pre-dml'=>3,'precommit'=>4] as $phase=>$clockTarget){
        [$db,$p,$w,$r,$s]=fixture();check($s->acquire($a),'clock drift fixture acquire');
        $baselineInsert=countCall($p,'insert');$baselineCommit=countCall($p,'commit');
        $seen=0;$p->onClock=function()use($p,$drift,$clockTarget,&$seen):void{
            if(++$seen===$clockTarget){if($drift==='identity')$p->id='reconnected-clock';else $p->tx=false;}
        };
        refused(fn()=>$w->persist(Store::STATE,'unsafe',$a->bytes(),$a->expires),"$phase $drift drift blocked");
        check(countCall($p,'insert')===$baselineInsert+($phase==='precommit'?1:0),"$phase $drift no DML after clock drift");
        check(countCall($p,'commit')===$baselineCommit,"$phase $drift zero unsafe commit");
        check(countCall($p,'rollback')===0&&$p->closed&&!isset($db->rows[Store::STATE]),"$phase $drift no rollback on lost state/identity");
        $before=countCall($p,'insert');refused(fn()=>$w->persist(Store::STATE,'retry',$a->bytes(),$a->expires),'clock drift poisoned');check(countCall($p,'insert')===$before,'clock drift zero later writes');
    }
    [$db,$p,$w,$r,$s]=fixture();check($s->acquire($a),'expiry drift fixture acquire');
    $db->now=$a->expires;$seen=0;
    $p->onClock=function()use($p,$drift,&$seen):void{if(++$seen===2){if($drift==='identity')$p->id='reconnected-expiry';else $p->tx=false;}};
    refused(fn()=>$w->expireLease($a->bytes(),$a->expires),'expiry pre-DML drift blocked');
    check(countCall($p,'delete')===0&&countCall($p,'commit')===1&&$db->rows[Store::LOCK]->value===$a->bytes(),'expiry drift no delete or commit');
}
[$db,$p,$w]=fixture();
refused(fn()=>clone $w,'owned transaction writer cannot be cloned');
refused(fn()=>serialize($w),'owned transaction writer cannot be serialized');
$cfg=new MysqliOwnedConfig('localhost:/tmp/nonexistent.sock','synthetic','wp_options','11111111-2222-3333-4444-555555555555','utf8mb4','utf8mb4_unicode_ci');
refused(fn()=>(new NativeOwnedMysqliDialer())->open($cfg,new MysqliOwnedCredentials('synthetic','fake'),true),'native writer disabled before connect');
echo "$n/$n synthetic owned transaction writer checks passed\n";
