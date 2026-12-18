<?php
declare(strict_types=1);
namespace AfazTech\LinOps\FileSystem;

/** Metadata-only listing. Never follows symlinks. */
final class DirectoryListing
{
    public static function path(string $path):string
    {
        if(!str_starts_with($path,'/')||strlen($path)>4096||preg_match('/[\x00-\x1f\x7f\\\\]/',$path))throw new \InvalidArgumentException('Invalid absolute path');
        $parts=array_values(array_filter(explode('/',$path),static fn($part)=>$part!==''));
        foreach($parts as $part)if($part==='.'||$part==='..')throw new \InvalidArgumentException('Path traversal not allowed');
        return '/'.implode('/',$parts);
    }
    public static function entries(array $raw,int $limit=50000):array
    {
        $rows=[];
        foreach($raw as $name=>$r){
            $name=(string)$name;
            if($name==='.'||$name==='..')continue;
            if($name===''||str_contains($name,'/')||preg_match('/[\x00-\x1f\x7f\\\\]/',$name))throw new \RuntimeException('Invalid directory entry');
            $type=match($r['type']??null){1=>'file',2=>'directory',3=>'symlink',default=>'other'};
            $rows[]=['name'=>$name,'type'=>$type,'size'=>isset($r['size'])&&is_numeric($r['size'])?(int)$r['size']:null,'mtime'=>isset($r['mtime'])&&is_numeric($r['mtime'])?(int)$r['mtime']:null,'mode'=>isset($r['mode'])?(int)$r['mode']:null];
            if(count($rows)>$limit)throw new \RuntimeException('Directory entry limit exceeded');
        }
        return $rows;
    }
    public static function sftp(\phpseclib3\Net\SFTP|SuSftpClient $sftp,string $path):array
    {
        $path=\AfazTech\LinOps\FileSystem\DirectoryListing::path($path);
        // Reject symlink components, including the requested directory itself.
        $current='';
        foreach(array_filter(explode('/',$path),'strlen') as $component){
            $current.='/'.$component;
            $stat=$sftp->lstat($current);
            if(!is_array($stat)||($stat['type']??null)!==2)throw new \RuntimeException('Directory unavailable or contains symlink');
        }
        $raw=$sftp->rawlist($path);
        if(!is_array($raw))throw new \RuntimeException('SFTP listing failed');
        return \AfazTech\LinOps\FileSystem\DirectoryListing::entries($raw);
    }
    public static function local(string $path):array
    {
        $path=self::path($path);
        if(realpath($path)!==$path||!is_dir($path))throw new \RuntimeException('Directory unavailable or contains symlink');
        $entries=[];
        foreach(new \FilesystemIterator($path,\FilesystemIterator::SKIP_DOTS) as $file){
            $entries[$file->getFilename()]=['type'=>$file->isLink()?3:($file->isDir()?2:($file->isFile()?1:0)),'size'=>$file->getSize(),'mtime'=>$file->getMTime()];
            if(count($entries)>50000)throw new \RuntimeException('Directory entry limit exceeded');
        }
        return self::entries($entries);
    }
    /** @param callable(string):array $list @return list<array> */
    public static function walk(callable $list,string $path,array $exclude=[],int $maxDepth=12,int $maxEntries=50000,float $timeout=300):array
    {
        if($maxDepth<0||$maxEntries<1||$timeout<=0)throw new \InvalidArgumentException('Invalid listing limits');
        $path=self::path($path);$skip=array_fill_keys(array_map([self::class,'path'],$exclude),true);
        $pending=[[$path,0]];$rows=[];$count=0;$deadline=microtime(true)+$timeout;
        while($pending){
            [$dir,$depth]=array_pop($pending);
            if(microtime(true)>$deadline)throw new \RuntimeException('Directory listing timeout');
            foreach($list($dir) as $entry){
                if(++$count>$maxEntries||microtime(true)>$deadline)throw new \RuntimeException('Directory listing limit exceeded');
                $full=self::path(rtrim($dir,'/').'/'.$entry['name']);
                if(isset($skip[$full])||$entry['type']==='symlink')continue;
                if($entry['type']==='other')throw new \RuntimeException('Unsupported directory entry type');
                $rows[]=$entry+['path'=>$full];
                if($entry['type']==='directory'){
                    if($depth>=$maxDepth)throw new \RuntimeException('Directory depth limit exceeded');
                    $pending[]=[$full,$depth+1];
                }
            }
        }
        return $rows;
    }
}
