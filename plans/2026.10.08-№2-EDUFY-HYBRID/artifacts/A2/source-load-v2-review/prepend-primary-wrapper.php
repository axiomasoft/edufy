<?php
$GLOBALS['sourceLoadPrimaryBytes'] = file_get_contents(__DIR__.'/primary-semantics.php');
class SourceLoadV2PrimaryWrapper {
 public $context;
 private string $bytes;
 private int $position=0;
 public function stream_open($path,$mode,$options,&$openedPath): bool {
  $this->bytes = str_ends_with($path,'primary-semantics.php') ? $GLOBALS['sourceLoadPrimaryBytes'] : '<?php return "virtual-target";';
  return true;
 }
 public function stream_read($length): string { $bytes=substr($this->bytes,$this->position,$length);$this->position+=strlen($bytes);return $bytes; }
 public function stream_eof(): bool { return $this->position>=strlen($this->bytes); }
 public function stream_stat(): array { return []; }
 public function stream_set_option($option,$arg1,$arg2): bool { return false; }
}
stream_wrapper_unregister('file');
stream_wrapper_register('file',SourceLoadV2PrimaryWrapper::class);
