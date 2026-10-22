<?php

// Cheap static pre-commit check (heuristic, ~1 s, no Docker). Usage: php precheck.php [repo-root]
// R1 wire command bound without authorizer  R2 query handler w/o scope/context check
// R3 cross-service HTTP client call inside DB::transaction / ->transaction( closure
$root = rtrim($argv[1] ?? getcwd(), '/');
$bad = 0;
$warn = function (string $r, string $where, string $msg) use (&$bad) {
    $bad++;
    echo "$r $where: $msg\n";
};
$allow = is_file(__DIR__.'/precheck-allow.txt') ? array_filter(array_map('trim', file(__DIR__.'/precheck-allow.txt'))) : [];
$warn = function (string $r, string $where, string $msg) use (&$bad, $allow) {
    foreach ($allow as $a) {
        if ($a[0] !== '#' && str_contains($msg, $a)) {
            return;
        }
    } $bad++;
    echo "$r $where: $msg\n";
};
$kinds = [];
foreach (glob("$root/contracts/*/http/v1/operations.json") as $f) {
    foreach (json_decode(file_get_contents($f), true)['operations'] ?? [] as $op) {
        $kinds[$op['id']] = $op['kind'] ?? '';
    }
}
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/modules", FilesystemIterator::SKIP_DOTS));
$files = [];
foreach ($it as $f) {
    $p = $f->getPathname();
    if (str_ends_with($p, '.php') && ! str_contains($p, '/vendor/') && ! str_contains($p, '/tests/')) {
        $files[] = $p;
    }
}
// client classes = anything under Infrastructure/Clients (outbound wire calls)
$clients = [];
foreach ($files as $p) {
    if (str_contains($p, '/Infrastructure/Clients/') || str_contains($p, '/Application/Ports/Identity/')) {
        $clients[basename($p, '.php')] = true;
    }
}
$methodBody = function (string $src, string $m): string { // one level of $this->method() inside a transaction closure
    if (! preg_match('/function\s+'.$m.'\s*\(/', $src, $x, PREG_OFFSET_CAPTURE)) {
        return '';
    }
    $i = strpos($src, '{', $x[0][1]);
    if ($i === false) {
        return '';
    } $d = 0;
    for ($j = $i; $j < strlen($src); $j++) {
        if ($src[$j] === '{') {
            $d++;
        } elseif ($src[$j] === '}' && --$d === 0) {
            return substr($src, $i, $j - $i);
        }
    }

    return '';
};
foreach ($files as $p) {
    $src = file_get_contents($p);
    $rel = substr($p, strlen($root) + 1);
    // R1/R2: $handlers->bind('op', handler[, authorizer])
    if (preg_match_all("/->bind\\(\\s*'([a-z0-9_.]+)'\\s*,(.*?)\\);\\s*\$/ms", $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($m as $b) {
            $op = $b[1][0];
            $args = $b[2][0];
            $line = substr_count(substr($src, 0, $b[0][1]), "\n") + 1;
            $hasAuth = preg_match('/\)\s*,\s*fn\s*\(/', $args) || substr_count($args, 'fn (') + substr_count($args, 'fn(') >= 2
                || preg_match('/[)}]\s*,\s*\$\w+/', $args); // authorizer passed as a variable
            if (($kinds[$op] ?? '') === 'command' && ! $hasAuth) {
                $warn('R1', "$rel:$line", "command $op bound without authorizer");
            }
            if (($kinds[$op] ?? '') === 'query' && preg_match('/app\\(([\\\\\\w]+)::class\\)->(\\w+)/', $args, $h)) {
                $cls = basename(str_replace('\\', '/', $h[1]));
                $meth = $h[2];
                foreach ($files as $q) {
                    if (basename($q, '.php') === $cls) {
                        $s = file_get_contents($q);
                        if (preg_match('/function\s+'.$meth.'\s*\(.*?\{(.*?)\n    \}/s', $s, $body)
                            && ! preg_match('/scope|context|forbid|403|assert|authori[sz]e|deny/i', $body[1])) {
                            $warn('R2', "$rel:$line", "query $op -> $cls::$meth has no visible scope/context check");
                        }
                    }
                }
            }
        }
    }
    // R3: transaction closures that touch an outbound client (by type name, or property typed as one)
    $props = [];
    if (preg_match_all('/(?:private|protected|public)\s+(?:readonly\s+)?\??([A-Z]\w*)\s+\$(\w+)/', $src, $pm, PREG_SET_ORDER)) {
        foreach ($pm as $x) {
            if (isset($clients[$x[1]]) || preg_match('/(Identity|Http)\w*(Client|Reader|Directory|Authority|Consents|Gateway)$/', $x[1])) {
                $props[] = $x[2];
            }
        }
    }
    $off = 0;
    while (preg_match('/(DB::transaction|->transaction)\s*\(\s*(static\s+)?(function|fn)/', $src, $tm, PREG_OFFSET_CAPTURE, $off)) {
        $start = $tm[0][1];
        $off = $start + 1;
        $depth = 0;
        $i = strpos($src, '(', $start);
        $end = strlen($src);
        for (; $i < strlen($src); $i++) {
            if ($src[$i] === '(') {
                $depth++;
            } elseif ($src[$i] === ')' && --$depth === 0) {
                $end = $i;
                break;
            }
        }
        $body = substr($src, $start, $end - $start);
        if (preg_match_all('/\$this->(\w+)\(/', $body, $cm)) {
            foreach (array_unique($cm[1]) as $cmeth) {
                $body .= "\n".$methodBody($src, $cmeth);
            }
        }
        $line = substr_count(substr($src, 0, $start), "\n") + 1;
        foreach ($props as $pr) {
            if (preg_match('/\$this->'.$pr.'->/', $body)) {
                $warn('R3', "$rel:$line", "outbound client \$this->$pr used inside transaction");
            }
        }
        if (preg_match('/WireClient|Http::|->call\(\s*\'identity\./', $body)) {
            $warn('R3', "$rel:$line", 'wire/HTTP call inside transaction');
        }
    }
}
echo $bad ? "precheck: $bad finding(s)\n" : "precheck: clean\n";
exit($bad ? 1 : 0);
