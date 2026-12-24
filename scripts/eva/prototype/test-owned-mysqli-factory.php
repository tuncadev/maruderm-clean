<?php
declare(strict_types=1);
require_once __DIR__.'/owned-mysqli-factory.php';
use Maruderm\Eva\Prototype\{MysqliEndpoint,MysqliOwnedConfig,MysqliOwnedCredentials,OwnedMysqliConnection,OwnedMysqliDialer,OwnedMysqliFactory,NativeOwnedMysqliSession,SessionEvidence,OwnedSessionStore};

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
    'db;other','db.example.test/path',' db','db ','db.example..test','-db.example','db-.example','2001:db8::1','[not-ipv6]:3306','db@other','db:3306:extra',"db\0host"] as $bad)
    refused(fn()=>MysqliEndpoint::parse($bad),'unsupported endpoint refused');
check(config()->endpoint->socket==='/run/synthetic.sock','explicit socket accepted');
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
    public bool $closed=false;public bool $fail=false;public bool $auto=true;public string $server=UUID;public string $schema='synthetic';
    public function __construct(public string $identity){}
    public function inspect():SessionEvidence{if($this->fail)throw new RuntimeException('synthetic-secret');return new SessionEvidence($this->server,$this->schema,$this->identity,true,true,$this->auto,true);}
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
echo "$n/$n offline mysqli config/factory checks passed\n";
