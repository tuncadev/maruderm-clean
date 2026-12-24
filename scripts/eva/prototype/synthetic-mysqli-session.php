<?php
declare(strict_types=1);
namespace Maruderm\Eva\Prototype;
require_once __DIR__.'/owned-session-store.php';

/** Test-only: explicit private socket, synthetic schema, random run marker. Never load from WP. */
final class SyntheticMysqliSession implements LeaseWriter
{
    private \mysqli $db;
    public function __construct(string $socket, private readonly string $marker, private readonly bool $write, int $lockWaitSeconds=3)
    {
        $root=realpath(__DIR__.'/runtime');$dir=realpath(dirname($socket));
        if(PHP_SAPI!=='cli'||getenv('EVA_SYNTHETIC_ONLY')!=='1'||$root===false||$dir===false
            ||!str_starts_with($dir,$root.DIRECTORY_SEPARATOR)||strlen($socket)>107||basename($socket)!=='mysqld.sock'
            ||is_link($socket)||@filetype($socket)!=='socket'||!preg_match('/^[a-f0-9]{32}$/D',$marker)||$lockWaitSeconds<1||$lockWaitSeconds>10) {
            throw new \RuntimeException('Synthetic socket refused');
        }
        try {
            $db=mysqli_init();
            if(!$db||!$db->options(MYSQLI_OPT_CONNECT_TIMEOUT,3)||!$db->real_connect('localhost','root','','eva_synthetic',0,$socket,0)
                ||!$db->set_charset('utf8mb4')||!$db->autocommit(true)) {throw new \RuntimeException('Synthetic setup refused');}
            $this->db=$db;
            if($this->scalar('SELECT marker FROM synthetic_marker')!==$marker)throw new \RuntimeException('Synthetic marker mismatch');
            if(!$db->query('SET SESSION innodb_lock_wait_timeout='.$lockWaitSeconds))throw new \RuntimeException('Synthetic timeout setup failed');
        } catch(\Throwable $e){throw new \RuntimeException('Synthetic session setup refused');}
    }
    public function inspect():SessionEvidence
    {
        $rows=$this->db->query('SELECT @@server_uuid AS server,DATABASE() AS schema_name,CONNECTION_ID() AS session_name,@@session.autocommit AS auto_mode');
        if(!$rows instanceof \mysqli_result||!is_array($r=$rows->fetch_assoc())||$r['schema_name']!=='eva_synthetic'
            ||$this->scalar('SELECT marker FROM synthetic_marker')!==$this->marker
            ||(string)$this->db->thread_id!==(string)$r['session_name'])throw new \RuntimeException('Synthetic identity invalid');
        return new SessionEvidence((string)$r['server'],(string)$r['schema_name'],(string)$r['session_name'],true,true,(string)$r['auto_mode']==='1',true);
    }
    private function scalar(string $sql,string $types='',mixed ...$values):?string
    {
        $stmt=$this->db->prepare($sql);if(!$stmt)throw new \RuntimeException('Synthetic prepare failed');
        try {
            if(($types!==''&&!$stmt->bind_param($types,...$values))||!$stmt->execute())throw new \RuntimeException('Synthetic query failed');
            $result=$stmt->get_result();if(!$result instanceof \mysqli_result)throw new \RuntimeException('Synthetic result invalid');
            $row=$result->fetch_row();return $row===null?null:(string)$row[0];
        }finally{$stmt->close();}
    }
    private function change(string $sql,string $types,mixed ...$values):int
    {
        if(!$this->write)throw new \LogicException('Synthetic reader cannot write');
        $stmt=$this->db->prepare($sql);if(!$stmt)throw new \RuntimeException('Synthetic prepare failed');
        try{if(!$stmt->bind_param($types,...$values)||!$stmt->execute())throw new \RuntimeException('Synthetic write failed');return $stmt->affected_rows;}
        finally{$stmt->close();}
    }
    public function dbNow():int{return (int)$this->scalar('SELECT UNIX_TIMESTAMP()');}
    public function read(string $name):?string
    {
        if(!in_array($name,[OwnedSessionStore::LOCK,OwnedSessionStore::STATE,OwnedSessionStore::LINKS],true))throw new \InvalidArgumentException('Synthetic option refused');
        return $this->scalar('SELECT option_value FROM wp_options WHERE option_name=?','s',$name);
    }
    public function insertLease(string $value):bool
    {return $this->change("INSERT IGNORE INTO wp_options(option_name,option_value,autoload) VALUES (?,?,'off')",'ss',OwnedSessionStore::LOCK,$value)===1;}
    public function expireLease(string $value,int $expiry):int
    {return $this->change('DELETE FROM wp_options WHERE option_name=? AND BINARY option_value=BINARY ? AND UNIX_TIMESTAMP()>=?','ssi',OwnedSessionStore::LOCK,$value,$expiry);}
    public function releaseLease(string $value):int
    {return $this->change('DELETE FROM wp_options WHERE option_name=? AND BINARY option_value=BINARY ?','ss',OwnedSessionStore::LOCK,$value);}
    public function persist(string $name,string $value,string $lease,int $expiry):int
    {
        if(!in_array($name,[OwnedSessionStore::STATE,OwnedSessionStore::LINKS],true))throw new \InvalidArgumentException('Synthetic target refused');
        return $this->change("INSERT INTO wp_options(option_name,option_value,autoload)
            SELECT ?,?,'off' FROM wp_options AS eva_lease WHERE eva_lease.option_name=?
            AND BINARY eva_lease.option_value=BINARY ? AND UNIX_TIMESTAMP()<?
            FOR UPDATE ON DUPLICATE KEY UPDATE option_value=VALUES(option_value),autoload='off'",'ssssi',$name,$value,OwnedSessionStore::LOCK,$lease,$expiry);
    }
}
