<?php
declare(strict_types=1);
namespace AfazTech\LinOps\ControlPanel;

final class HostingValidation
{
    public static function bytes(mixed $v): ?int
    {
        if(!is_int($v)&&!is_string($v))return null;
        $n=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        return $n===false?null:$n;
    }
    public static function user(mixed $v): bool {return is_string($v)&&preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,63}\z/D',$v)===1;}
    public static function directAdminRoles(string $raw):array
    {
        $roles=[];
        foreach(explode("\n",$raw) as $line){
            $parts=explode("\t",rtrim($line,"\r"));
            if(count($parts)!==2||!self::user($parts[0])||!in_array($parts[1],['user','reseller','admin'],true)||isset($roles[$parts[0]]))throw new \RuntimeException('DirectAdmin account inventory malformed');
            $roles[$parts[0]]=$parts[1];
            if(count($roles)>10000)throw new \RuntimeException('Account inventory limit exceeded');
        }
        return $roles;
    }
    public static function databaseSizeRows(string $raw):array
    {
        $rows=[];
        foreach($raw===''?[]:explode("\n",$raw) as $line){
            $parts=explode("\t",rtrim($line,"\r"));
            if(count($parts)!==2||!ctype_xdigit($parts[0])||strlen($parts[0])%2!==0)throw new \RuntimeException('Invalid SQL size data');
            $name=hex2bin($parts[0]);$size=self::bytes($parts[1]);
            if($name===false||$size===null||isset($rows[$name]))throw new \RuntimeException('Invalid SQL size data');
            $rows[$name]=$size;
            if(count($rows)>100000)throw new \RuntimeException('Database inventory limit exceeded');
        }
        return $rows;
    }
    public static function directAdminDatabases(array $sizes,array $users,string $user):array
    {
        $list=[];
        foreach($sizes as $name=>$size){
            if(!str_starts_with((string)$name,$user.'_'))continue;
            $owner=$user;
            foreach($users as $candidate)if(strlen($candidate)>strlen($owner)&&str_starts_with((string)$name,$candidate.'_'))$owner=$candidate;
            if($owner===$user)$list[]=['database'=>(string)$name,'sizeBytes'=>$size];
        }
        return $list;
    }
}
