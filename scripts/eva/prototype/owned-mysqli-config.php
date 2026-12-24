<?php
declare(strict_types=1);
namespace Maruderm\Eva\Prototype;

/** Injected config only; no WP constants, env, defaults-file or credential reads. */
final readonly class MysqliEndpoint
{
    private function __construct(public string $host,public int $port,public ?string $socket){}
    public static function parse(#[\SensitiveParameter] string $value,int $defaultPort=3306):self
    {
        if($value!==trim($value)||$value===''||strlen($value)>255||preg_match('/[\x00-\x20\x7f]/',$value)||str_starts_with(strtolower($value),'p:'))throw new \InvalidArgumentException('Unsupported DB endpoint');
        if($defaultPort<1||$defaultPort>65535)throw new \InvalidArgumentException('Unsupported DB port');
        // Explicit local socket only; never rely on mysqli's implicit default socket.
        if(preg_match('~^localhost:(/[^:]+)$~D',$value,$m)){
            $socket=$m[1];if(strlen($socket)>107||str_contains($socket,'//')||preg_match('~/(?:\.|\.\.)(?:/|$)~',$socket))throw new \InvalidArgumentException('Unsupported DB socket');
            return new self('localhost',0,$socket);
        }
        if(preg_match('/^\[([^\]]+)\](?::([0-9]+))?$/D',$value,$m)){
            if(filter_var($m[1],FILTER_VALIDATE_IP,FILTER_FLAG_IPV6)===false||inet_ntop(inet_pton($m[1]))!==$m[1])throw new \InvalidArgumentException('Unsupported DB host');
            $host='['.$m[1].']';$port=self::port($m[2]??'', $defaultPort);
        }elseif(preg_match('/^([A-Za-z0-9.-]+)(?::([0-9]+))?$/D',$value,$m)){
            $host=strtolower($m[1]);$port=self::port($m[2]??'',$defaultPort);
            if($host==='localhost'||!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*$/D',$host))throw new \InvalidArgumentException('Unsupported DB host');
            // OS resolvers accept decimal/octal/hex IPv4 aliases; never treat
            // a numeric-looking token as DNS unless it is canonical IPv4.
            if(preg_match('/^(?:[0-9]+|0x[0-9a-f]+)(?:\.(?:[0-9]+|0x[0-9a-f]+))*$/D',$host)
                && (filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)===false||inet_ntop(inet_pton($host))!==$host))throw new \InvalidArgumentException('Unsupported DB numeric host');
        }else throw new \InvalidArgumentException('Unsupported DB endpoint');
        return new self($host,$port,null);
    }
    /** Before auth, forbid implicit or aliased socket path resolution. */
    public function canonicalSocketAvailable():bool
    {
        $path=$this->socket;
        return $path!==null&&realpath(dirname($path))===dirname($path)&&realpath($path)===$path
            &&@filetype($path)==='socket'&&!is_link($path);
    }
    private static function port(string $value,int $default):int
    {
        if($value==='')return $default;
        if(!preg_match('/^[1-9][0-9]{0,4}$/D',$value)||(int)$value>65535)throw new \InvalidArgumentException('Unsupported DB port');
        return (int)$value;
    }
}
final readonly class MysqliOwnedConfig
{
    public MysqliEndpoint $endpoint;
    public function __construct(
        #[\SensitiveParameter] string $wpHost,public string $schema,public string $optionsTable,
        public string $expectedPrimaryUuid,public string $charset,public string $collation,
        public ?string $tlsCaPath=null,public ?string $tlsCaSha256=null,
        int $clientFlags=0,public int $connectTimeout=5,public int $lockWait=5,
    ){
        $this->endpoint=MysqliEndpoint::parse($wpHost);
        // Reject all caller flags, including persistent/multi-statement, found rows,
        // compression, local files and SSL downgrade. Factory owns its exact TLS flag.
        if($clientFlags!==0||$connectTimeout<1||$connectTimeout>10||$lockWait<1||$lockWait>20)throw new \InvalidArgumentException('Unsupported DB client options');
        foreach([$schema,$optionsTable] as $id)if(!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$id))throw new \InvalidArgumentException('Unsupported DB identifier');
        if(!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D',$expectedPrimaryUuid))throw new \InvalidArgumentException('Unsupported DB identity');
        // Fail closed on ambiguous aliases/default collation or unsupported charsets.
        if(!in_array($charset,['utf8mb4','utf8mb3'],true)||!preg_match('/^'.preg_quote($charset,'/').'_[a-z0-9_]{1,50}$/D',$collation))throw new \InvalidArgumentException('Unsupported DB charset or collation');
        if($this->endpoint->socket===null){
            if(!is_string($tlsCaPath)||!str_starts_with($tlsCaPath,'/')||str_contains($tlsCaPath,"\0")
                ||!is_string($tlsCaSha256)||!preg_match('/^[a-f0-9]{64}$/D',$tlsCaSha256))throw new \InvalidArgumentException('TCP requires verified TLS CA');
        }elseif($tlsCaPath!==null||$tlsCaSha256!==null)throw new \InvalidArgumentException('Socket TLS config unsupported');
    }
}
final class MysqliOwnedCredentials
{
    public function __construct(#[\SensitiveParameter] private readonly string $username,#[\SensitiveParameter] private readonly string $password)
    {
        if($username===''||strlen($username)>128||str_contains($username,"\0")||$password===''||str_contains($password,"\0"))throw new \InvalidArgumentException('Invalid DB credentials');
    }
    public function use(callable $connect):mixed{return $connect($this->username,$this->password);}
    public function __debugInfo():array{return ['username'=>'[redacted]','password'=>'[redacted]'];}
    public function __serialize():array{throw new \LogicException('DB credentials cannot be serialized');}
    private function __clone(){}
}
