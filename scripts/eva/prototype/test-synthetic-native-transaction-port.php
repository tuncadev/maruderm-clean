<?php
declare(strict_types=1);
require_once __DIR__.'/synthetic-native-transaction-port.php';
use Maruderm\Eva\Prototype\{SyntheticNativeTransactionPort as Port,TransactionalLeaseWriter as Writer,OwnedSessionStore as Store,Lease};
if(PHP_SAPI!=='cli'||getenv('EVA_TX_SYNTHETIC_ONLY')!=='1'||$argc!==4)throw new RuntimeException('Synthetic run only');
[$script,$socket,$uuid,$marker]=$argv;
if(!preg_match('~^/tmp/ozg-eva-tx-[A-Za-z0-9]+/socket/mysqld\.sock$~D',$socket)||realpath($socket)!==$socket||@filetype($socket)!=='socket')throw new RuntimeException('Synthetic socket refused');
$creds=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR);$password=$creds['password']??'';unset($creds);
if(!is_string($password)||!preg_match('/^[a-f0-9]{32}$/D',$password))throw new RuntimeException('Synthetic credential refused');
$n=0;function check(bool $ok,string $label):void{global $n;if(!$ok){fwrite(STDERR,"FAIL $label\n");exit(1);}++$n;}
function blocked(callable $fn,string $label):void{try{$fn();check(false,$label);}catch(Throwable){check(true,$label);}}
function control(string $socket,string $uuid,string $marker):mysqli{
    $c=mysqli_init();if(!$c||!$c->options(MYSQLI_OPT_CONNECT_TIMEOUT,3)||!$c->real_connect('localhost','root','','eva_synthetic',0,$socket,0)||!$c->autocommit(true))throw new RuntimeException('Synthetic control refused');
    $r=$c->query('SELECT @@server_uuid,DATABASE(),CONNECTION_ID()')->fetch_row();
    if($r[0]!==$uuid||$r[1]!=='eva_synthetic'||(string)$r[2]!==(string)$c->thread_id||($c->query('SELECT marker FROM synthetic_marker')->fetch_row()[0]??null)!==$marker)throw new RuntimeException('Synthetic control identity refused');
    return $c;
}
function put(mysqli $c,string $name,string $value,string $autoload):void{
    $s=$c->prepare('INSERT INTO wp_options(option_name,option_value,autoload) VALUES(?,?,?)');$s->bind_param('sss',$name,$value,$autoload);$s->execute();$s->close();
}
function exact(mysqli $c,string $name):?array{
    $s=$c->prepare('SELECT option_name,option_value,autoload FROM wp_options WHERE BINARY option_name=BINARY ?');$s->bind_param('s',$name);$s->execute();$r=$s->get_result()->fetch_row();$s->close();return $r;
}
function waitClock(Port $r,int $expiry):void{$deadline=hrtime(true)+10_000_000_000;while($r->dbNow()<$expiry){if(hrtime(true)>=$deadline)throw new RuntimeException('Clock wait refused');usleep(100000);}}
$ctrl=control($socket,$uuid,$marker);
$newPort=fn(int $wait=3,bool $reader=false)=>new Port($socket,$uuid,$marker,$password,$wait,$reader);
// Positive instrumentation setup was performed only by the disposable root.
check(($ctrl->query("SELECT ENABLED FROM performance_schema.setup_instruments WHERE NAME='transaction'")->fetch_row()[0]??null)==='YES','transaction instrumentation enabled');
check((int)$ctrl->query("SELECT COUNT(*) FROM performance_schema.setup_consumers WHERE NAME IN ('global_instrumentation','thread_instrumentation','events_transactions_current') AND ENABLED='YES'")->fetch_row()[0]===3,'transaction consumers enabled');
$ctrl->query("UPDATE performance_schema.setup_consumers SET ENABLED='NO' WHERE NAME='events_transactions_current'");
blocked(fn()=>$newPort(),'unknown transaction instrumentation refuses connection');
$ctrl->query("UPDATE performance_schema.setup_consumers SET ENABLED='YES' WHERE NAME='events_transactions_current'");
$r=$newPort(3,true);$ri=$r->inspect();
$p=$newPort();$pi=$p->inspect();
check(!$p->active()&&!$r->active(),'positively observed idle transaction state');
check($pi->valid()&&$ri->valid()&&$pi->sessionIdentity!==$ri->sessionIdentity,'distinct owned physical sessions on synthetic primary/schema');
// Positive visible zero triggers and actual MDL. A trigger CREATE from a
// different control session must time out while SELECT FOR UPDATE holds MDL.
$p->begin();check($p->active(),'positively observed explicit active transaction');$p->lockOption(Store::LOCK);$e=$p->triggerEvidence();
check($e->safe(),'positive direct trigger privilege and GRANTED transaction SHARED_WRITE MDL');
$ddl=control($socket,$uuid,$marker);$ddl->query('SET SESSION lock_wait_timeout=1');
$t0=hrtime(true);
try{$ddl->query("CREATE TRIGGER blocked_ddl AFTER INSERT ON wp_options FOR EACH ROW INSERT INTO synthetic_trigger_log(kind) VALUES('ddl')");check(false,'DDL must not pass held metadata lock');}
catch(mysqli_sql_exception $e){check($e->getCode()===1205&&(hrtime(true)-$t0)<8e9,'actual competing trigger DDL times out');}
$p->rollback();check(!$p->active(),'positively observed inactive after rollback');$ddl->close();
// Visible trigger must refuse before any DML; log remains empty.
$ctrl->query("CREATE TRIGGER test_insert AFTER INSERT ON wp_options FOR EACH ROW INSERT INTO synthetic_trigger_log(kind) VALUES('insert')");
$p->begin();$p->lockOption(Store::LOCK);$e=$p->triggerEvidence();
check($e->metadataVisible&&$e->tableMetadataLocked&&$e->insert===1&&!$e->safe(),'visible INSERT trigger counted');
$p->rollback();
$tw=new Writer($p);$s=new Store($tw,$r);$a=new Lease('A',$r->dbNow()+120);
blocked(fn()=>$s->acquire($a),'trigger blocks acquisition before DML');
check(exact($ctrl,Store::LOCK)===null&&(int)$ctrl->query('SELECT COUNT(*) FROM synthetic_trigger_log')->fetch_row()[0]===0,'no row or trigger effect');
$ctrl->query('DROP TRIGGER test_insert');
// No direct TRIGGER privilege means no positive visibility, even with empty list.
$ctrl->query("REVOKE TRIGGER ON eva_synthetic.wp_options FROM 'eva_tx_fixture'@'localhost'");
$blind=$newPort();$blind->begin();$blind->lockOption(Store::LOCK);$ev=$blind->triggerEvidence();
check(!$ev->metadataVisible&&!$ev->safe(),'missing trigger grant refuses visibility');$blind->rollback();
$bw=new Writer($blind);$bs=new Store($bw,$r);
blocked(fn()=>$bs->acquire($a),'invisible triggers block write');check(exact($ctrl,Store::LOCK)===null,'invisible gate no DML');
$ctrl->query("GRANT TRIGGER ON eva_synthetic.wp_options TO 'eva_tx_fixture'@'localhost'");
$p=$newPort();$tw=new Writer($p);$s=new Store($tw,$r);
$a=new Lease('A',$r->dbNow()+120);check($s->acquire($a),'positive gate allows plain insert');
$s->persist(Store::STATE,'state-A',$a);$s->persist(Store::STATE,'state-A',$a);$s->persist(Store::LINKS,'links-A',$a);
check($r->read(Store::STATE)==='state-A'&&$r->read(Store::LINKS)==='links-A','independent reader exact committed values');
// Actual uppercase/PAD SPACE target aliases rejected without write.
foreach([Store::STATE,Store::LINKS] as $name){
 foreach([strtoupper($name),$name.' '] as $alias){
    $ctrl->query("DELETE FROM wp_options WHERE option_name='".$ctrl->real_escape_string($name)."'");
    put($ctrl,$alias,'alias','yes');$aw=new Writer($newPort());
    blocked(fn()=>$aw->persist($name,'unsafe',$a->bytes(),$a->expires),'equivalent target refused');
    check(exact($ctrl,$alias)===[$alias,'alias','yes'],'alias bytes and autoload retained');
    $ctrl->query("DELETE FROM wp_options WHERE option_name='".$ctrl->real_escape_string($name)."'");
 }
}
// RR absent target gap: competing alias insert remains in-flight while locked,
// then succeeds after rollback. RC separate control shows absent gap can allow
// alias insertion; plain duplicate INSERT fails (no UPDATE trigger).
$holder=$newPort();$holder->begin();$holder->lockOption(Store::LOCK);check($holder->lockOption(Store::STATE)===null,'RR absent target gap locked');
$contender=control($socket,$uuid,$marker);$contender->query('SET SESSION innodb_lock_wait_timeout=5');
$alias=strtoupper(Store::STATE);
$contender->query("INSERT INTO wp_options(option_name,option_value,autoload) VALUES('$alias','rr-alias','yes')",MYSQLI_ASYNC);
$ready=[$contender];$err=[];$reject=[];check(mysqli_poll($ready,$err,$reject,0,200000)===0,'RR contender remains in flight');
$holder->rollback();$ready=[$contender];$err=[];$reject=[];check(mysqli_poll($ready,$err,$reject,6,0)===1&&$contender->reap_async_query()===true,'RR rollback releases gap');
check(exact($ctrl,$alias)===[$alias,'rr-alias','yes'],'RR alias inserted only after lock release');
$ctrl->query("DELETE FROM wp_options WHERE option_name='$alias'");
$ctrl->query("CREATE TRIGGER test_update AFTER UPDATE ON wp_options FOR EACH ROW INSERT INTO synthetic_trigger_log(kind) VALUES('update')");
$rc=control($socket,$uuid,$marker);$rc->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');$rc->begin_transaction();
check(($rc->query("SELECT option_name FROM wp_options FORCE INDEX(option_name) WHERE option_name='".Store::STATE."' FOR UPDATE")->fetch_row())===null,'RC absent target read');
put($ctrl,$alias,'rc-alias','yes');check(exact($ctrl,$alias)!==null,'RC other session inserts colliding alias');
try{put($rc,Store::STATE,'unsafe','off');check(false,'plain insert duplicate refused');}
catch(mysqli_sql_exception $e){check($e->getCode()===1062,'plain insert returns duplicate error');}
$rc->rollback();check(exact($ctrl,$alias)===[$alias,'rc-alias','yes']&&(int)$ctrl->query('SELECT COUNT(*) FROM synthetic_trigger_log')->fetch_row()[0]===0,'RC duplicate no UPDATE trigger and alias preserved');
$ctrl->query('DROP TRIGGER test_update');$ctrl->query("DELETE FROM wp_options WHERE option_name='$alias'");
// Actual lock timeout with holder, then rollback and poisoned writer.
$holder=$newPort();$holder->begin();$held=$holder->lockOption(Store::LOCK);check($held!==null&&$held->value===$a->bytes(),'exact lease held for timeout');
$timeoutWriter=new Writer($newPort(1));$t0=hrtime(true);
blocked(fn()=>$timeoutWriter->persist(Store::STATE,'timeout',$a->bytes(),$a->expires),'actual lock timeout poisons writer');
check(hrtime(true)-$t0>=800_000_000&&hrtime(true)-$t0<8_000_000_000,'timeout bounded');
$holder->rollback();blocked(fn()=>$timeoutWriter->persist(Store::STATE,'retry',$a->bytes(),$a->expires),'timeout cannot retry');
check(exact($ctrl,Store::STATE)===null,'timeout no stale update');
// Actual explicit rollback hides uncommitted insertion from observer.
$roll=$newPort();$roll->begin();$roll->lockOption(Store::LOCK);$roll->lockOption(Store::STATE);
check($roll->insertExact(Store::STATE,'uncommitted','off')===1,'synthetic private transaction inserted');
check($r->read(Store::STATE)===null,'independent observer hides uncommitted');
$roll->rollback();check($r->read(Store::STATE)===null,'rollback preserved absence');
// DB-clock exact expiry/successor and former owner refusal.
check($s->release($a),'release initial lease');$short=new Lease('short',$r->dbNow()+4);check($s->acquire($short),'short lease acquired');
waitClock($r,$short->expires);check($tw->expireLease($short->bytes(),$short->expires)===1,'DB clock exact expiry');
$b=new Lease('B',$r->dbNow()+120);check($s->acquire($b),'successor lease acquired');$s->persist(Store::STATE,'successor',$b);
$old=new Writer($newPort());blocked(fn()=>$old->persist(Store::STATE,'stale',$short->bytes(),$short->expires),'former owner refused');
check($r->read(Store::STATE)==='successor','successor preserved');
// Recheck actual physical identity and control marker immediately before KILL.
$wi=$p->inspect();$control=control($socket,$uuid,$marker);
check($wi->identicalTo($p->inspect())&&ctype_digit($wi->sessionIdentity)&&(string)$control->thread_id!==$wi->sessionIdentity,'exact synthetic writer/control verified');
$control->query('KILL CONNECTION '.(int)$wi->sessionIdentity);
blocked(fn()=>$s->persist(Store::STATE,'loss',$b),'connection loss poisons store');
blocked(fn()=>$s->persist(Store::STATE,'retry',$b),'loss cannot retry');
check($r->inspect()->identicalTo($ri)&&$r->read(Store::STATE)==='successor','reader physical identity and committed state preserved');
echo "$n/$n actual synthetic native transaction port checks passed\n";
