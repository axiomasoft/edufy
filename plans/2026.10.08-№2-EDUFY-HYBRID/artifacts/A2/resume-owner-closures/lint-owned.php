<?php
declare(strict_types=1);
$input=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);$root=dirname(__DIR__,5);$results=[];
foreach($input as$path=>$expected){$file=$root.'/'.$path;if(hash_file('sha256',$file)!==$expected)throw new RuntimeException('Source changed before lint '.$path);$output=[];$exit=0;exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file).' 2>&1',$output,$exit);if($exit!==0||count($output)!==1||!str_starts_with($output[0],'No syntax errors detected'))throw new RuntimeException('Syntax/deprecation failure '.$path.': '.implode("\n",$output));$results[]=['path'=>$path,'sha256'=>$expected,'exit'=>$exit];}
echo json_encode(['php'=>PHP_VERSION,'count'=>count($results),'files'=>$results,'product_load'=>false,'db'=>false],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
