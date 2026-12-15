<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use AfazTech\LinOps\{LinOps,ServerConfig};
use AfazTech\LinOps\Command\{CommandExecutor,LocalCommandRunner};
use AfazTech\LinOps\ControlPanel\ControlPanelDetector;
use AfazTech\LinOps\Exception\LinOpsException;
use AfazTech\LinOps\Firewall\FirewallDetector;
use AfazTech\LinOps\Network\{NetworkInspector,NetworkMonitor};
use AfazTech\LinOps\Result\CommandResult;
use AfazTech\LinOps\Service\ServiceInspector;
use AfazTech\LinOps\System\{HardwareInspector,LogInspector,ProcessInspector,ResourceMonitor,RebootManager,SystemInspector,VirtualizationInspector};
use AfazTech\LinOps\Transport\WorkerPoolTransport;
function check(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
function rejects(callable $fn,string $label):void{
    try{$fn();}catch(LinOpsException $e){check(!str_contains($e->getMessage(),'PRIVATE_FIXTURE'),$label);return;}
    throw new RuntimeException('Unexpected success: '.$label);
}
$dir=sys_get_temp_dir().'/linops-command-check-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try{
    $config=ServerConfig::local();$transport=new WorkerPoolTransport(maxWorkers:1);
    $make=static function(string $body,int $limit=1048576)use($dir,$transport):CommandExecutor {
        $path=$dir.'/shell-'.bin2hex(random_bytes(4));file_put_contents($path,"#!/bin/sh\n".$body."\n");chmod($path,0700);
        return new CommandExecutor($transport,new LocalCommandRunner(maxOutputBytes:$limit,shell:$path));
    };
    $bad=$make("printf 'PATH:/usr/local/directadmin\\nLINOPS_PANEL_PROBE_END\\nPRIVATE_FIXTURE\\n'; exit 7");
    $linops=new LinOps($config);
    $sys=new SystemInspector($bad);$net=new NetworkInspector($bad);$res=new ResourceMonitor($bad);$proc=new ProcessInspector($bad);$hardware=new HardwareInspector($bad);$log=new LogInspector($bad,$linops);$virt=new VirtualizationInspector($bad);
    $ops=[
        'panel'=>fn()=>(new ControlPanelDetector($bad))->detect($config),
        'firewall'=>fn()=>(new FirewallDetector($bad))->detect($config),
        'host'=>fn()=>$sys->getHostInfo($config),'os family'=>fn()=>$sys->detectFamily($config),
        'reboot requirement'=>fn()=>(new RebootManager($bad,$sys))->needsReboot($config),
        'CPU hardware'=>fn()=>$hardware->inspectCpu($config),'hardware'=>fn()=>$hardware->inspect($config),
        'virtualization'=>fn()=>$virt->detect($config),
        'CPU load'=>fn()=>$res->getCpuLoad($config,.1),'memory'=>fn()=>$res->getMemory($config),'disks'=>fn()=>$res->getDisks($config),
        'addresses'=>fn()=>$net->getAddresses($config),'routes'=>fn()=>$net->getRoutes($config),'DNS'=>fn()=>$net->getDnsConfig($config),
        'traffic'=>fn()=>(new NetworkMonitor($bad))->getTraffic($config,null,.1),
        'processes'=>fn()=>$proc->listProcesses($config),'ports'=>fn()=>$proc->listListeningPorts($config),
        'logins'=>fn()=>$log->lastLogins($config),'failed logins'=>fn()=>$log->getFailedLogins($config),
    ];
    foreach($ops as $name=>$op)rejects($op,'reject failed command: '.$name);
    $svc=new ServiceInspector($bad);
    check($svc->listServices($config)[0]->error!==null&&$svc->getStatus($config,'fixture')->error!==null,'service failure explicitly reported');
    $ok=$make("printf 'PATH:/usr/local/directadmin\\nSERVICE:directadmin\\nLINOPS_PANEL_PROBE_END\\n'");
    $panels=(new ControlPanelDetector($ok))->detect($config);
    check(count($panels)===1&&$panels[0]->name==='DirectAdmin','successful DirectAdmin evidence');
    $empty=$make("printf 'LINOPS_PANEL_PROBE_END\\n'");
    check((new ControlPanelDetector($empty))->detect($config)===[],'verified empty detection');
    $partial=$make("printf 'PATH:/usr/local/directadmin\\n'");
    rejects(fn()=>(new ControlPanelDetector($partial))->detect($config),'zero exit without completion marker rejected');
    $truncated=$make("printf '1234567890'",5)->executeSingle($config,'ignored');
    check($truncated->success&&$truncated->stdout==='12345'&&$truncated->stdoutTruncated&&!$truncated->hasCompleteOutput(),'raw success distinct from truncated stdout');
    rejects(fn()=>$truncated->requireStdout('fixture'),'truncated output rejected');
    check(CommandResult::fromArray($truncated->toArray())->stdoutTruncated,'truncation survives serialization');
    foreach([new CommandResult('PRIVATE_FIXTURE',true,null,exitCode:0),new CommandResult('PRIVATE_FIXTURE',true,'data',exitCode:null),new CommandResult('PRIVATE_FIXTURE',true,'data',exitCode:1),new CommandResult('PRIVATE_FIXTURE',false,'data',exitCode:0)] as $r)rejects(fn()=>$r->requireStdout('fixture'),'inconsistent command result rejected');
    $actual=new CommandExecutor($transport);
    check($actual->executeSingle($config,'printf ""')->hasCompleteOutput(),'successful empty stdout valid');
    $r=$actual->executeSingle($config,'printf "partial"; exit 4');
    check(!$r->success&&$r->exitCode===4&&$r->stdout==='partial','raw nonzero exit preserves stdout');
    $r=$actual->executeSingle($config,'sleep 2',.1);
    check(!$r->hasCompleteOutput(),'timeout is not complete output');
    check(is_array((new ControlPanelDetector($actual))->detect($config)),'real multi-panel shell probe completes');
    $linops->close();$transport->closeAll();
}finally{foreach(glob($dir.'/*')?:[] as $file)unlink($file);rmdir($dir);}
