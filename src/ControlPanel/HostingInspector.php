<?php
declare(strict_types=1);
namespace AfazTech\LinOps\ControlPanel;

/** Read-only hosting metadata. The executor must return complete successful stdout. */
final class HostingInspector
{
    public function __construct(private readonly \Closure $executor){}
    private function ssh(string $command,int $timeout=120):string
    {
        $out=($this->executor)($command,$timeout);
        if(!is_string($out)||strlen($out)>8388608)throw new \RuntimeException('Hosting inventory output unavailable or too large');
        return trim($out);
    }
    public function cpanelDatabaseInventory(string $user,int $kind):?array
    {
        if(!HostingValidation::user($user)||!in_array($kind,[4,128],true))return null;
        try{
            $command=$kind===4?'list_databases':'list_users';
            return $this->parseCpanelInventory($this->ssh('/usr/local/cpanel/bin/uapi --output=json --user='.escapeshellarg($user).' Mysql '.$command),$kind);
        }catch(\Throwable){return null;}
    }
    /** One remote shell request for up to ten accounts and the requested
     * cPanel UAPI inventories. Null means unverified, [] means verified empty.
     * Each UAPI call remains independently validated; no SQL prefix guesses.
     * @return array<string,array<int,?array>>
     */
    public function cpanelDatabaseInventories(array $users,array $kinds=[4,128]):array
    {
        if(count($users)>10||count($kinds)>2||!array_is_list($users)||!array_is_list($kinds)||count(array_unique($users,SORT_REGULAR))!==count($users)||count(array_unique($kinds,SORT_REGULAR))!==count($kinds))throw new \InvalidArgumentException('Invalid inventory batch.');
        $out=[];$requests=[];
        foreach($kinds as $kind)if(!in_array($kind,[4,128],true))throw new \InvalidArgumentException('Invalid inventory kind.');
        foreach($users as $user){
            if(!HostingValidation::user($user))throw new \InvalidArgumentException('Invalid account.');
            foreach($kinds as $kind){
                $out[$user][$kind]=null;
                $requests[]=escapeshellarg($user).' '.escapeshellarg((string)$kind).' '.escapeshellarg($kind===4?'list_databases':'list_users');
            }
        }
        if($requests===[])return $out;
        $script=<<<'SH'
set -eu
emit() {
    if data=$(/usr/local/cpanel/bin/uapi --output=json --user="$1" Mysql "$3"); then
        encoded=$(printf '%s' "$data" | base64 -w0)
        printf '%s\t%s\t%s\n' "$1" "$2" "$encoded"
    else
        printf '%s\t%s\t-\n' "$1" "$2"
    fi
}
SH;
        foreach($requests as $request)$script.="\nemit ".$request;
        $script.="\nprintf 'LINOPS_INVENTORY_END_V1\\n'";
        try{
            $raw=$this->ssh('bash -c '.escapeshellarg($script),min(1200,count($requests)*120));
            $lines=explode("\n",$raw);
            if(array_pop($lines)!=='LINOPS_INVENTORY_END_V1'||count($lines)!==count($requests))return $out;
            $parsed=$out;$seen=[];
            foreach($lines as $line){
                $parts=explode("\t",$line,3);
                if(count($parts)!==3)return $out;
                [$user,$kind,$encoded]=$parts;
                if(!in_array($kind,['4','128'],true)||!isset($out[$user])||!array_key_exists((int)$kind,$out[$user])||isset($seen[$user][$kind]))return $out;
                $seen[$user][$kind]=true;
                if($encoded==='-')continue;
                $raw=base64_decode($encoded,true);
                if($raw===false)continue;
                try{$parsed[$user][(int)$kind]=$this->parseCpanelInventory($raw,(int)$kind);}catch(\Throwable){/* only this inventory is unknown */}
            }
            return $parsed;
        }catch(\Throwable){return $out;}
    }

    private function parseCpanelInventory(string $raw,int $kind):?array
    {
        $field=$kind===4?'database':'user';
        $data=$this->json($raw);$rows=$data['result']['data']??null;
        if((int)($data['result']['status']??0)!==1||!is_array($rows)||!array_is_list($rows)||count($rows)>10000)return null;
        $out=[];
        foreach($rows as $row){
            $name=$row[$field]??null;
            if(!is_string($name)||$name===''||strlen($name)>180||array_key_exists($name,$out))return null;
            $out[$name]=$kind===4?HostingValidation::bytes($row['disk_usage']??null):null;
        }
        return $out;
    }

    private function json(string $raw):array
    {
        $data=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if(!is_array($data))throw new \RuntimeException('Invalid panel data');
        return $data;
    }
    private function daRoles():array
    {
        // Only emit usernames and role fields; never return entire configuration files.
        $script='set -eu; cd /usr/local/directadmin/data/users; for f in */user.conf; do [ -f "$f" ] || exit 1; u=$(dirname -- "$f"); r=$(grep "^usertype=" "$f"); r=$(printf "%s" "$r" | cut -d= -f2-); printf "%s\t%s\n" "$u" "$r"; done';
        return HostingValidation::directAdminRoles($this->ssh('bash -c '.escapeshellarg($script)));
    }
    private array $daSizes=[];
    private function daDatabases(array $inventory,string $user):array
    {
        // DirectAdmin's existing MySQL configuration stays on the server.
        $prefix='/usr/local/directadmin/conf/my.cnf';
        $userConf='/usr/local/directadmin/data/users/'.$user.'/user.conf';
        $custom=$this->ssh('test -r '.escapeshellarg($userConf).' && { if grep -q "^mysqlconf=." '.escapeshellarg($userConf).'; then echo custom; else echo default; fi; }');
        if(!in_array($custom,['custom','default'],true))throw new \RuntimeException('Unknown MySQL configuration');
        $config=$custom==='custom'?$prefix.'.'.$user:$prefix;
        $cache=$config;
        if(!array_key_exists($cache,$this->daSizes)){
            $query='SELECT HEX(s.SCHEMA_NAME), COALESCE(SUM(COALESCE(t.DATA_LENGTH,0)+COALESCE(t.INDEX_LENGTH,0)),0) FROM information_schema.SCHEMATA s LEFT JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=s.SCHEMA_NAME GROUP BY s.SCHEMA_NAME';
            $raw=$this->ssh('test -r '.escapeshellarg($config).' && mysql --defaults-extra-file='.escapeshellarg($config).' --batch --skip-column-names --raw -e '.escapeshellarg($query),120);
            $this->daSizes[$cache]=HostingValidation::databaseSizeRows($raw);
        }
        return HostingValidation::directAdminDatabases($this->daSizes[$cache],$inventory['users'],$user);
    }
    public function discoverAccounts(string $kind):array
    {
        $roles=[];
        if($kind==='cpanel'){
            $data=$this->json($this->ssh('/usr/local/cpanel/bin/whmapi1 --output=json listaccts'));
            if((int)($data['metadata']['result']??0)!==1||!is_array($data['data']['acct']??null))throw new \RuntimeException('WHM account inventory incomplete');
            $users=array_column($data['data']['acct'],'user');
            if(count($users)!==count($data['data']['acct']))throw new \RuntimeException('WHM account inventory malformed');
        }elseif($kind==='directadmin'){
            $roles=$this->daRoles();$users=array_keys($roles);
        }else throw new \RuntimeException('Unsupported or ambiguous panel');
        if(count($users)>10000||count(array_filter($users,[HostingValidation::class,'user']))!==count($users))throw new \RuntimeException('Account inventory limit or malformed username');
        return ['kind'=>$kind,'users'=>array_values(array_unique($users)),'roles'=>$roles];
    }
    private array $sqlSizes=[];
    private function localDatabaseSizes():array
    {
        if(array_key_exists('local',$this->sqlSizes))return $this->sqlSizes['local'];
        $this->sqlSizes['local']=[];
        try{
            $query='SELECT HEX(s.SCHEMA_NAME), COALESCE(SUM(COALESCE(t.DATA_LENGTH,0)+COALESCE(t.INDEX_LENGTH,0)),0) FROM information_schema.SCHEMATA s LEFT JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=s.SCHEMA_NAME GROUP BY s.SCHEMA_NAME';
            $raw=$this->ssh('mysql --protocol=socket --batch --skip-column-names --raw -e '.escapeshellarg($query),120);
            $rows=[];foreach(explode("\n",$raw) as $line){
                $parts=explode("\t",$line);if(count($parts)!==2||!ctype_xdigit($parts[0])||strlen($parts[0])%2!==0)throw new \RuntimeException('Invalid SQL size data');
                $name=hex2bin($parts[0]);$size=HostingValidation::bytes($parts[1]);if($name===false||$size===null)throw new \RuntimeException('Invalid SQL size data');$rows[$name]=$size;
            }$this->sqlSizes['local']=$rows;
        }catch(\Throwable){/* Fail closed: leave sizes unknown. */}
        return $this->sqlSizes['local'];
    }
    public function homeDirectoryUsage(string $user):array
    {
        if(!HostingValidation::user($user))throw new \InvalidArgumentException('Invalid account');
        $home=null;$homeBytes=null;$errors=[];
        try{
            $row=explode(':',$this->ssh('getent passwd -- '.escapeshellarg($user)),7);
            if(count($row)!==7||$row[0]!==$user||!str_starts_with($row[5],'/')||$row[5]==='/'||preg_match('/[\x00-\x1f]/',$row[5]))throw new \RuntimeException('Invalid home');
            $home=$row[5];
            // -s/-b: apparent bytes; no dereferencing symlinks or counting mail twice.
            $real=$this->ssh('readlink -f -- '.escapeshellarg($home));
            if(!str_starts_with($real,'/')||$real==='/'||preg_match('/[\x00-\x1f]/',$real))throw new \RuntimeException('Invalid canonical home');
            $raw=$this->ssh('test -d '.escapeshellarg($real).' && LC_ALL=C du -sb -- '.escapeshellarg($real),300);
            $homeBytes=HostingValidation::bytes(explode("\t",$raw,2)[0]);if($homeBytes===null)throw new \RuntimeException('Invalid size');
        }catch(\Throwable){$errors[]='Home size unavailable';}
        return ['home_path'=>$home,'home_bytes'=>$homeBytes,'errors'=>$errors];
    }
    /** Opt-in equivalent of homeDirectoryUsage with one SSH execution.
     * Keep getent, canonical-path validation and apparent-byte du semantics.
     */
    public function homeDirectoryUsageBatched(string $user):array
    {
        if(!HostingValidation::user($user))throw new \InvalidArgumentException('Invalid account');
        $home=null;$homeBytes=null;$errors=[];
        $script=<<<'SH'
set -eu
export LC_ALL=C
entry=$(getent passwd -- "$1")
[[ "$entry" != *
    {
        if(!HostingValidation::user($user)||!in_array($inventory['kind']??null,['cpanel','directadmin'],true))throw new \InvalidArgumentException('Invalid account or panel');
        $dbBytes=null;$databases=[];$errors=[];
        try{
            if($inventory['kind']==='cpanel'){
                if($cpanelInventory!==null){
                    $list=[];
                    foreach($cpanelInventory as $name=>$size){
                        if((!is_string($name)&&!is_int($name))||(string)$name===''||($size!==null&&HostingValidation::bytes($size)===null))throw new \RuntimeException('Invalid cached database inventory');
                        $list[]=['database'=>(string)$name,'disk_usage'=>$size];
                    }
                }else{
                    $data=$this->json($this->ssh('/usr/local/cpanel/bin/uapi --output=json --user='.escapeshellarg($user).' Mysql list_databases'));
                    if((int)($data['result']['status']??0)!==1||!is_array($data['result']['data']??null))throw new \RuntimeException('UAPI failed');
                    $list=$data['result']['data'];
                }
                $field='disk_usage';
            }else{$list=$this->daDatabases($inventory,$user);$field='sizeBytes';}
            if(!array_is_list($list)||count($list)>10000)throw new \RuntimeException('Database inventory malformed');
            $sum=0;$known=true;$seen=[];
            foreach($list as $db){
                $name=$db['database']??null;
                if(!is_string($name)||$name===''||strlen($name)>255||isset($seen[$name]))throw new \RuntimeException('Database inventory malformed');
                $seen[$name]=true;$size=HostingValidation::bytes($db[$field]??null);
                $source=$inventory['kind']==='directadmin'?'local_mysql_estimate':$inventory['kind'];
                if($size===null&&$localSqlFallback){$size=$this->localDatabaseSizes()[$name]??null;if($size!==null)$source='local_mysql_estimate';}
                $databases[]=['name'=>$name,'size'=>$size,'source'=>$source];
                if($size===null||$sum>PHP_INT_MAX-$size)$known=false;else $sum+=$size;
            }
            if($known)$dbBytes=$sum;else $errors[]='Database size incomplete';
        }catch(\Throwable){$errors[]='Database inventory unavailable';$dbBytes=null;}
        return ['database_bytes'=>$dbBytes,'databases'=>$databases,'errors'=>$errors];
    }
    public function account(array $inventory,string $user,bool $localSqlFallback=false,?array $cpanelInventory=null,bool $batchHome=false):array
    {
        if(!HostingValidation::user($user))throw new \InvalidArgumentException('Invalid account');
        $home=null;$homeBytes=null;$dbBytes=null;$databases=[];$errors=[];
        $homeResult=$batchHome?$this->homeDirectoryUsageBatched($user):$this->homeDirectoryUsage($user);$home=$homeResult['home_path'];$homeBytes=$homeResult['home_bytes'];$errors=$homeResult['errors'];
        $dbResult=$this->discoverDatabases($inventory,$user,$localSqlFallback,$cpanelInventory);$dbBytes=$dbResult['database_bytes'];$databases=$dbResult['databases'];$errors=array_merge($errors,$dbResult['errors']);
        $total=$homeBytes!==null&&$dbBytes!==null&&$homeBytes<=PHP_INT_MAX-$dbBytes?$homeBytes+$dbBytes:null;
        return ['home_path'=>$home,'home_bytes'=>$homeBytes,'database_bytes'=>$dbBytes,'total_bytes'=>$total,'databases'=>$databases,'error'=>$errors?implode('; ',$errors):null];
    }
}
\n'* ]] || exit 1
IFS=: read -r name pass uid gid gecos home shell <<< "$entry"
[[ "$name" = "$1" && "$home" = /* && "$home" != / && ! "$home" =~ [[:cntrl:]] ]] || exit 1
bytes=-
if real=$(readlink -f -- "$home") && [[ "$real" = /* && "$real" != / && ! "$real" =~ [[:cntrl:]] && -d "$real" ]] && result=$(du -sb -- "$real"); then
    size=$(printf '%s' "$result" | cut -f1)
    if [[ "$size" =~ ^[0-9]+$ ]]; then bytes=$size; fi
fi
printf 'LINOPS_HOME_V1\t%s\t%s\n' "$home" "$bytes"
SH;
        try{
            $raw=$this->ssh('bash -c '.escapeshellarg($script).' bash '.escapeshellarg($user),300);
            $parts=explode("\t",$raw);
            if(count($parts)!==3||$parts[0]!=='LINOPS_HOME_V1'||!str_starts_with($parts[1],'/')||$parts[1]==='/'||preg_match('/[\x00-\x1f\x7f]/',$parts[1]))throw new \RuntimeException('Invalid home inventory');
            $home=$parts[1];$homeBytes=HostingValidation::bytes($parts[2]);
            if($homeBytes===null)throw new \RuntimeException('Invalid size');
        }catch(\Throwable){$errors[]='Home size unavailable';}
        return ['home_path'=>$home,'home_bytes'=>$homeBytes,'errors'=>$errors];
    }

    /** Pass a validated inventory from this audit only to avoid repeating UAPI. */
    public function discoverDatabases(array $inventory,string $user,bool $localSqlFallback=false,?array $cpanelInventory=null):array
    {
        if(!HostingValidation::user($user)||!in_array($inventory['kind']??null,['cpanel','directadmin'],true))throw new \InvalidArgumentException('Invalid account or panel');
        $dbBytes=null;$databases=[];$errors=[];
        try{
            if($inventory['kind']==='cpanel'){
                $data=$this->json($this->ssh('/usr/local/cpanel/bin/uapi --output=json --user='.escapeshellarg($user).' Mysql list_databases'));
                if((int)($data['result']['status']??0)!==1||!is_array($data['result']['data']??null))throw new \RuntimeException('UAPI failed');
                $list=$data['result']['data'];$field='disk_usage';
            }else{$list=$this->daDatabases($inventory,$user);$field='sizeBytes';}
            if(!array_is_list($list)||count($list)>10000)throw new \RuntimeException('Database inventory malformed');
            $sum=0;$known=true;$seen=[];
            foreach($list as $db){
                $name=$db['database']??null;
                if(!is_string($name)||$name===''||strlen($name)>255||isset($seen[$name]))throw new \RuntimeException('Database inventory malformed');
                $seen[$name]=true;$size=HostingValidation::bytes($db[$field]??null);
                $source=$inventory['kind']==='directadmin'?'local_mysql_estimate':$inventory['kind'];
                if($size===null&&$localSqlFallback){$size=$this->localDatabaseSizes()[$name]??null;if($size!==null)$source='local_mysql_estimate';}
                $databases[]=['name'=>$name,'size'=>$size,'source'=>$source];
                if($size===null||$sum>PHP_INT_MAX-$size)$known=false;else $sum+=$size;
            }
            if($known)$dbBytes=$sum;else $errors[]='Database size incomplete';
        }catch(\Throwable){$errors[]='Database inventory unavailable';$dbBytes=null;}
        return ['database_bytes'=>$dbBytes,'databases'=>$databases,'errors'=>$errors];
    }
    public function account(array $inventory,string $user,bool $localSqlFallback=false):array
    {
        if(!HostingValidation::user($user))throw new \InvalidArgumentException('Invalid account');
        $home=null;$homeBytes=null;$dbBytes=null;$databases=[];$errors=[];
        $homeResult=$this->homeDirectoryUsage($user);$home=$homeResult['home_path'];$homeBytes=$homeResult['home_bytes'];$errors=$homeResult['errors'];
        $dbResult=$this->discoverDatabases($inventory,$user,$localSqlFallback);$dbBytes=$dbResult['database_bytes'];$databases=$dbResult['databases'];$errors=array_merge($errors,$dbResult['errors']);
        $total=$homeBytes!==null&&$dbBytes!==null&&$homeBytes<=PHP_INT_MAX-$dbBytes?$homeBytes+$dbBytes:null;
        return ['home_path'=>$home,'home_bytes'=>$homeBytes,'database_bytes'=>$dbBytes,'total_bytes'=>$total,'databases'=>$databases,'error'=>$errors?implode('; ',$errors):null];
    }
}
