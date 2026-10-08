<?php
declare(strict_types=1);
$stage=dirname(__DIR__,5).'/storage/hybrid/government/probe-tree';
$files=[];
foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage,FilesystemIterator::SKIP_DOTS))as $file){
    if($file->getExtension()!=='php')continue;
    $bytes=file_get_contents($file->getPathname());token_get_all($bytes,TOKEN_PARSE);
    $files[substr($file->getPathname(),strlen($stage)+1)]=hash('sha256',$bytes);
}
ksort($files);
file_put_contents(__DIR__.'/projected-php-inventory.json',json_encode(['status'=>'all_projected_PHP_bytes_TOKEN_PARSE_valid_final_AST_attribution_pending','php'=>PHP_VERSION,'files'=>$files],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo json_encode(['php'=>PHP_VERSION,'files'=>count($files),'status'=>'TOKEN_PARSE_PASS_no_autoload'])."\n";
