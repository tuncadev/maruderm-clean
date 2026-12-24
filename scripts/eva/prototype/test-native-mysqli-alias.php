<?php
declare(strict_types=1);
require_once __DIR__.'/owned-mysqli-factory.php';
use Maruderm\Eva\Prototype\{MysqliOwnedConfig,MysqliOwnedCredentials,OwnedMysqliFactory,NativeOwnedMysqliDialer,OwnedSessionStore as Store,Lease,ExactOptionSql};
if(PHP_SAPI!=='cli'||getenv('EVA_NATIVE_SYNTHETIC_ONLY')!=='1'||$argc!==4)throw new RuntimeException('Synthetic run only');
[$script,$socket,$uuid,$marker]=$argv;
if(!preg_match('~^/tmp/ozg-eva-native-[A-Za-z0-9]+/socket/mysqld\.sock$~D',$socket)
    ||realpath($socket)!==$socket||@filetype($socket)!=='socket'||strlen($socket)>107
    ||!preg_match('/^[a-f0-9]{32}$/D',$marker))throw new RuntimeException('Synthetic socket refused');
$cred=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR);
$password=$cred['password']??'';unset($cred);
if(!is_string($password)||!preg_match('/^[a-f0-9]{32}$/D',$password))throw new RuntimeException('Synthetic credential refused');
$n=0;
function check(bool $ok,string $label):void{global $n;if(!$ok){fwrite(STDERR,"FAIL $label\n");exit(1);}++$n;}
function blocked(callable $fn,string $label):void{try{$fn();check(false,$label);}catch(Throwable $e){check($e->getPrevious()===null,$label);}}
function control(string $socket,string $uuid,string $marker):mysqli {
    $c=mysqli_init();if(!$c||!$c->options(MYSQLI_OPT_CONNECT_TIMEOUT,3)||!$c->real_connect('localhost','root','','eva_synthetic',0,$socket,0)||!$c->autocommit(true))throw new RuntimeException('Synthetic control refused');
    $row=$c->query('SELECT @@server_uuid,DATABASE(),CONNECTION_ID(),@@session.autocommit')->fetch_row();
    if($row[0]!==$uuid||$row[1]!=='eva_synthetic'||(string)$row[2]!==(string)$c->thread_id||(string)$row[3]!=='1'
        ||($c->query('SELECT marker FROM synthetic_marker')->fetch_row()[0]??null)!==$marker)throw new RuntimeException('Synthetic identity refused');
    return $c;
}
$ctrl=control($socket,$uuid,$marker);
$cfg=new MysqliOwnedConfig('localhost:'.$socket,'eva_synthetic','wp_options',$uuid,'utf8mb4','utf8mb4_unicode_ci');
$credentials=new MysqliOwnedCredentials('eva_fixture',$password);unset($password);
$dialer=new NativeOwnedMysqliDialer();
$w=$dialer->open($cfg,$credentials,true);$r=$dialer->open($cfg,$credentials,false);
$wi=$w->inspect();$ri=$r->inspect();
check($wi->valid()&&$ri->valid()&&$wi->serverIdentity===$uuid&&$ri->serverIdentity===$uuid&&$wi->schemaIdentity==='eva_synthetic'&&$ri->schemaIdentity==='eva_synthetic'&&$wi->sessionIdentity!==$ri->sessionIdentity,'native socket exact primary/schema distinct physical sessions autocommit charset role and index');
$w->close();$r->close();
$wrongCfg=new MysqliOwnedConfig('localhost:'.$socket,'eva_synthetic','wp_options','11111111-2222-3333-4444-555555555555','utf8mb4','utf8mb4_unicode_ci');
blocked(fn()=>(new OwnedMysqliFactory($dialer))->create($wrongCfg,$credentials),'wrong primary UUID refused');
$badTable=new MysqliOwnedConfig('localhost:'.$socket,'eva_synthetic','bad_options',$uuid,'utf8mb4','utf8mb4_unicode_ci');
blocked(fn()=>(new OwnedMysqliFactory($dialer))->create($badTable,$credentials),'missing full unique option_name refused');
$s=(new OwnedMysqliFactory($dialer))->create($cfg,$credentials);$lease=new Lease('native-lease',time()+120);
check($s->acquire($lease),'native factory insert-only lease');
$s->persist(Store::STATE,'native-state',$lease);$s->persist(Store::LINKS,'native-links',$lease);
check($s->read(Store::STATE)==='native-state'&&$s->read(Store::LINKS)==='native-links','native independent committed state and links');
check($s->release($lease),'native exact release');
// Synthetic controller only: reset rows and insert aliases, preserving original bytes/autoload.
function put(mysqli $c,string $name,string $value,string $autoload='alias-autoload'):void {
    $q=$c->prepare('INSERT INTO wp_options(option_name,option_value,autoload) VALUES (?,?,?)');$q->bind_param('sss',$name,$value,$autoload);$q->execute();$q->close();
}
function bytes(mysqli $c,string $name):?array{
    $q=$c->prepare('SELECT option_name,option_value,autoload FROM wp_options WHERE BINARY option_name=BINARY ?');$q->bind_param('s',$name);$q->execute();$row=$q->get_result()->fetch_row();$q->close();return $row;
}
foreach([strtoupper(Store::LOCK),Store::LOCK.' '] as $alias){
    $ctrl->query('DELETE FROM wp_options');put($ctrl,$alias,'alias-lock');
    foreach(['read','insert','expire','release'] as $op){
        $c=$dialer->open($cfg,$credentials,true);
        blocked(fn()=>match($op){'read'=>$c->read(Store::LOCK),'insert'=>$c->insertLease($lease->bytes()),'expire'=>$c->expireLease('alias-lock',1),'release'=>$c->releaseLease('alias-lock')},"lock alias $op refused");
        $c->close();check(bytes($ctrl,$alias)===[$alias,'alias-lock','alias-autoload'],"lock alias $op bytes and autoload preserved");
    }
}
foreach([Store::STATE,Store::LINKS] as $name){
    foreach([strtoupper($name),$name.' '] as $alias){
        $ctrl->query('DELETE FROM wp_options');put($ctrl,Store::LOCK,$lease->bytes(),'off');put($ctrl,$alias,'alias-data');
        $c=$dialer->open($cfg,$credentials,true);
        blocked(fn()=>$c->read($name),'state/link alias read refused');$c->close();
        $c=$dialer->open($cfg,$credentials,true);
        blocked(fn()=>$c->persist($name,'unsafe',$lease->bytes(),$lease->expires),'state/link alias fenced update refused');$c->close();
        check(bytes($ctrl,$alias)===[$alias,'alias-data','alias-autoload'],'state/link alias bytes and autoload preserved');
    }
}
// Controlled race: preprobe exact name absent, holder locks lease, contender's
// exact revised SQL begins and remains in flight, holder inserts colliding
// uppercase alias then commits. Observe whether no-op still fires trigger.
$ctrl->query('DELETE FROM wp_options');put($ctrl,Store::LOCK,$lease->bytes(),'off');
$holder=control($socket,$uuid,$marker);$contender=control($socket,$uuid,$marker);
check(count(array_unique([$ctrl->thread_id,$holder->thread_id,$contender->thread_id]))===3,'race connections distinct');
$ctrl->query('CREATE TABLE synthetic_trigger_log (id bigint unsigned AUTO_INCREMENT PRIMARY KEY, old_name varchar(191)) ENGINE=InnoDB');
$ctrl->query('CREATE TRIGGER synthetic_alias_update AFTER UPDATE ON wp_options FOR EACH ROW INSERT INTO synthetic_trigger_log(old_name) VALUES(OLD.option_name)');
$holder->begin_transaction();$leaseName=Store::LOCK;$stateName=Store::STATE;
check(($holder->query("SELECT option_value FROM wp_options WHERE option_name='$leaseName' FOR UPDATE")->fetch_row()[0]??null)===$lease->bytes(),'exact lease row held');
check(($contender->query("SELECT option_name FROM wp_options WHERE option_name='$stateName'")->fetch_row())===null,'collated target preprobe absent');
$contender->query('SET SESSION innodb_lock_wait_timeout=10');
$sql=ExactOptionSql::persist('`wp_options`');
$args=[$stateName,'unsafe-race',$leaseName,$leaseName,$lease->bytes(),$lease->expires];
foreach($args as $arg){$v=is_int($arg)?(string)$arg:"'".$contender->real_escape_string($arg)."'";$sql=preg_replace_callback('/\?/',fn()=>$v,$sql,1);}
$contender->query($sql,MYSQLI_ASYNC);$ready=[$contender];$err=[];$rej=[];
check(mysqli_poll($ready,$err,$rej,0,200000)===0,'racing statement still in flight');
$alias=strtoupper($stateName);put($holder,$alias,'race-alias');$holder->commit();
$ready=[$contender];$err=[];$rej=[];check(mysqli_poll($ready,$err,$rej,8,0)===1,'racing statement completed after holder commit');
check($contender->reap_async_query()===true&&$contender->affected_rows===0,'conditional duplicate alias no-op zero affected');
check(bytes($ctrl,$alias)===[$alias,'race-alias','alias-autoload'],'race alias exact bytes and autoload preserved');
$triggerCount=(int)($ctrl->query('SELECT COUNT(*) FROM synthetic_trigger_log')->fetch_row()[0]??-1);
echo "duplicate_noop_update_trigger_count=$triggerCount\n";
echo "$n/$n actual native socket/alias checks passed\n";
if($triggerCount!==0){echo "RELEASE BLOCKER: alias no-op still invoked UPDATE trigger\n";exit(9);}
