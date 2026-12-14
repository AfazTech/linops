<?php
declare(strict_types=1);
namespace AfazTech\LinOps\FileSystem;

/** One bounded GNU find request for privileged metadata; does not download file contents. */
final class RemoteDirectoryListing
{
    /** @param \Closure(string,int):string $remote */
    public static function index(\Closure $remote,string $base,array $exclude=[],bool $probe=false):array
    {
        $base=DirectoryListing::path($base);$excluded=[];
        foreach($exclude as $path){$path=DirectoryListing::path($path);if($path!==$base&&str_starts_with($path,rtrim($base,'/').'/'))$excluded[$path]=true;}
            // A single bounded, read-only GNU find invocation on the selected server.
            // NUL-separated records preserve whitespace; a final marker detects truncation.
            $quoted=escapeshellarg($base);
            $depth=$probe?1:13;
            // GNU find -path uses glob patterns; escape literal metacharacters.
            $patterns=array_map(static fn(string $p):string=>'-path '.escapeshellarg(strtr($p,['*'=>'\*','?'=>'\?','['=>'\[',']'=>'\]'])),array_keys($excluded));
            $prune=$patterns?' \( '.implode(' -o ',$patterns).' \) -prune -o ':' ';
            $script='dir='.$quoted.'; test -d "$dir" && test "$(realpath -e -- "$dir")" = "$dir" || exit 41; '
                .'LC_ALL=C find -P "$dir" -mindepth 1 -maxdepth '.$depth
                .$prune.'\( -type d -o -type f \) -printf '.escapeshellarg('%y\0%p\0%s\0%T@\0')
                .' | head -c 8388500 || exit 42; printf LINOPS_END';
            $raw=$remote('bash -o pipefail -c '.escapeshellarg($script),$probe?20:300);
            if(!is_string($raw)||strlen($raw)>=8388510||!str_ends_with($raw,'LINOPS_END'))throw new \RuntimeException('Remote local listing incomplete');
            $payload=substr($raw,0,-10);
            if($payload!==''&&!str_ends_with($payload,"\0"))throw new \RuntimeException('Remote local listing incomplete');
            $parts=$payload===''?[]:explode("\0",substr($payload,0,-1));
            if(count($parts)%4!==0||count($parts)/4>50000)throw new \RuntimeException('Remote local listing incomplete or exceeds scan limit');
            $index=[];$prefix=rtrim($base,'/').'/';
            for($i=0;$i<count($parts);$i+=4){
                [$type,$path,$size,$mtime]=array_slice($parts,$i,4);
                if(!in_array($type,['d','f'],true)||!str_starts_with($path,$prefix)||$path===$prefix||DirectoryListing::path($path)!==$path)throw new \RuntimeException('Invalid remote directory entry');
                $relative=substr($path,strlen($prefix));$level=substr_count($relative,'/')+1;
                if($level>$depth||(!$probe&&$type==='d'&&$level>=13))throw new \RuntimeException('Scan limit exceeded');
                $parent=dirname($path);$name=basename($path);
                $index[$parent][]=['name'=>$name,'dir'=>$type==='d','size'=>$size,'mtime'=>preg_match('/^\d+(?:\.\d+)?$/D',$mtime)?explode('.',$mtime,2)[0]:null];
            }
            return $index;
    }
}
