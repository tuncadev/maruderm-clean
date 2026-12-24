<?php
declare(strict_types=1);
require_once __DIR__.'/synthetic-mysqli-session.php';
use Maruderm\Eva\Prototype\{SyntheticMysqliSession,OwnedSessionStore as Store,Lease};

if(PHP_SAPI!=='cli'||getenv('EVA_SYNTHETIC_ONLY')!=='1'||$argc!==3)throw new RuntimeException('Synthetic run only');
[$script,$socket,$marker]=$argv;
$n=0;
function check(bool $ok,string $label):void{global $n;if(!$ok){fwrite(STDERR,"FAIL $label\n");exit(1);}++$n;}
function blocked(callable $fn,string $label):void{try{$fn();check(false,$label);}catch(Throwable){check(true,$label);}}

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
while($w->dbNow()<$short->expires){usleep(100000);}
check(!$s->owns($short),'exact DB-clock expiry');
check($s->expire($short),'stale owner expired');
$b=new Lease('synthetic-B',$w->dbNow()+120);
check($s->acquire($b),'successor acquired');
$s->persist(Store::STATE,'synthetic-state-B',$b);
check($w->persist(Store::STATE,'stale-A',$short->bytes(),$short->expires)===0,'stale direct fenced statement affects zero');
check($r->read(Store::STATE)==='synthetic-state-B','successor state preserved');

// Kill only the verified synthetic writer connection; no shared or other DB session.
$admin=mysqli_init();
if(!$admin||!$admin->real_connect('localhost','root','','eva_synthetic',0,$socket,0))throw new RuntimeException('Synthetic control connection failed');
$sentinel=$admin->query('SELECT marker FROM synthetic_marker')->fetch_row()[0]??null;
check($sentinel===$marker,'control connection exact run marker');
check(ctype_digit($wi->sessionIdentity),'writer physical id numeric');
$admin->query('KILL CONNECTION '.(int)$wi->sessionIdentity);
blocked(fn()=>$w->inspect(),'killed connection does not transparently reconnect');
blocked(fn()=>$s->persist(Store::STATE,'unsafe-after-kill',$b),'store refuses after connection loss');
blocked(fn()=>$s->persist(Store::STATE,'retry-after-kill',$b),'poisoned store refuses retry');
check($r->inspect()->identicalTo($ri),'independent reader physical identity unchanged');
check($r->read(Store::STATE)==='synthetic-state-B','committed value remains after connection loss');
echo "$n/$n actual disposable MySQL identity and fence checks passed\n";
