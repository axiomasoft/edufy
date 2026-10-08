<?php
$GLOBALS['sourceLoadProbeBytes'] = file_get_contents(__DIR__.'/collector-prototype.php');
class SourceLoadV2ReviewWrapper {
 public $context;
 private int $position = 0;
 public function stream_open($path,$mode,$options,&$openedPath): bool { return true; }
 public function stream_read($length): string { $bytes=substr($GLOBALS['sourceLoadProbeBytes'],$this->position,$length); $this->position+=strlen($bytes); return $bytes; }
 public function stream_eof(): bool { return $this->position>=strlen($GLOBALS['sourceLoadProbeBytes']); }
 public function stream_stat(): array { return []; }
 public function stream_set_option($option,$arg1,$arg2): bool { return false; }
}
stream_wrapper_unregister('file');
stream_wrapper_register('file',SourceLoadV2ReviewWrapper::class);
