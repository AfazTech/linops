<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/FileSystem/DirectoryListing.php';
use AfazTech\LinOps\FileSystem\DirectoryListing;
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
$root=sys_get_temp_dir().'/linops-list-'.bin2hex(random_bytes(6));
mkdir($root);mkdir($root.'/weekly');file_put_contents($root.'/daily','a');file_put_contents($root.'/weekly/file','abc');symlink($root.'/weekly',$root.'/link');
try{
    $rows=DirectoryListing::walk([DirectoryListing::class,'local'],$root,[$root.'/weekly']);
    check(array_column($rows,'name')===['daily'],'nested exclusion and no symlink traversal');
    check($rows[0]['size']===1,'file size');
    $rows=DirectoryListing::walk([DirectoryListing::class,'local'],$root);
    check(count($rows)===3,'recursive metadata');
    foreach([$root.'/link',$root.'/../bad'] as $path){
        $failed=false;try{DirectoryListing::local($path);}catch(Throwable){$failed=true;}check($failed,'invalid or linked root rejected');
    }
    $failed=false;try{DirectoryListing::walk([DirectoryListing::class,'local'],$root,[],0);}catch(Throwable){$failed=true;}check($failed,'depth limit');
}finally{unlink($root.'/link');unlink($root.'/daily');unlink($root.'/weekly/file');rmdir($root.'/weekly');rmdir($root);}
