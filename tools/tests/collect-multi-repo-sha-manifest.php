<?php

declare(strict_types=1);

const REPOSITORIES = [
    'agelto', 'billium', 'chatom', 'commerz', 'controllm', 'edufy', 'packman', 'sockit',
    'tariffler', 'tenant', 'vaulter', 'vaulter-ai', 'vaulter-collaboration', 'vaulter-editor-pro', 'vaulter-sheets',
];
// The signed P2.1 candidate in the qualification ledger.
const CONTROLLM_CREATED = '886c39ec37ee6cdfc4fd1eafdab1f3e447bd6b13';

function sha(mixed $value, string $label): string
{
    if (! is_string($value) || preg_match('/\A[0-9a-f]{40}\z/', $value) !== 1) {
        throw new RuntimeException("Invalid SHA for {$label}");
    }

    return $value;
}

function git(string $directory, string ...$args): string
{
    $command = implode(' ', array_map(escapeshellarg(...), ['git', '--no-optional-locks', '-C', $directory, ...$args]));
    exec($command, $lines, $exit);
    if ($exit !== 0) {
        throw new RuntimeException("Git {$args[0]} failed in {$directory}");
    }

    return implode("\n", $lines);
}

try {
    $root = dirname(__DIR__, 2);
    $options = getopt('', ['base-sha:', 'agelto-base-sha:', 'candidate-sha:', 'out:'], $rest);
    if ($rest !== $argc || ! is_string($options['out'] ?? null) || $options['out'] === '') {
        throw new RuntimeException('Usage: --base-sha=<sha> --agelto-base-sha=<sha> [--candidate-sha=<sha>] --out=<file>');
    }
    $edufy = sha($options['base-sha'] ?? null, 'EDUFY_BASE_SHA');
    $agelto = sha($options['agelto-base-sha'] ?? null, 'AGELTO_BASE_SHA');
    $candidate = sha($options['candidate-sha'] ?? git($root, 'rev-parse', 'HEAD'), 'CANDIDATE_SHA');
    $baselinePath = $root.'/storage/hybrid/packs-int/preflight-baseline.json';
    $baseline = json_decode((string) file_get_contents($baselinePath), true, flags: JSON_THROW_ON_ERROR);
    $entries = $baseline['repos'] ?? [];
    $names = array_keys($entries);
    sort($names);
    if ($names !== REPOSITORIES || ($baseline['edufy_base_sha'] ?? null) !== $edufy
        || ($baseline['agelto_base_sha'] ?? null) !== $agelto
        || ($entries['edufy']['base_sha'] ?? null) !== $edufy || ($entries['agelto']['base_sha'] ?? null) !== $agelto
        || ($entries['agelto']['read_only'] ?? null) !== true
        || ! array_key_exists('tariffler_worktree_e31_base_sha', $baseline)) {
        throw new RuntimeException('Repository set or independent SHAs disagree with preflight');
    }
    $linkedBase = $baseline['tariffler_worktree_e31_base_sha'];
    if ($linkedBase !== null) {
        sha($linkedBase, 'tariffler-E3.1');
    } elseif (empty($baseline['tariffler_worktree_e31_note'])) {
        throw new RuntimeException('Missing preflight explanation for absent tariffler-E3.1');
    }

    $repositories = [];
    $dirty = [];
    foreach (REPOSITORIES as $name) {
        $entry = $entries[$name];
        $path = match ($name) {
            'edufy' => $root,
            'agelto' => '/home/vostrikov/projects/agelto/agelto',
            default => '/home/vostrikov/projects/packages/'.$name,
        };
        if ($entry['path'] !== $path || git($path, 'rev-parse', '--show-toplevel') !== $path) {
            throw new RuntimeException("Unexpected worktree path for {$name}");
        }
        $head = sha(git($path, 'rev-parse', 'HEAD'), "{$name} HEAD");
        if (($name === 'edufy' && $head !== $candidate) || ($name === 'agelto' && $head !== $agelto)) {
            throw new RuntimeException("{$name} HEAD disagrees with its required SHA");
        }
        $row = ['name' => $name, 'path' => $path];
        if ($name === 'controllm') {
            if (! array_key_exists('base_sha', $entry) || $entry['base_sha'] !== null
                || ($entry['status'] ?? null) !== 'created_in_P2.1') {
                throw new RuntimeException('ControLLM must have an explicit null base_sha in preflight');
            }
            git($path, 'merge-base', '--is-ancestor', CONTROLLM_CREATED, $head);
            $row += ['base_sha' => null, 'created_sha' => CONTROLLM_CREATED];
        } else {
            $base = sha($entry['base_sha'] ?? null, "{$name} baseline");
            git($path, 'cat-file', '-e', $base.'^{commit}');
            $row['base_sha'] = $base;
        }
        $row['final_sha'] = $head;
        $statusArgs = ['status', '--porcelain=v1', '--untracked-files=all', '--ignore-submodules=none'];
        $worktreeDirty = git($path, ...$statusArgs) !== '';
        $row['dirty'] = $worktreeDirty;
        if ($name === 'agelto') {
            // These trees supply the real classes loaded by the crash-recovery drill.
            $parityDirty = git($path, ...[...$statusArgs, '--', 'app/Dto/Llm', 'app/Enums/Llm', 'app/Services/Llm']) !== '';
            $row['read_only'] = true;
            $row['dirty_at_preflight'] = ($entry['dirty_at_preflight'] ?? null) === true;
            $row['worktree_dirty'] = $worktreeDirty;
            $row['dirty'] = $parityDirty || ($worktreeDirty && ! $row['dirty_at_preflight']);
        }
        if ($row['dirty']) {
            $dirty[] = $name;
        }
        $repositories[] = $row;
    }

    $report = [
        'candidate_sha' => $candidate,
        'edufy_base_sha' => $edufy,
        'agelto_base_sha' => $agelto,
        'preflight_sha256' => hash_file('sha256', $baselinePath),
        'tariffler_worktree_e31_base_sha' => $linkedBase,
        'tariffler_worktree_e31_note' => $baseline['tariffler_worktree_e31_note'] ?? null,
        'repositories_verified' => count($repositories) - count($dirty),
        'repositories' => $repositories,
    ];
    $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    if (file_put_contents($options['out'], $json, LOCK_EX) !== strlen($json)) {
        throw new RuntimeException('Could not write SHA manifest');
    }
    if ($dirty !== []) {
        throw new RuntimeException('Dirty worktrees: '.implode(', ', $dirty));
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'SHA manifest: '.$error->getMessage()."\n");
    exit(1);
}
