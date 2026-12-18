<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use AfazTech\LinOps\{ServerConfig,LinOps};
use AfazTech\LinOps\Support\HostKeyPolicy;
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
function reject(callable $fn,string $label):void{try{$fn();}catch(Throwable){echo "PASS $label\n";return;}throw new RuntimeException($label);}
foreach(['LINOPS_SFTP_TEST_PORT','LINOPS_SFTP_TEST_LOGIN','LINOPS_SFTP_TEST_PASSWORD','LINOPS_SFTP_TEST_SU','LINOPS_SFTP_TEST_SU_PASSWORD','LINOPS_SFTP_TEST_FINGERPRINT','LINOPS_SFTP_TEST_DIR'] as $key)if(getenv($key)===false)throw new RuntimeException('Live fixture required.');
$base=['host'=>'127.0.0.1','port'=>(int)getenv('LINOPS_SFTP_TEST_PORT'),'username'=>getenv('LINOPS_SFTP_TEST_LOGIN'),'password'=>getenv('LINOPS_SFTP_TEST_PASSWORD'),'hostKeyPolicy'=>HostKeyPolicy::STRICT,'hostKeyFingerprint'=>getenv('LINOPS_SFTP_TEST_FINGERPRINT'),'connectionTimeout'=>5,'commandTimeout'=>8];
$dir=getenv('LINOPS_SFTP_TEST_DIR');$elevated=['suUser'=>getenv('LINOPS_SFTP_TEST_SU'),'suPassword'=>getenv('LINOPS_SFTP_TEST_SU_PASSWORD')];
$normal=(new LinOps(new ServerConfig(...$base)))->openSftpSession();
reject(fn()=>$normal->listDirectory($dir),'ordinary SSH account cannot read protected directory');
$normal->close();
reject(fn()=>(new LinOps(new ServerConfig(...($base+['suUser'=>$elevated['suUser'],'suPassword'=>'incorrect-fixture-secret']))))->openSftpSession(),'incorrect SU password fails without fallback');
$s=(new LinOps(new ServerConfig(...($base+$elevated))))->openSftpSession();
try {
    $rows=$s->listDirectory($dir);
    $fixture=array_values(array_filter($rows,fn($r)=>$r['name']==='fixture.txt'))[0]??null;
    check($fixture!==null&&($fixture['mode']&0777)===0600,'elevated directory listing and permissions');
    check($s->readFile($dir.'/fixture.txt')==="protected\n",'read protected file');
    $s->mkdir($dir.'/work');$data=random_bytes(200000)."\0\r\n\x03\x04\x11\x13";
    $s->writeFile($dir.'/work/a.bin',$data);
    check($s->readFile($dir.'/work/a.bin')===$data,'binary-safe multichunk write and read');
    reject(fn()=>$s->writeFile($dir.'/work/a.bin','bad'),'overwrite rejected by default');
    $s->writeFile($dir.'/work/a.bin',$data.'x',true);
    $s->rename($dir.'/work/a.bin',$dir.'/work/b.bin');$s->copy($dir.'/work/b.bin',$dir.'/work/c.bin');
    $tmp=tempnam(sys_get_temp_dir(),'linops-su-test-');unlink($tmp);
    try{$s->download($dir.'/work/c.bin',$tmp);check(file_get_contents($tmp)===$data.'x','copy rename and streaming download');$s->upload($tmp,$dir.'/work/d.bin');check($s->readFile($dir.'/work/d.bin')===$data.'x','streaming upload');}finally{@unlink($tmp);}
    foreach(['b.bin','c.bin','d.bin'] as $f)$s->delete($dir.'/work/'.$f);
    $s->rmdir($dir.'/work');check(count($s->listDirectory($dir))===2,'delete and directory removal on same session');
    reject(fn()=>$s->listDirectory($dir.'/link'),'symlink navigation remains rejected');
}finally{$s->close();}
check(!$s->isConnected(),'close persistent privileged session');
