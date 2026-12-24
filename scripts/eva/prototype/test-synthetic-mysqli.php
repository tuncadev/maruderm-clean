<?php
declare(strict_types=1);
require_once __DIR__.'/synthetic-mysqli-session.php';
use Maruderm\Eva\Prototype\{SyntheticMysqliSession,OwnedSessionStore as Store,Lease};

if(PHP_SAPI!=='cli'||getenv('EVA_SYNTHETIC_ONLY')!=='1'||$argc!==3)throw new RuntimeException('Synthetic run only');
[$script,$socket,$marker]=$argv;
$n=0;
function check(bool $ok,string $label):void{global $n;if(!$ok){fwrite(STDERR,"FAIL $label\n");exit(1);}++$n;}
function blocked(callable $fn,string $label):void{try{$fn();check(false,$label);}catch(Throwable){check(true,$label);}}
function waitDbClock(SyntheticMysqliSession $reader,int $expiry):void {
    $deadline=hrtime(true)+10_000_000_000;
    while($reader->dbNow()<$expiry){if(hrtime(true)>=$deadline)throw new RuntimeException('Synthetic DB expiry wait timed out');usleep(100000);}
}
function controlEvidence(mysqli $db,string $marker,string $server):array {
    $m=$db->query('SELECT marker FROM synthetic_marker')->fetch_row()[0]??null;
    $e=$db->query('SELECT @@server_uuid AS server,DATABASE() AS schema_name,CONNECTION_ID() AS session_name,@@session.autocommit AS auto_mode')->fetch_assoc();
    if($m!==$marker||$e['server']!==$server||$e['schema_name']!=='eva_synthetic'
        ||(string)$db->thread_id!==(string)$e['session_name']||(string)$e['auto_mode']!=='1')throw new RuntimeException('Synthetic control identity invalid');
    return $e;
}
function control(string $socket,string $marker,string $server):mysqli {
    $db=mysqli_init();
    if(!$db||!$db->options(MYSQLI_OPT_CONNECT_TIMEOUT,3)||!$db->real_connect('localhost','root','','eva_synthetic',0,$socket,0)||!$db->autocommit(true))throw new RuntimeException('Synthetic control connection failed');
    controlEvidence($db,$marker,$server);
    return $db;
}

$w=new SyntheticMysqliSession($socket,$marker,true);
$r=new SyntheticMysqliSession($socket,$marker,false);
$wi=$w->inspect();$ri=$r->inspect();
check($wi->valid()&&$ri->valid(),'fresh owned evidence');
check($wi->serverIdentity===$ri->serverIdentity&&$wi->schemaIdentity===$ri->schemaIdentity,'same primary and schema');
check($wi->sessionIdentity!==$ri->sessionIdentity,'distinct physical server connection ids');
$s=new Store($w,$r);
$a=new Lease('synthetic-A',$w->dbNow()+120);
check($s->acquire($a),'insert-only acquisition independently confirmed');
$s->persist(Store::STATE,'synthetic-state-A',$a);
check($r->read(Store::STATE)==='synthetic-state-A','independent committed state');
$s->persist(Store::LINKS,'synthetic-links-A',$a);
check($r->read(Store::LINKS)==='synthetic-links-A','independent committed links');
check(!$s->expire($a),'DB clock refuses early expiry');
check($s->release($a),'exact release');
$short=new Lease('synthetic-expiring',$w->dbNow()+3);
check($s->acquire($short),'short lease acquired');
waitDbClock($r,$short->expires);
check(!$s->owns($short),'exact DB-clock expiry');
check($s->expire($short),'stale owner expired');
$b=new Lease('synthetic-B',$w->dbNow()+120);
check($s->acquire($b),'successor acquired');
$s->persist(Store::STATE,'synthetic-state-B',$b);
check($w->persist(Store::STATE,'stale-A',$short->bytes(),$short->expires)===0,'stale direct fenced statement affects zero');
check($r->read(Store::STATE)==='synthetic-state-B','successor state preserved');

// Real simultaneous contention: a separate verified holder locks the lease row,
// stale writer begins BEFORE expiry, holder replaces expired lease and state in
// one transaction, then commits. The waiting stale statement must affect zero.
check($s->release($b),'release prior positive fixture');
$c=new Lease('synthetic-C',$r->dbNow()+4);
check($s->acquire($c),'concurrency lease acquired');
$s->persist(Store::STATE,'synthetic-before-contention',$c);
$holder=control($socket,$marker,$wi->serverIdentity);
$contender=control($socket,$marker,$wi->serverIdentity);
$hi=controlEvidence($holder,$marker,$wi->serverIdentity);
$ci=controlEvidence($contender,$marker,$wi->serverIdentity);
check(count(array_unique([$wi->sessionIdentity,$ri->sessionIdentity,(string)$hi['session_name'],(string)$ci['session_name']]))===4,'holder, contender, writer and observer physically distinct');
$contender->query('SET SESSION innodb_lock_wait_timeout=10');
$holder->begin_transaction();
$lock=Store::LOCK;$state=Store::STATE;
$held=$holder->query("SELECT option_value FROM wp_options WHERE option_name='$lock' FOR UPDATE")->fetch_row()[0]??null;
check($held===$c->bytes(),'holder acquired exact lease row lock');
$old=$contender->real_escape_string($c->bytes());$expiry=$c->expires;
check($r->dbNow()<$expiry,'stale statement starts before expiry');
$contender->query("INSERT INTO wp_options(option_name,option_value,autoload) SELECT '$state','synthetic-stale-waiter','off' FROM wp_options AS eva_lease WHERE eva_lease.option_name='$lock' AND BINARY eva_lease.option_value=BINARY '$old' AND UNIX_TIMESTAMP()<$expiry FOR UPDATE ON DUPLICATE KEY UPDATE option_value=VALUES(option_value),autoload='off'",MYSQLI_ASYNC);
$ready=[$contender];$errors=[];$reject=[];
check(mysqli_poll($ready,$errors,$reject,0,200000)===0,'stale fenced statement demonstrably waits on lease row');
check($r->read(Store::STATE)==='synthetic-before-contention','observer sees committed prior state while lock held');
waitDbClock($r,$expiry);
$d=new Lease('synthetic-D',$r->dbNow()+120);
$oldHeld=$holder->real_escape_string($c->bytes());$newHeld=$holder->real_escape_string($d->bytes());
$holder->query("DELETE FROM wp_options WHERE option_name='$lock' AND BINARY option_value=BINARY '$oldHeld' AND UNIX_TIMESTAMP()>=$expiry");
check($holder->affected_rows===1,'holder removes exact expired lease by DB clock');
$holder->query("INSERT IGNORE INTO wp_options(option_name,option_value,autoload) VALUES ('$lock','$newHeld','off')");
check($holder->affected_rows===1,'holder inserts successor without overwrite');
$holder->query("UPDATE wp_options SET option_value='synthetic-successor-D' WHERE option_name='$state'");
check($r->read(Store::STATE)==='synthetic-before-contention','uncommitted successor hidden from observer');
$holder->commit();
$ready=[$contender];$errors=[];$reject=[];
check(mysqli_poll($ready,$errors,$reject,8,0)===1,'waiting stale statement completed after commit');
check($contender->reap_async_query()===true&&$contender->affected_rows===0,'waiting stale statement affects zero');
check($r->read(Store::LOCK)===$d->bytes()&&$r->read(Store::STATE)==='synthetic-successor-D','successor exact committed lease and value preserved');

// Real rollback: observer cannot see uncommitted write and rollback restores state.
$holder->begin_transaction();
$holder->query("UPDATE wp_options SET option_value='synthetic-rollback' WHERE option_name='$state'");
check($r->read(Store::STATE)==='synthetic-successor-D','observer cannot see rollback candidate');
$holder->rollback();
check($r->read(Store::STATE)==='synthetic-successor-D','rollback preserved committed value');

// Real lock error: bounded one-second timeout on separate store writer.
$timeoutWriter=new SyntheticMysqliSession($socket,$marker,true,1);
$timeoutReader=new SyntheticMysqliSession($socket,$marker,false);
$timeoutStore=new Store($timeoutWriter,$timeoutReader);
$holder->begin_transaction();
$held=$holder->query("SELECT option_value FROM wp_options WHERE option_name='$lock' FOR UPDATE")->fetch_row()[0]??null;
check($held===$d->bytes(),'exact successor row held for timeout');
$start=hrtime(true);
blocked(fn()=>$timeoutStore->persist(Store::STATE,'synthetic-timeout-write',$d),'actual lock timeout poisons store');
$elapsed=(hrtime(true)-$start)/1e9;
check($elapsed>=0.8&&$elapsed<8.0,'lock timeout bounded');
$holder->rollback();
blocked(fn()=>$timeoutStore->persist(Store::STATE,'synthetic-forbidden-retry',$d),'poisoned timeout store refuses retry');
check($r->read(Store::STATE)==='synthetic-successor-D','timeout and retry did not alter committed value');

// Kill only the exact current writer, independently re-inspecting both
// physical identities and control's marker/schema/primary immediately before KILL.
$admin=control($socket,$marker,$wi->serverIdentity);
$ai=controlEvidence($admin,$marker,$wi->serverIdentity);
$currentWriter=$w->inspect();
check($currentWriter->identicalTo($wi)&&ctype_digit($currentWriter->sessionIdentity),'writer identity rechecked before KILL');
check((string)$ai['session_name']!==$currentWriter->sessionIdentity,'control distinct and same verified synthetic server/schema');
$admin->query('KILL CONNECTION '.(int)$currentWriter->sessionIdentity);
blocked(fn()=>$w->inspect(),'killed connection does not transparently reconnect');
blocked(fn()=>$s->persist(Store::STATE,'unsafe-after-kill',$d),'store refuses after connection loss');
blocked(fn()=>$s->persist(Store::STATE,'retry-after-kill',$d),'poisoned store refuses retry');
check($r->inspect()->identicalTo($ri),'independent reader physical identity unchanged');
check($r->read(Store::STATE)==='synthetic-successor-D','committed value remains after connection loss');
echo "$n/$n actual disposable MySQL identity, concurrency, rollback and fence checks passed\n";
