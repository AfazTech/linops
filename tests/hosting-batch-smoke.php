<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/ControlPanel/HostingValidation.php';
require dirname(__DIR__).'/src/ControlPanel/HostingInspector.php';
use AfazTech\LinOps\ControlPanel\HostingInspector;
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
function record(string $user,int $kind,array $rows,int $status=1):string{
    return $user."\t".$kind."\t".base64_encode(json_encode(['result'=>['status'=>$status,'data'=>$rows]],JSON_THROW_ON_ERROR))."\n";
}
$calls=0;$mode='valid';$commands=[];
$inspector=new HostingInspector(static function(string $command,int $timeout)use(&$calls,&$mode,&$commands):string{
    $calls++;$commands[]=$command;
    if(str_contains($command,'LINOPS_HOME_V1')){
        return match($mode){'bad-home'=>"LINOPS_HOME_V1\t/\t1024",'bad-size'=>"LINOPS_HOME_V1\t/home/alice\t-",default=>"LINOPS_HOME_V1\t/home/alice\t1024"};
    }
    $data=record('alice',4,[['database'=>'alice_db','disk_usage'=>512]]).record('alice',128,[['user'=>'alice_user']]).record('bob',4,[])."bob\t128\t-\n";
    if($mode==='truncated')return $data;
    if($mode==='duplicate')return record('alice',4,[]).record('alice',4,[]).record('bob',4,[])."bob\t128\t-\nLINOPS_INVENTORY_END_V1";
    if($mode==='duplicate-users')return record('alice',4,[]).record('alice',128,[['user'=>'alice_user'],['user'=>'alice_user']]).record('bob',4,[])."bob\t128\t-\nLINOPS_INVENTORY_END_V1";
    if($mode==='malformed')return record('alice',4,[],0).record('alice',128,[['user'=>'alice_user']]).record('bob',4,[])."bob\t128\t-\nLINOPS_INVENTORY_END_V1";
    return $data.'LINOPS_INVENTORY_END_V1';
});
$r=$inspector->cpanelDatabaseInventories(['alice','bob']);
check($calls===1&&$r['alice'][4]===['alice_db'=>512]&&$r['alice'][128]===['alice_user'=>null],'two users and two inventories in one remote execution');
check($r['bob'][4]===[]&&$r['bob'][128]===null,'verified empty distinct from failed request');
$account=$inspector->account(['kind'=>'cpanel'],'alice',false,$r['alice'][4],true);
check($calls===2&&$account['total_bytes']===1536&&$account['databases'][0]['name']==='alice_db','one home request and reuse previous database inventory');
check($inspector->discoverDatabases(['kind'=>'cpanel'],'bob',false,[])['database_bytes']===0&&$calls===2,'known empty cache does not repeat UAPI');
$mode='truncated';$r=$inspector->cpanelDatabaseInventories(['alice','bob']);check($r['alice'][4]===null&&$r['bob'][4]===null,'truncated frame cannot prove missing');
$mode='duplicate';$r=$inspector->cpanelDatabaseInventories(['alice','bob']);check($r['alice'][4]===null&&$r['bob'][4]===null,'duplicate frame invalidates batch');
$mode='duplicate-users';$r=$inspector->cpanelDatabaseInventories(['alice','bob']);check($r['alice'][4]===[]&&$r['alice'][128]===null,'duplicate database user rejected even with null size');
$mode='malformed';$r=$inspector->cpanelDatabaseInventories(['alice','bob']);check($r['alice'][4]===null&&$r['alice'][128]===['alice_user'=>null],'isolated UAPI failure');
$mode='bad-home';check($inspector->homeDirectoryUsageBatched('alice')['home_path']===null,'root home rejected');
$mode='bad-size';$r=$inspector->homeDirectoryUsageBatched('alice');check($r['home_path']==='/home/alice'&&$r['home_bytes']===null,'failed du retains validated path');
try{$inspector->cpanelDatabaseInventories(['alice;id']);throw new RuntimeException('unsafe account accepted');}catch(InvalidArgumentException){check(true,'unsafe account rejected');}
try{$inspector->cpanelDatabaseInventories(array_map(fn($i)=>'u'.$i,range(1,11)));throw new RuntimeException('oversized batch accepted');}catch(InvalidArgumentException){check(true,'inventory batch bounded');}
