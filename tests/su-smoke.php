<?php
declare(strict_types=1);
namespace phpseclib3\Net {
    class SSH2 {
        public const READ_SIMPLE=1;public string $command='';public array $writes=[];private array $chunks=[];public bool $disconnected=false;public bool $failWrite=false;public string $targetUser='root';
        public function enablePTY():void{} public function disablePTY():void{} public function setTimeout(float $timeout):void{}
        public function exec(string $command):bool{$this->command=$command;preg_match('/LINOPS_SU_[a-f0-9]+/',$command,$m);$marker=$m[0];$this->chunks=["Password: ","\r\n".$marker."_READY:".$this->targetUser."\r\n","\r\n".$marker."_RESULT:7\r\n".base64_encode("a\0b")."\r\n".base64_encode("oops")."\r\n".$marker."_END\r\n"];return true;}
        public function read(string $expect,int $mode):string|false{return array_shift($this->chunks)??false;}
        public function write(string $value):void{if($this->failWrite)throw new \RuntimeException('Sensitive transport details');$this->writes[]=$value;} public function isTimeout():bool{return false;}
        public function reset():void{}public function disconnect():void{$this->disconnected=true;}
    }
}
namespace {
    spl_autoload_register(static function($class){$prefix='AfazTech\\LinOps\\';if(str_starts_with($class,$prefix)){require dirname(__DIR__).'/src/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';}});
    $cfg=new \AfazTech\LinOps\ServerConfig(host:'test',username:'ops',password:'ssh-secret',suUser:'root',suPassword:'su-secret');
    $ssh=new \phpseclib3\Net\SSH2();
    $r=\AfazTech\LinOps\Transport\SuChannel::capture($ssh,$cfg,'false',5);
    if($r->exitCode!==7||$r->stdout!=="a\0b"||$r->stderr!=='oops'||$r->success||$ssh->writes!==["su-secret\n"]||str_contains($ssh->command,'su-secret'))throw new \RuntimeException('SU capture framing or secret isolation failed');
    if($cfg->__debugInfo()['suPassword']!=='***'||\AfazTech\LinOps\ServerConfig::fromArray($cfg->toArray())->suPassword!=='su-secret')throw new \RuntimeException('SU configuration mismatch');
    echo "PASS SU mocked PTY capture, binary stdout, stderr, status, and secret isolation\n";
    $ssh=new \phpseclib3\Net\SSH2();
    \AfazTech\LinOps\Transport\SuChannel::interactive($ssh,$cfg,5);
    if($ssh->writes!==["su-secret\n"]||str_contains($ssh->command,'su-secret'))throw new \RuntimeException('Interactive SU write failed');
    echo "PASS interactive SU with void write\n";
    $ssh=new \phpseclib3\Net\SSH2();$ssh->failWrite=true;
    try{\AfazTech\LinOps\Transport\SuChannel::interactive($ssh,$cfg,5);throw new \LogicException('Transport failure accepted');}
    catch(\RuntimeException $e){if($e->getMessage()!=='Unable to answer SU prompt.')throw $e;}
    echo "PASS real write exception remains a safe error\n";
    $ssh=new \phpseclib3\Net\SSH2();$ssh->targetUser='ops';
    try{\AfazTech\LinOps\Transport\SuChannel::interactive($ssh,$cfg,5);throw new \LogicException('Unexpected identity accepted');}
    catch(\RuntimeException $e){if($e->getMessage()!=='SU identity mismatch.')throw $e;}
    echo "PASS target identity still verified\n";
}
