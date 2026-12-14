<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/ControlPanel/PanelLogin.php';
use AfazTech\LinOps\ControlPanel\PanelLogin;
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
function wrapped(string $body):string{return "PAM banner\nLINOPS_PANEL_BEGIN\n".$body."\nLINOPS_PANEL_END\n";}
$server=['name'=>'panel.example.test','ip'=>'192.0.2.1'];
$whm='https://panel.example.test:2087/cpsess1234567890/login/?session=fixture';
$da='https://panel.example.test:2222/CMD_LOGIN?key=fixture';
check(PanelLogin::url('cpanel',wrapped(json_encode(['metadata'=>['result'=>1],'data'=>['url'=>$whm]])),$server,[])===$whm,'WHM JSON');
check(PanelLogin::url('cpanel',wrapped($whm),$server,[])===$whm,'WHM script');
check(PanelLogin::url('directadmin',wrapped($da),$server,['port'=>2222])===$da,'DirectAdmin CLI');
$custom='https://panel.example.test:7566/api/login/url?key=fixture%2Btest&redirect=%2F';
check(PanelLogin::url('directadmin',wrapped($custom),$server,[])===$custom,'DA custom port');
$renamed=str_replace('panel.example.test','retired.example.test',$custom);
$expected=str_replace('panel.example.test','192.0.2.1',$custom);
check(PanelLogin::url('directadmin',wrapped($renamed),$server,[])===$expected,'DA hostname mismatch pins inventory IP and preserves port/token');
check(PanelLogin::url('directadmin',wrapped($renamed),['name'=>'old','ip'=>'2001:db8::1'],[])===str_replace('panel.example.test','[2001:db8::1]',$custom),'DA IPv6 inventory IP');
$httpDa=str_replace('https:','http:',$custom);
check(PanelLogin::url('directadmin',wrapped($httpDa),$server,[])===$httpDa,'DA HTTP custom port');
check(PanelLogin::url('directadmin',wrapped(str_replace('panel.example.test','retired.example.test',$httpDa)),$server,[])===str_replace('panel.example.test','192.0.2.1',$httpDa),'DA HTTP fallback preserves protocol port and token');
$httpDefault='http://retired.example.test/CMD_LOGIN?key=fixture';
check(PanelLogin::url('directadmin',wrapped($httpDefault),$server,[])==='http://192.0.2.1/CMD_LOGIN?key=fixture','DA HTTP default port');
$httpWhm=str_replace(['https:','2087'],['http:','2086'],$whm);
check(PanelLogin::url('cpanel',wrapped(json_encode(['metadata'=>['result'=>1],'data'=>['url'=>$httpWhm]])),$server,[])===$httpWhm,'WHM HTTP JSON');
check(PanelLogin::url('cpanel',wrapped($httpWhm),$server,[])===$httpWhm,'WHM HTTP script');
check(str_contains(PanelLogin::command('cpanel'),'create_user_session user=root service=whostmgrd'),'WHM fixed command');
check(str_contains(PanelLogin::command('directadmin'),'login-url --user=admin --expiry=15m'),'DA fixed command');
foreach([
    ['cpanel',wrapped(str_replace('panel.example.test','other.example.test',$whm))],
    ['cpanel',wrapped(str_replace('https:','http:',$whm))],
    ['cpanel',wrapped(str_replace('2087','2083',$whm))],
    ['cpanel',wrapped(json_encode(['metadata'=>['result'=>0],'data'=>['url'=>$whm]]))],
    ['directadmin',wrapped(str_replace('2222','0',$da))],
    ['directadmin',wrapped(str_replace('2222','65536',$da))],
    ['directadmin',wrapped(str_replace('https:','ftp:',$da))],
    ['directadmin',wrapped('http://user@panel.example.test:2222/CMD_LOGIN?key=fixture')],
    ['directadmin',wrapped($httpDa.'#fragment')],
    ['directadmin',wrapped($httpDa."\n".$da)],
    ['directadmin',wrapped($da."\n".$da)],
    ['directadmin',$da],
    ['directadmin',wrapped('https://user@panel.example.test:2222/CMD_LOGIN?key=fixture')],
] as [$type,$body]){
    $failed=false;try{PanelLogin::url($type,$body,$server,['port'=>2222]);}catch(Throwable){$failed=true;}
    check($failed,'reject invalid or unsafe response');
}

require dirname(__DIR__).'/src/ControlPanel/HostingValidation.php';
require dirname(__DIR__).'/src/ControlPanel/HostingInspector.php';
require dirname(__DIR__).'/src/Backup/JetBackupClient.php';
$inspector=new \AfazTech\LinOps\ControlPanel\HostingInspector(static function(string $cmd,int $timeout):string {
    if(str_contains($cmd,'listaccts'))return '{"metadata":{"result":1},"data":{"acct":[{"user":"alice"}]}}';
    if(str_contains($cmd,'getent passwd'))return 'alice:x:1000:1000::/home/alice:/bin/bash';
    if(str_contains($cmd,'readlink'))return '/home/alice';
    if(str_contains($cmd,'du -sb'))return "1024\t/home/alice";
    if(str_contains($cmd,'list_databases'))return '{"result":{"status":1,"data":[{"database":"alice_db","disk_usage":512}]}}';
    throw new RuntimeException('Unexpected fixture command');
});
$inventory=$inspector->discoverAccounts('cpanel');
check($inventory['users']===['alice'],'hosting accounts');
check($inspector->homeDirectoryUsage('alice')['home_bytes']===1024,'home size');
check($inspector->discoverDatabases($inventory,'alice')['database_bytes']===512,'database size');
check($inspector->account($inventory,'alice')['total_bytes']===1536,'combined account size');
$jet=new \AfazTech\LinOps\Backup\JetBackupClient(static fn()=> '{"success":true,"data":{"total":1,"accounts":[{"_id":"000000000000000000000001"}]}}');
check(count(iterator_to_array($jet->pages('listAccounts','accounts')))===1,'JetBackup page');
