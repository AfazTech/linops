<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/ControlPanel/HostingValidation.php';
require dirname(__DIR__).'/src/Backup/JetBackupClient.php';
use AfazTech\LinOps\Backup\JetBackupClient;
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
$account=str_repeat('a',24);$dest1=str_repeat('b',24);$dest2=str_repeat('c',24);
$rows=[];for($i=0;$i<110;$i++)$rows[]=['_id'=>str_pad(dechex($i+1),24,'0',STR_PAD_LEFT),'account_id'=>$account,'destination'=>$i%2?$dest1:$dest2,'name'=>'fixture','backup_contains'=>511];
$calls=[];$broken=false;
$client=new JetBackupClient(function(string $cmd)use(&$calls,&$broken,$rows,$account):string{
    if(!preg_match("/^jetbackup5api -F ([A-Za-z]+) -D '([^']*)' -O json$/D",$cmd,$m))throw new RuntimeException('Unexpected command');
    parse_str($m[2],$p);$calls[]=[$m[1],$p];
    if($m[1]!=='listBackupForTypeName'||$p['account_id']!==$account||$p['name']!=='fixture'||$p['type']!=='1'||$p['contains']!=='511')throw new RuntimeException('Wrong named backup query');
    $offset=(int)$p['skip'];$slice=$broken&&$offset>0?[]:array_slice($rows,$offset,(int)$p['limit']);
    return json_encode(['success'=>1,'data'=>['total'=>count($rows),'backups'=>$slice]],JSON_THROW_ON_ERROR);
});
$params=['type'=>1,'contains'=>511,'account_id'=>$account,'name'=>'fixture'];
$result=iterator_to_array($client->pages('listBackupForTypeName','backups',$params));
check(count($result)===110&&array_count_values(array_column($result,'destination'))===[$dest2=>55,$dest1=>55],'named listing preserves both destinations');
check(count($calls)===2&&$calls[1][1]['skip']==='100','named listing paginates');
$broken=true;$failed=false;try{iterator_to_array($client->pages('listBackupForTypeName','backups',$params));}catch(RuntimeException){$failed=true;}
check($failed,'incomplete named listing rejected');
$failed=false;try{iterator_to_array($client->pages('deleteSnapshot','backups',$params));}catch(LogicException){$failed=true;}
check($failed,'mutating endpoint still rejected');
