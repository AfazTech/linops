<?php
declare(strict_types=1);
namespace AfazTech\LinOps\Transport;

use AfazTech\LinOps\ServerConfig;
use AfazTech\LinOps\Result\CommandResult;
use phpseclib3\Net\SSH2;

/** SU over an authenticated PTY. Password is written only to the PAM prompt, never placed in a command. */
final class SuChannel
{
    private const MAX_OUTPUT=33554432;

    private static function start(SSH2 $ssh,ServerConfig $config,string $script,string $marker,float $deadline,string $prepare=''):string
    {
        if($config->suUser===null)throw new \LogicException('SU not configured.');
        $ready='printf "\\n%s:%s\\n" '.escapeshellarg($marker.'_READY').' "$(id -un)"';
        $command='LC_ALL=C su --login --shell /bin/sh --command '.escapeshellarg($prepare.$ready.'; '.$script).' -- '.escapeshellarg($config->suUser);
        $ssh->enablePTY();
        $ssh->setTimeout(max(0.1,min(10,$deadline-microtime(true))));
        if($ssh->exec($command)===false)throw new \RuntimeException('Unable to open SU PTY.');
        $buffer='';$sent=false;
        while(microtime(true)<$deadline){
            $chunk=self::read($ssh,$deadline);
            if($chunk===null)break;
            $buffer.=$chunk;
            $plain=str_replace("\r",'',$buffer);
            if(preg_match('/(?:^|\n)'.preg_quote($marker.'_READY:','/').'([a-zA-Z0-9_.-]+)\n/',$plain,$m,PREG_OFFSET_CAPTURE)){
                if($m[1][0]!==$config->suUser)throw new \RuntimeException('SU identity mismatch.');
                // Preserve bytes after the marker (including terminal CRs).
                $end=strpos($buffer,$marker.'_READY:');
                $end=$end===false?false:strpos($buffer,"\n",$end);
                if($end===false||$end>65536)throw new \RuntimeException('Invalid SU ready marker.');
                return substr($buffer,$end+1);
            }
            if(strlen($buffer)>65536)throw new \RuntimeException('SU startup output exceeded limit.');
            $tail=substr($plain,-512);
            if(!$sent&&preg_match('/(?:^|[\n ])password:\s*(?:\*{3,}[^\n]*)?$/i',$tail)){
                if($config->suPassword===null)throw new \RuntimeException('SU requires a password.');
                $sent=true;
                // phpseclib SSH2::write() returns void; failure is reported by an exception.
                try{$ssh->write($config->suPassword."\n");}
                catch(\Throwable){throw new \RuntimeException('Unable to answer SU prompt.');}
                // Never retain an authentication transcript after sending the secret.
                $buffer='';
            }
        }
        throw new \RuntimeException('SU authentication or identity verification failed.');
    }

    private static function read(SSH2 $ssh,float $deadline):?string
    {
        $ssh->setTimeout(max(0.05,min(0.5,$deadline-microtime(true))));
        $chunk=$ssh->read('',SSH2::READ_SIMPLE);
        if($chunk===false)return $ssh->isTimeout()?'':null;
        return is_string($chunk)?$chunk:'';
    }

    public static function capture(SSH2 $ssh,ServerConfig $config,string $command,float $timeout):CommandResult
    {
        $start=microtime(true);$deadline=$start+$timeout;$marker='LINOPS_SU_'.bin2hex(random_bytes(16));
        // PTY combines stdout/stderr and transforms line endings. Frame the original bytes instead.
        // Private temporary files never contain the SU password.
        $script='umask 077; d=$(mktemp -d) || exit 125; trap '.escapeshellarg('rm -rf -- "$d"').' EXIT HUP INT TERM; '
            .'/bin/sh -c '.escapeshellarg($command).' </dev/null >"$d/out" 2>"$d/err"; rc=$?; '
            .'printf "\\n%s:%s\\n" '.escapeshellarg($marker.'_RESULT').' "$rc"; '
            .'base64 -w0 -- "$d/out" && printf "\\n" && base64 -w0 -- "$d/err" && rm -rf -- "$d" && printf "\\n%s\\n" '.escapeshellarg($marker.'_END');
        $failed=false;
        try{
            $buffer=self::start($ssh,$config,$script,$marker,$deadline);
            while(microtime(true)<$deadline){
                if(strlen($buffer)>self::MAX_OUTPUT)throw new \RuntimeException('SU output limit exceeded.');
                $plain=str_replace("\r",'',$buffer);
                $end=strpos($plain,"\n".$marker."_END\n");
                if($end!==false){
                    $begin=strpos($plain,$marker.'_RESULT:');
                    if($begin===false||$begin>$end)throw new \RuntimeException('Invalid SU result framing.');
                    $rows=explode("\n",substr($plain,$begin,$end-$begin));
                    if(count($rows)!==3||!preg_match('/\A'.preg_quote($marker.'_RESULT:','/').'(\d{1,3})\z/D',$rows[0],$m))throw new \RuntimeException('Invalid SU exit status.');
                    $out=base64_decode($rows[1],true);$err=base64_decode($rows[2],true);$code=(int)$m[1];
                    if($out===false||$err===false||$code>255)throw new \RuntimeException('Invalid SU output.');
                    return new CommandResult(command:$command,success:$code===0,stdout:$out,stderr:$err,exitCode:$code,duration:microtime(true)-$start);
                }
                $chunk=self::read($ssh,$deadline);
                if($chunk===null)break;
                $buffer.=$chunk;
            }
            throw new \RuntimeException('SU command timed out or returned incomplete output.');
        }catch(\Throwable $e){
            $failed=true;
            throw new \RuntimeException('SU command failed or its execution status is unknown.');
        }finally{
            // Never reuse an ambiguous interactive channel after an auth/command failure.
            try{if($failed)$ssh->disconnect();else $ssh->reset();}catch(\Throwable){$ssh->disconnect();}
            $ssh->disablePTY();
            $ssh->setTimeout($config->commandTimeout);
        }
    }

    /** Authenticate once, then switch the PTY to a binary-transparent SFTP stream. */
    public static function sftp(SSH2 $ssh,ServerConfig $config):string
    {
        $marker='LINOPS_SU_'.bin2hex(random_bytes(16));
        // No user-controlled shell commands or filenames. Silence server stderr on the
        // PTY: protocol stdout must contain SFTP packets only.
        $prepare='sftp=; for p in /usr/lib/openssh/sftp-server /usr/libexec/openssh/sftp-server /usr/lib/ssh/sftp-server /usr/lib/sftp-server /usr/local/libexec/sftp-server; do if test -x "$p"; then sftp="$p"; break; fi; done; test -n "$sftp" || exit 127; stty raw -echo || exit 126; ';
        try{
            return self::start($ssh,$config,'exec "$sftp" 2>/dev/null',$marker,microtime(true)+$config->commandTimeout,$prepare);
        }catch(\Throwable){
            $ssh->disconnect();
            throw new \RuntimeException('SU SFTP authentication, identity or server initialization failed.');
        }
    }

    /** Opens the target login shell; no unverified input is sent to the original user. */
    public static function interactive(SSH2 $ssh,ServerConfig $config,float $timeout=30):string
    {
        $marker='LINOPS_SU_'.bin2hex(random_bytes(16));
        $script='login_shell=$(getent passwd "$(id -un)" | cut -d: -f7); case "$login_shell" in /*) exec "$login_shell" -l;; *) exit 126;; esac';
        return self::start($ssh,$config,$script,$marker,microtime(true)+$timeout);
    }
}
