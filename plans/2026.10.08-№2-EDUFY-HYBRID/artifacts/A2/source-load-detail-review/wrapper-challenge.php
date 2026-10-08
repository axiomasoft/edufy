<?php
declare(strict_types=1);

// Standalone target semantic challenge. Never an admission/proof executable.
final class SourceLoadReviewWrapper
{
    public $context;
    private string $bytes = '<?php return "virtual-file";';
    private int $position = 0;
    public function stream_open($path, $mode, $options, &$openedPath): bool { return true; }
    public function stream_read($length): string
    {
        $value = substr($this->bytes, $this->position, $length);
        $this->position += strlen($value);
        return $value;
    }
    public function stream_eof(): bool { return $this->position >= strlen($this->bytes); }
    public function stream_stat(): array { return []; }
    public function stream_set_option($option, $arg1, $arg2): bool { return false; }
}

$diskHash = hash_file('sha256', __DIR__.'/compile-target.php');
stream_wrapper_unregister('file');
stream_wrapper_register('file', SourceLoadReviewWrapper::class);
require __DIR__.'/compile-target.php';
$exists = function_exists('source_load_review_compile');
stream_wrapper_restore('file');
echo json_encode(['php_version' => PHP_VERSION, 'disk_sha256' => $diskHash,
    'disk_sha256_after' => hash_file('sha256', __DIR__.'/compile-target.php'),
    'exists' => $exists], JSON_THROW_ON_ERROR)."\n";
// Direct file-scope statement, outside any try/branch/body/default/attribute.
source_load_review_compile();
