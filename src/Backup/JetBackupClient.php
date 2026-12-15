<?php
declare(strict_types=1);
namespace AfazTech\LinOps\Backup;
use AfazTech\LinOps\ControlPanel\HostingValidation;

/** Read-only JetBackup 5 API; raw results may contain sensitive destination configuration. */
final class JetBackupClient
{
    private const FUNCTIONS=['listDestinations','listBackupJobs','listSchedules','listAccounts','listBackups','listBackupForTypeName'];
    private const PAGE=100;
    private const MAX_PAGES=100;
    public function __construct(private \Closure $ssh){}
    public static function flag(mixed $v):?bool {
        return match($v){true,1,'1'=>true,false,0,'0'=>false,default=>null};
    }
    private static function id(mixed $v):string {
        if(!is_string($v)||!preg_match('/\A[a-f0-9]{24}\z/D',$v))throw new \RuntimeException('Invalid JetBackup object ID');
        return $v;
    }
    private function call(string $function,array $params):array {
        if(!in_array($function,self::FUNCTIONS,true))throw new \LogicException('Read-only API functions only');
        $raw=($this->ssh)('jetbackup5api -F '.$function.' -D '.escapeshellarg(http_build_query($params,'','&',PHP_QUERY_RFC3986)).' -O json');
        $data=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if(!is_array($data)||self::flag($data['success']??null)!==true||!is_array($data['data']??null))throw new \RuntimeException('JetBackup API request failed');
        return $data['data'];
    }
    /** A truncated/unstable inventory is an error, never proof of absence. */
    public function pages(string $function,string $field,array $params=[],int $maxPages=self::MAX_PAGES):\Generator {
        $skip=0;$seen=[];$expected=null;
        for($page=0;$page<$maxPages;$page++){
            $data=$this->call($function,$params+['limit'=>self::PAGE,'skip'=>$skip]);
            $rows=$data[$field]??null;$total=HostingValidation::bytes($data['total']??null);
            if(!is_array($rows)||!array_is_list($rows)||$total===null||($expected!==null&&$expected!==$total)||count($rows)>self::PAGE||$skip+count($rows)>$total)throw new \RuntimeException('Incomplete JetBackup listing');
            $expected=$total;
            foreach($rows as $row){
                if(!is_array($row))throw new \RuntimeException('Malformed JetBackup row');
                $id=self::id($row['_id']??null);
                if(isset($seen[$id]))throw new \RuntimeException('Duplicate JetBackup record');
                $seen[$id]=true;yield $id=>$row;
            }
            $skip+=count($rows);if($skip===$total)return;
            if(!$rows)throw new \RuntimeException('Incomplete JetBackup pagination');
        }
        throw new \RuntimeException('JetBackup listing limit exceeded');
    }
}
