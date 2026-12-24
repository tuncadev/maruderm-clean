<?php
declare(strict_types=1);
namespace Maruderm\Eva\Prototype;
require_once __DIR__.'/owned-transaction-writer.php';

/**
 * TEST ONLY: synthetic private socket/schema/account/marker, no WP config.
 * Positive metadata proof requires direct synthetic TRIGGER table privilege
 * and visible GRANTED TRANSACTION SHARED_WRITE MDL for this exact table/thread.
 * If instrumentation/privilege is unavailable, DML is refused.
 */
final class SyntheticNativeTransactionPort implements OwnedTransactionPort
{
    private \mysqli $db;
    private bool $tx=false;
    private bool $closed=false;
    private string $id;
    /** @var array<string, LockedOption|null> exact requested lock/gap identities */
    private array $locked=[];
    private ?int $commitExpiry=null;
    public function __construct(string $socket,string $uuid,string $marker,#[\SensitiveParameter] string $password,private readonly int $lockWait=3,private readonly bool $readOnly=false)
    {
        $this->expectedUuid=$uuid;$this->marker=$marker;
        if(PHP_SAPI!=='cli'||getenv('EVA_TX_SYNTHETIC_ONLY')!=='1'
            ||!preg_match('~^/tmp/ozg-eva-tx-[A-Za-z0-9]+/socket/mysqld\.sock$~D',$socket)
            ||strlen($socket)>107||realpath($socket)!==$socket||@filetype($socket)!=='socket'
            ||!preg_match('/^[a-f0-9]{32}$/D',$marker)||!preg_match('/^[a-f0-9]{32}$/D',$password)
            ||$lockWait<1||$lockWait>10)throw new \RuntimeException('Synthetic transaction endpoint refused');
        try{
            $db=mysqli_init();
            if(!$db||!@$db->options(MYSQLI_OPT_CONNECT_TIMEOUT,3)||!@$db->real_connect('localhost','eva_tx_fixture',$password,'eva_synthetic',0,$socket,0)
                ||!@$db->set_charset('utf8mb4')||!@$db->autocommit(true)
                ||!@$db->query("SET SESSION collation_connection='utf8mb4_unicode_ci'")
                ||!@$db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ')
                ||!@$db->query('SET SESSION innodb_lock_wait_timeout='.$lockWait))throw new \RuntimeException('Synthetic setup refused');
            $this->db=$db;$this->id=(string)$db->thread_id;
            if(!$this->inspect()->valid()||$this->scalar('SELECT marker FROM synthetic_marker')!==$marker)throw new \RuntimeException('Synthetic run identity refused');
            if($this->active())throw new \RuntimeException('Synthetic initial transaction state refused');
            if($this->scalar("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wp_options'")!=='InnoDB'
                ||$this->scalar("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wp_options' AND INDEX_NAME='option_name' AND NON_UNIQUE=0 AND COLUMN_NAME='option_name' AND SUB_PART IS NULL")!=='1'
                ||$this->scalar("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wp_options' AND INDEX_NAME='option_name'")!=='1')throw new \RuntimeException('Synthetic option index refused');
        }catch(\Throwable){$this->close();throw new \RuntimeException('Synthetic transaction setup refused');}
    }
    private readonly string $expectedUuid;
    private readonly string $marker;
    private function __clone(){}
    public function __serialize():array{throw new \LogicException('Synthetic port not serializable');}
    public function __unserialize(array $data):void{throw new \LogicException('Synthetic port not serializable');}
    public function __destruct(){$this->close();}
    public function close():void
    {
        if(!$this->closed){$this->closed=true;$this->tx=false;$this->locked=[];if(isset($this->db)){try{@$this->db->close();}catch(\Throwable){}}}
    }
    public function inspect():SessionEvidence
    {
        if($this->closed)throw new \RuntimeException('Synthetic port closed');
        $q=@$this->db->query('SELECT @@server_uuid AS primary_id,DATABASE() AS schema_id,CONNECTION_ID() AS physical_id,@@session.autocommit AS auto_mode,@@session.transaction_isolation AS isolation_mode,@@session.character_set_client AS client_charset,@@session.character_set_connection AS charset_id,@@session.character_set_results AS result_charset,@@session.collation_connection AS collation_id,@@global.read_only AS ro,@@global.super_read_only AS sro,CURRENT_USER() AS account_id');
        if(!$q instanceof \mysqli_result||!is_array($r=$q->fetch_assoc())||$r['primary_id']!==$this->expectedUuid||$r['schema_id']!=='eva_synthetic'
            ||(string)$r['physical_id']!==$this->id||(string)$this->db->thread_id!==$this->id||(string)$r['auto_mode']!=='1'||$r['isolation_mode']!=='REPEATABLE-READ'
            ||$r['client_charset']!=='utf8mb4'||$r['charset_id']!=='utf8mb4'||$r['result_charset']!=='utf8mb4'||$r['collation_id']!=='utf8mb4_unicode_ci'||(string)$r['ro']!=='0'||(string)$r['sro']!=='0'
            ||$r['account_id']!=='eva_tx_fixture@localhost'||$this->scalar('SELECT marker FROM synthetic_marker')!==$this->marker)throw new \RuntimeException('Synthetic physical identity refused');
        return new SessionEvidence($r['primary_id'],$r['schema_id'],$this->id,true,true,true,true);
    }
    /** Positive server-side transaction evidence from enabled instrumentation. */
    public function active():bool
    {
        if($this->closed)throw new \RuntimeException('Synthetic port closed');
        $this->assertPhysical();
        if($this->scalar("SELECT ENABLED FROM performance_schema.setup_instruments WHERE NAME='transaction'")!=='YES'
            ||$this->scalar("SELECT COUNT(*) FROM performance_schema.setup_consumers WHERE NAME IN ('global_instrumentation','thread_instrumentation','events_transactions_current') AND ENABLED='YES'")!=='3'
            ||$this->scalar("SELECT INSTRUMENTED FROM performance_schema.threads WHERE PROCESSLIST_ID=CONNECTION_ID()")!=='YES')throw new \RuntimeException('Synthetic transaction instrumentation unavailable');
        $row=$this->row("SELECT e.STATE,e.AUTOCOMMIT,e.END_EVENT_ID FROM performance_schema.events_transactions_current e JOIN performance_schema.threads t ON e.THREAD_ID=t.THREAD_ID WHERE t.PROCESSLIST_ID=CONNECTION_ID()");
        if($row===null||!in_array($row[0],['ACTIVE','COMMITTED','ROLLED BACK'],true)||!in_array($row[1],['YES','NO'],true))throw new \RuntimeException('Synthetic transaction state unknown');
        // Current autocommit introspection may itself be ACTIVE; only an explicit
        // non-autocommit event counts as the owned transaction.
        $serverActive=$row[0]==='ACTIVE'&&$row[1]==='NO'&&$row[2]===null;
        if($serverActive!==$this->tx)throw new \RuntimeException('Synthetic server transaction lifecycle mismatch');
        $this->assertPhysical();return $serverActive;
    }
    private function row(string $sql,string $types='',mixed ...$values):?array
    {
        $stmt=@$this->db->prepare($sql);if(!$stmt)throw new \RuntimeException('Synthetic prepare failed');
        try{if(($types!==''&&!@$stmt->bind_param($types,...$values))||!@$stmt->execute())throw new \RuntimeException('Synthetic statement failed');
            $result=@$stmt->get_result();if(!$result instanceof \mysqli_result)throw new \RuntimeException('Synthetic result unavailable');
            return $result->fetch_row();
        }finally{@$stmt->close();}
    }
    private function scalar(string $sql,string $types='',mixed ...$values):?string
    {$r=$this->row($sql,$types,...$values);return $r===null||$r[0]===null?null:(string)$r[0];}
    private function assertPhysical():void
    {
        if($this->closed||(string)$this->db->thread_id!==$this->id||$this->scalar('SELECT CONNECTION_ID()')!==$this->id)throw new \RuntimeException('Synthetic physical identity lost');
    }
    public function dbNow():int{return (int)$this->scalar('SELECT UNIX_TIMESTAMP()');}
    private static function name(string $name):void
    {if(!in_array($name,[OwnedSessionStore::LOCK,OwnedSessionStore::STATE,OwnedSessionStore::LINKS],true))throw new \InvalidArgumentException('Synthetic option refused');}
    public function read(string $name):?string
    {
        self::name($name);$r=$this->row('SELECT option_name,option_value FROM wp_options FORCE INDEX(option_name) WHERE option_name=?','s',$name);
        if($r!==null&&$r[0]!==$name)throw new \RuntimeException('Synthetic alias refused');
        return $r===null?null:(string)$r[1];
    }
    public function begin():void
    {
        $this->inspect();if($this->readOnly||$this->active()||!@$this->db->begin_transaction(MYSQLI_TRANS_START_READ_WRITE))throw new \RuntimeException('Synthetic begin refused');
        $this->tx=true;$this->locked=[];$this->commitExpiry=null;if(!$this->active())throw new \RuntimeException('Synthetic BEGIN not confirmed');
    }
    public function lockOption(string $name):?LockedOption
    {
        self::name($name);$this->inspect();if(!$this->active())throw new \RuntimeException('Synthetic lock outside transaction');
        $r=$this->row('SELECT option_name,option_value,autoload FROM wp_options FORCE INDEX(option_name) WHERE option_name=? FOR UPDATE','s',$name);
        $locked=$r===null?null:new LockedOption((string)$r[0],(string)$r[1],(string)$r[2]);
        $this->locked[$name]=$locked;return $locked;
    }
    public function triggerEvidence():TriggerEvidence
    {
        if(!$this->active()||$this->locked===[])return new TriggerEvidence(false,false,-1,-1,-1);
        $this->inspect();
        // Direct exact table privilege proves the synthetic account can see all
        // triggers on this table; do not infer visibility from an empty list.
        $visible=$this->scalar("SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES WHERE BINARY GRANTEE=BINARY ? AND TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wp_options' AND PRIVILEGE_TYPE='TRIGGER'",'s',"'eva_tx_fixture'@'localhost'")==='1';
        // Positive observation of transaction-duration MDL for this table and
        // physical connection, not merely local belief that SELECT locked it.
        $mdl=(int)$this->scalar("SELECT COUNT(*) FROM performance_schema.metadata_locks m JOIN performance_schema.threads t ON m.OWNER_THREAD_ID=t.THREAD_ID WHERE t.PROCESSLIST_ID=CONNECTION_ID() AND m.OBJECT_TYPE='TABLE' AND m.OBJECT_SCHEMA=DATABASE() AND m.OBJECT_NAME='wp_options' AND m.LOCK_STATUS='GRANTED' AND m.LOCK_DURATION='TRANSACTION' AND m.LOCK_TYPE='SHARED_WRITE'")>0;
        if(!$visible||!$mdl)return new TriggerEvidence($visible,$mdl,-1,-1,-1);
        $r=$this->row("SELECT COALESCE(SUM(EVENT_MANIPULATION='INSERT'),0),COALESCE(SUM(EVENT_MANIPULATION='UPDATE'),0),COALESCE(SUM(EVENT_MANIPULATION='DELETE'),0) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='wp_options'");
        if($r===null)throw new \RuntimeException('Synthetic trigger metadata unavailable');
        return new TriggerEvidence(true,true,(int)$r[0],(int)$r[1],(int)$r[2]);
    }
    private function requireLocked(string $name,?LockedOption $old):void
    {
        self::name($name);$this->inspect();
        if(!$this->active()||!array_key_exists($name,$this->locked)||$this->locked[$name]!==$old||($old!==null&&$old->name!==$name)
            ||!$this->triggerEvidence()->safe())throw new \RuntimeException('Synthetic DML refused');
    }
    private function change(string $sql,string $types,mixed ...$values):int
    {
        $stmt=@$this->db->prepare($sql);if(!$stmt)throw new \RuntimeException('Synthetic prepare failed');
        try{if(!@$stmt->bind_param($types,...$values)||!@$stmt->execute())throw new \RuntimeException('Synthetic write failed');return $stmt->affected_rows;}
        finally{@$stmt->close();}
    }
    private function enforceLeaseReserve(string $name,string $value):void
    {
        // The port's own metadata queries happen after the domain pre-DML
        // clock check. Recheck immediately before state/lease DML here too.
        $bytes=$name===OwnedSessionStore::LOCK?$value:($this->locked[OwnedSessionStore::LOCK]->value??'');
        $lease=@unserialize($bytes,['allowed_classes'=>false]);
        if(!is_array($lease)||!is_string($lease['owner']??null)||!is_int($lease['expires']??null)
            ||(new Lease($lease['owner'],$lease['expires']))->bytes()!==$bytes)throw new \RuntimeException('Synthetic lease evidence refused');
        $now=$this->dbNow();$this->assertPhysical();
        if($lease['expires']-$now<=2||$lease['expires']-$now>240)throw new \RuntimeException('Synthetic lease reserve refused');
        $this->commitExpiry=$lease['expires'];
    }
    public function insertExact(string $name,string $value,string $autoload):int
    {
        $this->requireLocked($name,null);$this->enforceLeaseReserve($name,$value);
        return $this->change('INSERT INTO wp_options(option_name,option_value,autoload) VALUES (?,?,?)','sss',$name,$value,$autoload);
    }
    public function updateExact(LockedOption $old,string $value,string $autoload):int
    {
        $this->requireLocked($old->name,$old);
        if($old->value===$value&&$old->autoload===$autoload)throw new \RuntimeException('Synthetic no-op update refused');
        $this->enforceLeaseReserve($old->name,$value);
        return $this->change('UPDATE wp_options SET option_value=?,autoload=? WHERE option_name=? AND BINARY option_name=BINARY ? AND BINARY option_value=BINARY ? AND BINARY autoload=BINARY ?','ssssss',$value,$autoload,$old->name,$old->name,$old->value,$old->autoload);
    }
    public function deleteExact(LockedOption $old,?int $expireAt=null):int
    {
        $this->requireLocked($old->name,$old);
        $sql='DELETE FROM wp_options WHERE option_name=? AND BINARY option_name=BINARY ? AND BINARY option_value=BINARY ? AND BINARY autoload=BINARY ?';
        if($expireAt!==null){
            $lease=@unserialize($old->value,['allowed_classes'=>false]);
            if($old->name!==OwnedSessionStore::LOCK||!is_array($lease)||($lease['expires']??null)!==$expireAt)throw new \RuntimeException('Synthetic expiry evidence refused');
            return $this->change($sql.' AND UNIX_TIMESTAMP()>=?','ssssi',$old->name,$old->name,$old->value,$old->autoload,$expireAt);
        }
        return $this->change($sql,'ssss',$old->name,$old->name,$old->value,$old->autoload);
    }
    public function commit():void
    {
        $this->inspect();if(!$this->active())throw new \RuntimeException('Synthetic commit refused');
        if($this->commitExpiry!==null&&$this->commitExpiry-$this->dbNow()<=2)throw new \RuntimeException('Synthetic precommit reserve refused');
        $this->assertPhysical();
        if(!@$this->db->commit())throw new \RuntimeException('Synthetic commit refused');
        $this->tx=false;$this->locked=[];$this->commitExpiry=null;if($this->active())throw new \RuntimeException('Synthetic commit state unknown');
    }
    public function rollback():void
    {
        $this->inspect();if(!$this->active()||!@$this->db->rollback())throw new \RuntimeException('Synthetic rollback refused');
        $this->tx=false;$this->locked=[];$this->commitExpiry=null;if($this->active())throw new \RuntimeException('Synthetic rollback state unknown');
    }
}
