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
            foreach([$w,$r] as $c){
                $e=$c->inspect();
                if(!$e->valid()||$e->serverIdentity!==$config->expectedPrimaryUuid||$e->schemaIdentity!==$config->schema)throw new \RuntimeException('DB identity mismatch');
            }
            return new OwnedSessionStore($w,$r);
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
            if($config->endpoint->socket!==null&&(@filetype($config->endpoint->socket)!=='socket'||is_link($config->endpoint->socket)))throw new \RuntimeException('Explicit DB socket refused');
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
    private function change(string $sql,string $types,mixed ...$values):int
    {
        if(!$this->write)throw new \LogicException('Reader writes refused');
        return $this->guarded(function()use($sql,$types,$values):int{
            $stmt=@$this->db->prepare($sql);if(!$stmt)throw new \RuntimeException('DB prepare failed');
            try{if(!@$stmt->bind_param($types,...$values)||!@$stmt->execute())throw new \RuntimeException('DB write failed');return $stmt->affected_rows;}
            finally{@$stmt->close();}
        });
    }
    private function table():string{return '`'.$this->config->optionsTable.'`';}
    public function dbNow():int{return $this->guarded(fn()=>(int)$this->scalarRaw('SELECT UNIX_TIMESTAMP()'));}
    public function read(string $name):?string
    {
        if(!in_array($name,[OwnedSessionStore::LOCK,OwnedSessionStore::STATE,OwnedSessionStore::LINKS],true))throw new \InvalidArgumentException('Unsupported option identity');
        return $this->guarded(fn()=>$this->scalarRaw('SELECT option_value FROM '.$this->table().' WHERE option_name=?','s',$name));
    }
    public function insertLease(string $value):bool{return $this->change("INSERT IGNORE INTO ".$this->table()."(option_name,option_value,autoload) VALUES (?,?,'off')",'ss',OwnedSessionStore::LOCK,$value)===1;}
    public function expireLease(string $value,int $expiry):int{return $this->change('DELETE FROM '.$this->table().' WHERE option_name=? AND BINARY option_value=BINARY ? AND UNIX_TIMESTAMP()>=?','ssi',OwnedSessionStore::LOCK,$value,$expiry);}
    public function releaseLease(string $value):int{return $this->change('DELETE FROM '.$this->table().' WHERE option_name=? AND BINARY option_value=BINARY ?','ss',OwnedSessionStore::LOCK,$value);}
    public function persist(string $name,string $value,string $lease,int $expiry):int
    {
        if(!in_array($name,[OwnedSessionStore::STATE,OwnedSessionStore::LINKS],true))throw new \InvalidArgumentException('Unsupported option identity');
        $t=$this->table();
        return $this->change("INSERT INTO $t(option_name,option_value,autoload) SELECT ?,?,'off' FROM $t AS eva_lease WHERE eva_lease.option_name=? AND BINARY eva_lease.option_value=BINARY ? AND UNIX_TIMESTAMP()<? FOR UPDATE ON DUPLICATE KEY UPDATE option_value=VALUES(option_value),autoload='off'",'ssssi',$name,$value,OwnedSessionStore::LOCK,$lease,$expiry);
    }
}
