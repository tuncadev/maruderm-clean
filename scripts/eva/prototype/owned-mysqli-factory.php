<?php
declare(strict_types=1);
namespace Maruderm\Eva\Prototype;
require_once __DIR__.'/owned-session-store.php';
require_once __DIR__.'/owned-mysqli-config.php';

interface OwnedMysqliConnection extends LeaseWriter { public function close():void; }
interface OwnedMysqliDialer
{
    public function open(MysqliOwnedConfig $config,#[\SensitiveParameter] MysqliOwnedCredentials $credentials,bool $write):OwnedMysqliConnection;
}
/** Creates two exclusively owned sessions, verifies exact expected identity, no retry. */
final class OwnedMysqliFactory
{
    public function __construct(private readonly OwnedMysqliDialer $dialer){}
    public function create(MysqliOwnedConfig $config,#[\SensitiveParameter] MysqliOwnedCredentials $credentials):OwnedSessionStore
    {
        $w=null;$r=null;
        try{
            $w=$this->dialer->open($config,$credentials,true);
            $r=$this->dialer->open($config,$credentials,false);
            $we=$w->inspect();$re=$r->inspect();
            foreach([$we,$re] as $e){
                if(!$e->valid()||$e->serverIdentity!==$config->expectedPrimaryUuid||$e->schemaIdentity!==$config->schema)throw new \RuntimeException('DB identity mismatch');
            }
            // Bind exact verified sessions into the store; a later reinspection
            // must not silently accept a different shared primary/schema.
            return new OwnedSessionStore($w,$r,$we,$re);
        }catch(\Throwable $e){
            foreach([$w,$r] as $c)if($c!==null){try{$c->close();}catch(\Throwable){}}
            throw new \RuntimeException('EVA owned connection setup refused');
        }
    }
}
/**
 * Candidate native dialer only, intentionally unreferenced by WP.
 * Fresh mysqli_init per connection, no pooling or transparent retry.
 * Config and key trust must be independently established by future bootstrap.
 */
final class NativeOwnedMysqliDialer implements OwnedMysqliDialer
{
    public function open(MysqliOwnedConfig $config,#[\SensitiveParameter] MysqliOwnedCredentials $credentials,bool $write):OwnedMysqliConnection
    {
        return NativeOwnedMysqliSession::open($config,$credentials,$write);
    }
}
/** Pure SQL identity contract; actual MySQL alias checks remain a release gate. */
final class ExactOptionSql
{
    public static function assertName(string $expected,?string $actual):void
    {
        if($actual!==null&&$actual!==$expected)throw new \RuntimeException('DB option alias refused');
    }
    // Collated index search intentionally detects a case-equivalent existing row.
    public static function probe(string $t):string{return "SELECT option_name FROM $t WHERE option_name=?";}
    public static function read(string $t):string{return "SELECT option_value FROM $t WHERE option_name=? AND BINARY option_name=BINARY ?";}
    public static function insert(string $t):string{return "INSERT IGNORE INTO $t(option_name,option_value,autoload) VALUES (?,?,'off')";}
    public static function expire(string $t):string{return "DELETE FROM $t WHERE option_name=? AND BINARY option_name=BINARY ? AND BINARY option_value=BINARY ? AND UNIX_TIMESTAMP()>=?";}
    public static function release(string $t):string{return "DELETE FROM $t WHERE option_name=? AND BINARY option_name=BINARY ? AND BINARY option_value=BINARY ?";}
    public static function persist(string $t):string
    {
        // Byte-exact lease identity, and never replace a case-equivalent
        // conflicting target's bytes or autoload. Pre/post alias probes fail
        // closed; conditional no-op is the atomic race backstop, not proof
        // that a conflicting update path has no trigger side effects.
        $same="BINARY $t.option_name=BINARY VALUES(option_name)";
        return "INSERT INTO $t(option_name,option_value,autoload) SELECT ?,?,'off' FROM $t AS eva_lease WHERE eva_lease.option_name=? AND BINARY eva_lease.option_name=BINARY ? AND BINARY eva_lease.option_value=BINARY ? AND UNIX_TIMESTAMP()<? FOR UPDATE ON DUPLICATE KEY UPDATE option_value=IF($same,VALUES(option_value),$t.option_value),autoload=IF($same,'off',$t.autoload)";
    }
}
final class NativeOwnedMysqliSession implements OwnedMysqliConnection
{
    private bool $closed=false;
    private function __construct(private readonly \mysqli $db,private readonly MysqliOwnedConfig $config,private readonly bool $write){}
    private function __clone(){}
    public function __serialize():array{throw new \LogicException('Owned DB session cannot be serialized');}
    public static function open(MysqliOwnedConfig $config,#[\SensitiveParameter] MysqliOwnedCredentials $credentials,bool $write):OwnedMysqliConnection
    {
        $db=null;
        try{
            if(PHP_VERSION_ID<80400||!extension_loaded('mysqli')||!str_starts_with(mysqli_get_client_info(),'mysqlnd'))throw new \RuntimeException('Unsupported native client');
            $db=mysqli_init();if(!$db||!@$db->options(MYSQLI_OPT_CONNECT_TIMEOUT,$config->connectTimeout))throw new \RuntimeException('DB init failed');
            $flags=0;
            if($config->endpoint->socket!==null&&!$config->endpoint->canonicalSocketAvailable())throw new \RuntimeException('Explicit DB socket refused');
            if($config->endpoint->socket===null){
                if(!defined('MYSQLI_OPT_SSL_VERIFY_SERVER_CERT')||!is_file($config->tlsCaPath)||!is_readable($config->tlsCaPath)||realpath($config->tlsCaPath)!==$config->tlsCaPath
                    ||!hash_equals($config->tlsCaSha256,(string)@hash_file('sha256',$config->tlsCaPath))
                    ||!@$db->ssl_set(null,null,$config->tlsCaPath,null,null)
                    ||!@$db->options(MYSQLI_OPT_SSL_VERIFY_SERVER_CERT,true))throw new \RuntimeException('DB TLS refused');
                $flags=MYSQLI_CLIENT_SSL;
            }
            $ok=$credentials->use(static function(#[\SensitiveParameter] string $user,#[\SensitiveParameter] string $password)use($db,$config,$flags):bool{
                return @$db->real_connect($config->endpoint->host,$user,$password,$config->schema,$config->endpoint->port,$config->endpoint->socket,$flags);
            });
            if(!$ok||!@$db->set_charset($config->charset)||!@$db->autocommit(true)
                ||!@$db->query("SET SESSION collation_connection='".$config->collation."'")
                ||!@$db->query('SET SESSION innodb_lock_wait_timeout='.$config->lockWait))throw new \RuntimeException('DB configuration refused');
            $session=new NativeOwnedMysqliSession($db,$config,$write);$session->inspect();return $session;
        }catch(\Throwable $e){
            if($db instanceof \mysqli){try{@$db->close();}catch(\Throwable){}}
            throw new \RuntimeException('EVA owned connection setup refused');
        }
    }
    public function __destruct(){$this->close();}
    public function close():void{if(!$this->closed){$this->closed=true;try{@$this->db->close();}catch(\Throwable){}}}
    private function guarded(callable $action):mixed
    {
        if($this->closed)throw new \RuntimeException('EVA owned connection closed');
        try{return $action();}catch(\Throwable){$this->close();throw new \RuntimeException('EVA owned connection failed');}
    }
    public function inspect():SessionEvidence
    {
        return $this->guarded(function():SessionEvidence{
            $result=@$this->db->query('SELECT @@server_uuid AS server,DATABASE() AS schema_name,CONNECTION_ID() AS session_name,@@session.autocommit AS auto_mode,@@session.character_set_client AS client_charset,@@session.character_set_connection AS conn_charset,@@session.character_set_results AS result_charset,@@session.collation_connection AS collation_name,@@global.read_only AS primary_ro,@@global.super_read_only AS primary_sro');
            if(!$result instanceof \mysqli_result||!is_array($r=$result->fetch_assoc()))throw new \RuntimeException('DB metadata invalid');
            $ssl=@$this->db->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
            $cipher=$ssl instanceof \mysqli_result?($ssl->fetch_row()[1]??null):null;
            if($r['server']!==$this->config->expectedPrimaryUuid||$r['schema_name']!==$this->config->schema||!ctype_digit((string)$r['session_name'])
                ||(string)$r['session_name']!==(string)$this->db->thread_id||(string)$r['auto_mode']!=='1'
                ||$r['client_charset']!==$this->config->charset||$r['conn_charset']!==$this->config->charset||$r['result_charset']!==$this->config->charset
                ||$r['collation_name']!==$this->config->collation||(string)$r['primary_ro']!=='0'||(string)$r['primary_sro']!=='0'
                ||!is_string($cipher)||($this->config->endpoint->socket===null?$cipher==='':$cipher!==''))throw new \RuntimeException('DB identity/configuration refused');
            // Actual table engine/index and server role are verified on every inspection.
            $table=$this->config->optionsTable;
            if($this->scalarRaw("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?", 's',$table)!=='InnoDB'
                ||(int)$this->scalarRaw("SELECT COUNT(*) FROM (SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND NON_UNIQUE=0 GROUP BY INDEX_NAME HAVING COUNT(*)=1 AND MAX(COLUMN_NAME='option_name')=1 AND MAX(SUB_PART IS NOT NULL)=0) AS eva_unique",'s',$table)<1)throw new \RuntimeException('DB option fence schema refused');
            return new SessionEvidence($r['server'],$r['schema_name'],(string)$r['session_name'],true,true,true,true);
        });
    }
    private function scalarRaw(string $sql,string $types='',mixed ...$values):?string
    {
        $stmt=@$this->db->prepare($sql);if(!$stmt)throw new \RuntimeException('DB prepare failed');
        try{
            if(($types!==''&&!@$stmt->bind_param($types,...$values))||!@$stmt->execute())throw new \RuntimeException('DB query failed');
            $result=@$stmt->get_result();if(!$result instanceof \mysqli_result)throw new \RuntimeException('DB result unavailable');
            $row=$result->fetch_row();return $row===null?null:(is_null($row[0])?null:(string)$row[0]);
        }finally{@$stmt->close();}
    }
    private function assertExactName(string $name):void
    {
        ExactOptionSql::assertName($name,$this->scalarRaw(ExactOptionSql::probe($this->table()),'s',$name));
    }
    private function change(array $names,string $sql,string $types,mixed ...$values):int
    {
        if(!$this->write)throw new \LogicException('Reader writes refused');
        return $this->guarded(function()use($names,$sql,$types,$values):int{
            foreach($names as $name)$this->assertExactName($name);
            $stmt=@$this->db->prepare($sql);if(!$stmt)throw new \RuntimeException('DB prepare failed');
            try{if(!@$stmt->bind_param($types,...$values)||!@$stmt->execute())throw new \RuntimeException('DB write failed');$affected=$stmt->affected_rows;}
            finally{@$stmt->close();}
            foreach($names as $name)$this->assertExactName($name);
            return $affected;
        });
    }
    private function table():string{return '`'.$this->config->optionsTable.'`';}
    public function dbNow():int{return $this->guarded(fn()=>(int)$this->scalarRaw('SELECT UNIX_TIMESTAMP()'));}
    public function read(string $name):?string
    {
        if(!in_array($name,[OwnedSessionStore::LOCK,OwnedSessionStore::STATE,OwnedSessionStore::LINKS],true))throw new \InvalidArgumentException('Unsupported option identity');
        return $this->guarded(function()use($name):?string{
            $this->assertExactName($name);
            $value=$this->scalarRaw(ExactOptionSql::read($this->table()),'ss',$name,$name);
            $this->assertExactName($name);
            return $value;
        });
    }
    public function insertLease(string $value):bool
    {return $this->change([OwnedSessionStore::LOCK],ExactOptionSql::insert($this->table()),'ss',OwnedSessionStore::LOCK,$value)===1;}
    public function expireLease(string $value,int $expiry):int
    {return $this->change([OwnedSessionStore::LOCK],ExactOptionSql::expire($this->table()),'sssi',OwnedSessionStore::LOCK,OwnedSessionStore::LOCK,$value,$expiry);}
    public function releaseLease(string $value):int
    {return $this->change([OwnedSessionStore::LOCK],ExactOptionSql::release($this->table()),'sss',OwnedSessionStore::LOCK,OwnedSessionStore::LOCK,$value);}
    public function persist(string $name,string $value,string $lease,int $expiry):int
    {
        if(!in_array($name,[OwnedSessionStore::STATE,OwnedSessionStore::LINKS],true))throw new \InvalidArgumentException('Unsupported option identity');
        return $this->change([OwnedSessionStore::LOCK,$name],ExactOptionSql::persist($this->table()),'sssssi',$name,$value,OwnedSessionStore::LOCK,OwnedSessionStore::LOCK,$lease,$expiry);
    }
}
