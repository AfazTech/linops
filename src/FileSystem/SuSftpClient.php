<?php
declare(strict_types=1);
namespace AfazTech\LinOps\FileSystem;

use AfazTech\LinOps\ServerConfig;
use AfazTech\LinOps\Transport\{SshConnector,SuChannel};
use phpseclib3\Net\{SSH2,SFTP};

/** SFTP v3 over a verified, raw SU PTY. No remote helper or new SSH login. */
final class SuSftpClient
{
    private string $buffer='';
    private int $id=0;
    private const CHUNK=65536;
    private const MAX_PACKET=1048576;

    private function __construct(private SSH2 $ssh,private float $timeout){}

    public static function open(#[\SensitiveParameter] ServerConfig $config):self
    {
        $client=new self(SshConnector::connect($config),$config->commandTimeout);
        try{
            $client->buffer=SuChannel::sftp($client->ssh,$config);
            $client->send(chr(1).pack('N',3));
            [$type,$payload]=$client->packet();
            if($type!==2||self::u32($payload)!==3)throw new \RuntimeException('Unsupported SFTP protocol.');
            return $client;
        }catch(\Throwable){$client->disconnect();throw new \RuntimeException('Unable to establish privileged SFTP session. Verify SU credentials and sftp-server availability.');}
    }

    public function disableStatCache():void{}
    public function isConnected():bool{return $this->ssh->isConnected();}
    public function disconnect():void{$this->ssh->disconnect();}
    public function pwd():string{return '/';}

    private static function str(string $s):string{return pack('N',strlen($s)).$s;}
    private static function take(string &$s,int $n):string
    {
        if($n<0||strlen($s)<$n)throw new \RuntimeException('Invalid SFTP packet.');
        $r=substr($s,0,$n);$s=substr($s,$n);return $r;
    }
    private static function u32(string &$s):int{return unpack('N',self::take($s,4))[1];}
    private static function u64(string &$s):int{return unpack('J',self::take($s,8))[1];}
    private static function string(string &$s):string{return self::take($s,self::u32($s));}

    private function send(string $s):void
    {
        $this->ssh->setTimeout($this->timeout);
        $this->ssh->write(pack('N',strlen($s)).$s);
    }
    private function read(int $n,float $deadline):string
    {
        while(strlen($this->buffer)<$n){
            if(microtime(true)>=$deadline)throw new \RuntimeException('SFTP response timed out.');
            $this->ssh->setTimeout(max(0.01,$deadline-microtime(true)));
            $data=$this->ssh->read('',SSH2::READ_NEXT);
            if(!is_string($data)||$data==='')throw new \RuntimeException('SFTP channel closed or timed out.');
            $this->buffer.=$data;
        }
        return self::take($this->buffer,$n);
    }
    private function packet():array
    {
        $deadline=microtime(true)+$this->timeout;
        $length=unpack('N',$this->read(4,$deadline))[1];
        if($length<1||$length>self::MAX_PACKET)throw new \RuntimeException('Invalid SFTP packet length.');
        $packet=$this->read($length,$deadline);
        return [ord($packet[0]),substr($packet,1)];
    }
    private function request(int $type,string $payload):array
    {
        try{
            $id=++$this->id;
            $this->send(chr($type).pack('N',$id).$payload);
            [$kind,$data]=$this->packet();
            if(self::u32($data)!==$id)throw new \RuntimeException('Unexpected SFTP response ID.');
            return [$kind,$data];
        }catch(\Throwable){$this->disconnect();throw new \RuntimeException('Privileged SFTP connection lost or returned an invalid packet.');}
    }
    private static function status(array $r,int $expected=0):bool
    {
        if($r[0]!==101)throw new \RuntimeException('Unexpected SFTP status packet.');
        return self::u32($r[1])===$expected;
    }
    private static function attrs(string &$data):array
    {
        $flags=self::u32($data);$a=[];
        if($flags&1)$a['size']=self::u64($data);
        if($flags&2){$a['uid']=self::u32($data);$a['gid']=self::u32($data);}
        if($flags&4){$mode=self::u32($data);$a['mode']=$mode;$a['type']=match($mode&0170000){0100000=>1,0040000=>2,0120000=>3,default=>0};}
        if($flags&8){$a['atime']=self::u32($data);$a['mtime']=self::u32($data);}
        if($flags&0x80000000){$n=self::u32($data);if($n>1024)throw new \RuntimeException('Invalid SFTP attributes.');while($n--){self::string($data);self::string($data);}}
        return $a;
    }
    public function lstat(string $path):array|false
    {
        $r=$this->request(7,self::str($path));
        if($r[0]===101)return false;
        if($r[0]!==105)throw new \RuntimeException('Unexpected SFTP attributes.');
        return self::attrs($r[1]);
    }
    private function handle(int $type,string $payload):string|false
    {
        $r=$this->request($type,$payload);
        if($r[0]===101)return false;
        if($r[0]!==102)throw new \RuntimeException('Unexpected SFTP handle.');
        return self::string($r[1]);
    }
    private function closeHandle(string $h):bool{return self::status($this->request(4,self::str($h)));}
    public function rawlist(string $path):array|false
    {
        $h=$this->handle(11,self::str($path));if($h===false)return false;$rows=[];
        try{
            while(true){
                $r=$this->request(12,self::str($h));
                if($r[0]===101)return self::status($r,1)?$rows:false;
                if($r[0]!==104)throw new \RuntimeException('Unexpected SFTP directory entries.');
                $n=self::u32($r[1]);if($n<1||$n>50000)throw new \RuntimeException('Invalid SFTP listing.');
                while($n--){$name=self::string($r[1]);self::string($r[1]);$rows[$name]=self::attrs($r[1]);if(count($rows)>50000)throw new \RuntimeException('Directory entry limit exceeded.');}
            }
        }finally{$this->closeHandle($h);}
    }
    public function get(string $path,mixed $local=false,int $offset=0,int $length=-1):string|bool
    {
        $h=$this->handle(3,self::str($path).pack('NN',1,0));if($h===false)return false;
        $out=null;$owned=false;$bytes='';
        try{
            if(is_string($local)){$out=@fopen($local,'wb');$owned=true;if(!$out)return false;}elseif(is_resource($local))$out=$local;
            while($length!==0){
                $n=$length<0?self::CHUNK:min(self::CHUNK,$length);
                $r=$this->request(5,self::str($h).pack('JN',$offset,$n));
                if($r[0]===101){if(!self::status($r,1))return false;break;}
                if($r[0]!==103)throw new \RuntimeException('Unexpected SFTP data.');
                $data=self::string($r[1]);$size=strlen($data);if($size<1||$size>$n)throw new \RuntimeException('Invalid SFTP data length.');
                if($out){if(fwrite($out,$data)!==$size)return false;}else $bytes.=$data;
                $offset+=$size;if($length>0)$length-=$size;
            }
            return $local===false?$bytes:true;
        }finally{if($owned&&is_resource($out))fclose($out);$this->closeHandle($h);}
    }
    public function put(string $path,string $data,int $mode=SFTP::SOURCE_STRING):bool
    {
        return $this->putFile($path,$data,$mode,true);
    }
    public function putFile(string $path,string $data,int $mode,bool $overwrite):bool
    {
        $input=$mode===SFTP::SOURCE_LOCAL_FILE?@fopen($data,'rb'):null;
        if($mode===SFTP::SOURCE_LOCAL_FILE&&!$input)return false;
        $h=false;$ok=false;
        try{
            // EXCL prevents overwriting an existing destination when creating a file.
            $h=$this->handle(3,self::str($path).pack('NN',$overwrite?18:42,0));if($h===false)return false;
            $offset=0;
            while(true){
                $chunk=$input?fread($input,self::CHUNK):substr($data,$offset,self::CHUNK);
                if($chunk===false)return false;if($chunk==='')break;
                if(!self::status($this->request(6,self::str($h).pack('J',$offset).self::str($chunk))))return false;
                $offset+=strlen($chunk);
            }
            $ok=true;
        }finally{if($input)fclose($input);if($h!==false)$ok=$this->closeHandle($h)&&$ok;}
        return $ok;
    }
    public function rename(string $from,string $to):bool{return self::status($this->request(18,self::str($from).self::str($to)));}
    public function mkdir(string $path):bool{return self::status($this->request(14,self::str($path).pack('N',0)));}
    public function delete(string $path,bool $recursive=false):bool{return !$recursive&&self::status($this->request(13,self::str($path)));}
    public function rmdir(string $path):bool{return self::status($this->request(15,self::str($path)));}
}
