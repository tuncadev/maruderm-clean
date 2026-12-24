<?php
declare(strict_types=1);
require_once __DIR__.'/owned-mysqli-factory.php';
use Maruderm\Eva\Prototype\{MysqliEndpoint,MysqliOwnedConfig,MysqliOwnedCredentials,OwnedMysqliConnection,OwnedMysqliDialer,OwnedMysqliFactory,NativeOwnedMysqliSession,SessionEvidence,OwnedSessionStore,ExactOptionSql};

$n=0;
function check(bool $ok,string $label):void{global $n;if(!$ok){fwrite(STDERR,"FAIL $label\n");exit(1);}++$n;}
function refused(callable $fn,string $label):void{
    try{$fn();check(false,$label);}catch(Throwable $e){check(!str_contains($e->getMessage(),'synthetic-secret')&&$e->getPrevious()===null,$label);}
}
const UUID='11111111-2222-3333-4444-555555555555';
function config(string $host='localhost:/run/synthetic.sock',string $schema='synthetic',string $table='wp_options',string $uuid=UUID,string $charset='utf8mb4',string $collation='utf8mb4_unicode_ci',?string $ca=null,?string $sha=null,int $flags=0,int $timeout=5,int $lock=5):MysqliOwnedConfig{
    return new MysqliOwnedConfig($host,$schema,$table,$uuid,$charset,$collation,$ca,$sha,$flags,$timeout,$lock);
}
foreach([
 ['db.example.test','db.example.test',3306,null],['DB.EXAMPLE.TEST:3307','db.example.test',3307,null],
 ['127.0.0.1:3306','127.0.0.1',3306,null],['[2001:db8::1]:3307','[2001:db8::1]',3307,null],
 ['[::1]','[::1]',3306,null],['localhost:/run/synthetic.sock','localhost',0,'/run/synthetic.sock']
] as [$input,$host,$port,$socket]){
    $e=MysqliEndpoint::parse($input);
    check($e->host===$host&&$e->port===$port&&$e->socket===$socket,"exact endpoint $input");
}
foreach(['p:db.example.test','P:db.example.test','localhost','localhost:3306','localhost:3306:/run/a.sock','localhost:relative.sock',
    'localhost:/run/../x.sock','localhost:/run//x.sock','localhost:/'.str_repeat('a',108),'db:0','db:0001','db:65536','db:-1','db:abc',
    'db;other','db.example.test/path',' db','db ','db.example..test','-db.example','db-.example','2001:db8::1','[not-ipv6]:3306','db@other','db:3306:extra','127.1','2130706433','999.999.999.999','0x7f000001','0177.0.0.1','127.000.0.1','0x7f.0.0.1','[0:0:0:0:0:0:0:1]','[2001:DB8::1]',"db\0host"] as $bad)
    refused(fn()=>MysqliEndpoint::parse($bad),'unsupported endpoint refused');
check(config()->endpoint->socket==='/run/synthetic.sock','explicit socket accepted');
// Socket path check happens before authentication and accepts no ordinary files/aliases.
$testdir=rtrim(sys_get_temp_dir(),'/').'/eva-config-socket-'.bin2hex(random_bytes(8));mkdir($testdir,0700);
try{
    $target=$testdir.'/plain.sock';file_put_contents($target,'synthetic');
    check(!MysqliEndpoint::parse('localhost:'.$target)->canonicalSocketAvailable(),'ordinary file cannot be used as socket');
    check(!MysqliEndpoint::parse('localhost:'.$testdir.'/missing.sock')->canonicalSocketAvailable(),'missing socket refused before auth');
    symlink($testdir,$testdir.'/alias');
    check(!MysqliEndpoint::parse('localhost:'.$testdir.'/alias/plain.sock')->canonicalSocketAvailable(),'noncanonical parent refused');
}finally{@unlink($testdir.'/alias');@unlink($testdir.'/plain.sock');@rmdir($testdir);}

$ca='/synthetic/ca.pem';$hash=str_repeat('a',64);
check(config('db.example.test',ca:$ca,sha:$hash)->endpoint->socket===null,'explicit TCP verified CA config accepted; no file access');
foreach([
 fn()=>config('db.example.test'),fn()=>config('db.example.test',ca:'relative.pem',sha:$hash),
 fn()=>config('db.example.test',ca:$ca,sha:'bad'),fn()=>config(ca:$ca,sha:$hash),
 fn()=>config(schema:'x;evil'),fn()=>config(table:'wp_options`'),fn()=>config(uuid:'unknown'),
 fn()=>config(charset:'utf8',collation:'utf8_general_ci'),fn()=>config(collation:'latin1_swedish_ci'),
 fn()=>config(collation:"utf8mb4_ci';"),fn()=>config(flags:1),fn()=>config(flags:65536),
 fn()=>config(timeout:0),fn()=>config(timeout:11),fn()=>config(lock:0),fn()=>config(lock:21),
] as $bad)refused($bad,'invalid config refused');
$creds=new MysqliOwnedCredentials('synthetic-user','synthetic-secret');
ob_start();var_dump($creds);$dump=ob_get_clean();
check(!str_contains($dump,'synthetic-secret')&&!str_contains($dump,'synthetic-user'),'debug redacts both credential fields');
refused(fn()=>serialize($creds),'credentials serialization refused');
refused(fn()=>new MysqliOwnedCredentials('','synthetic-secret'),'empty user refused');
check((new ReflectionClass(NativeOwnedMysqliSession::class))->getConstructor()->isPrivate(),'no externally wrapped/shared mysqli handle');

final class FakeConnection implements OwnedMysqliConnection {
    public bool $closed=false;public bool $fail=false;public bool $auto=true;public int $inspections=0;public ?Closure $onInspect=null;public string $server=UUID;public string $schema='synthetic';
    public function __construct(public string $identity){}
    public function inspect():SessionEvidence{++$this->inspections;if($this->onInspect)($this->onInspect)($this);if($this->fail)throw new RuntimeException('synthetic-secret');return new SessionEvidence($this->server,$this->schema,$this->identity,true,true,$this->auto,true);}
    public function close():void{$this->closed=true;}
    public function dbNow():int{return 1000;}
    public function read(string $name):?string{return null;}
    public function insertLease(string $value):bool{throw new LogicException('No writes in factory tests');}
    public function expireLease(string $value,int $expiry):int{throw new LogicException('No writes in factory tests');}
    public function releaseLease(string $value):int{throw new LogicException('No writes in factory tests');}
    public function persist(string $name,string $value,string $lease,int $expiry):int{throw new LogicException('No writes in factory tests');}
}
final class FakeDialer implements OwnedMysqliDialer {
    public array $roles=[];public bool $failSecond=false;
    public function __construct(public FakeConnection $w,public FakeConnection $r){}
    public function open(MysqliOwnedConfig $config,#[SensitiveParameter] MysqliOwnedCredentials $credentials,bool $write):OwnedMysqliConnection{
        $this->roles[]=$write;
        if(!$write&&$this->failSecond)throw new RuntimeException('synthetic-secret');
        return $write?$this->w:$this->r;
    }
}
$w=new FakeConnection('1');$r=new FakeConnection('2');$dialer=new FakeDialer($w,$r);
$store=(new OwnedMysqliFactory($dialer))->create(config(),$creds);
check($store instanceof OwnedSessionStore&&$dialer->roles===[true,false]&&!$w->closed&&!$r->closed,'exact writer and reader created');
foreach(['server','schema','identity','auto','fail'] as $field){
    $w=new FakeConnection('1');$r=new FakeConnection('2');
    $r->$field=match($field){'server'=>'wrong','schema'=>'other','identity'=>'1','auto'=>false,'fail'=>true};
    refused(fn()=>(new OwnedMysqliFactory(new FakeDialer($w,$r)))->create(config(),$creds),'incorrect or unavailable reader evidence fails closed');
    check($w->closed&&$r->closed,'failed factory closes both');
}
$w=new FakeConnection('1');$r=new FakeConnection('2');$d=new FakeDialer($w,$r);$d->failSecond=true;
refused(fn()=>(new OwnedMysqliFactory($d))->create(config(),$creds),'second connection error masked');
check($w->closed&&!$r->closed,'failed second dial closes opened writer only');
// Both sessions drift to the same wrong primary and schema between factory
// verification and Store constructor reinspection: exact snapshots must bind.
$w=new FakeConnection('1');$r=new FakeConnection('2');
foreach([$w,$r] as $c)$c->onInspect=function(FakeConnection $c):void{if($c->inspections===2){$c->server='other-primary';$c->schema='other-schema';}};
refused(fn()=>(new OwnedMysqliFactory(new FakeDialer($w,$r)))->create(config(),$creds),'matching wrong primary/schema after reinspection refused');
check($w->closed&&$r->closed,'drift closes both exact sessions');
$w=new FakeConnection('1');$r=new FakeConnection('2');
$w->onInspect=function(FakeConnection $c):void{if($c->inspections===2)$c->identity='3';};
refused(fn()=>(new OwnedMysqliFactory(new FakeDialer($w,$r)))->create(config(),$creds),'same-primary writer physical identity drift refused');
check($w->closed&&$r->closed,'physical drift closes both');
// Pure option-name identity and SQL contract: no engine proof here.
$t='`wp_options`';
foreach([OwnedSessionStore::LOCK,OwnedSessionStore::STATE,OwnedSessionStore::LINKS] as $name){
    ExactOptionSql::assertName($name,$name);check(true,'exact row accepted');
    ExactOptionSql::assertName($name,null);check(true,'absence accepted');
    refused(fn()=>ExactOptionSql::assertName($name,strtoupper($name)),'case-equivalent alias refused');
    refused(fn()=>ExactOptionSql::assertName($name,$name.' '),'space-equivalent alias refused');
}
check(str_contains(ExactOptionSql::probe($t),'WHERE option_name=?')&&!str_contains(ExactOptionSql::probe($t),'BINARY'),'collated probe detects equivalent aliases');
foreach([ExactOptionSql::read($t),ExactOptionSql::expire($t),ExactOptionSql::release($t)] as $sql)
    check(str_contains($sql,'option_name=? AND BINARY option_name=BINARY ?'),'read/delete includes byte-exact identity');
$persist=ExactOptionSql::persist($t);
check(str_contains($persist,'BINARY eva_lease.option_name=BINARY ?')&&str_contains($persist,'BINARY eva_lease.option_value=BINARY ?'),'fenced write exact lease identity');
check(str_contains($persist,'option_value=IF(BINARY `wp_options`.option_name=BINARY VALUES(option_name),VALUES(option_value),`wp_options`.option_value)'),'duplicate conflict preserves alias bytes');
check(str_contains($persist,"autoload=IF(BINARY `wp_options`.option_name=BINARY VALUES(option_name),'off',`wp_options`.autoload)"),'duplicate conflict preserves alias autoload');

echo "$n/$n offline mysqli config/factory checks passed\n";
