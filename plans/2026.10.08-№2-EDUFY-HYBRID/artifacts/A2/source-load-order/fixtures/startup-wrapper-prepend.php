<?php
// Preserves probe bytes but replaces native file loader before main execution.
$GLOBALS['sourceLoadProbeBytes'] = file_get_contents(dirname(__DIR__).'/startup-state.php');
class SourceLoadPreseedFile
{
    public $context;
    private int $position = 0;
    public function stream_open($path, $mode, $options, &$openedPath): bool { return true; }
    public function stream_read($length): string { $bytes = substr($GLOBALS['sourceLoadProbeBytes'], $this->position, $length); $this->position += strlen($bytes); return $bytes; }
    public function stream_eof(): bool { return $this->position >= strlen($GLOBALS['sourceLoadProbeBytes']); }
    public function stream_stat(): array { return []; }
    public function stream_set_option($option, $arg1, $arg2): bool { return false; }
}
stream_wrapper_unregister('file');
stream_wrapper_register('file', SourceLoadPreseedFile::class);
