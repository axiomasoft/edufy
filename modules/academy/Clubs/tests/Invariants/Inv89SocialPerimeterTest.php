<?php

declare(strict_types=1);

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

require_once __DIR__.'/bootstrap.php';

it('Inv89 keeps modules/academy/Clubs outside SocKit carriers and Social implementations', function (): void {
    $matches = [];

    foreach (File::allFiles((dirname(__DIR__, 2).'/src')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $source = File::get($file->getPathname());
        if (preg_match('/\b(?:soc_[a-z_]+|SocKit\\\\)\b/', $source) === 1) {
            $matches[] = str_replace(dirname(__DIR__, 5).'/', '', $file->getPathname());
        }
        if (preg_match('/\bSocial\\\\(?!Contracts\\\\)/', $source) === 1) {
            $matches[] = str_replace(dirname(__DIR__, 5).'/', '', $file->getPathname());
        }
    }

    expect($matches)->toBe([]);
});

it('Inv89 has no foreign keys from club tables to SocKit carriers', function (): void {
    $foreignKeys = DB::table('information_schema.table_constraints as constraints')
        ->join('information_schema.key_column_usage as usage', function (JoinClause $join): void {
            $join->on('usage.constraint_name', '=', 'constraints.constraint_name')
                ->on('usage.table_schema', '=', 'constraints.table_schema');
        })
        ->join('information_schema.constraint_column_usage as references', function (JoinClause $join): void {
            $join->on('references.constraint_name', '=', 'constraints.constraint_name')
                ->on('references.table_schema', '=', 'constraints.table_schema');
        })
        ->where('constraints.constraint_type', 'FOREIGN KEY')
        ->where('usage.table_name', 'like', 'org_club%')
        ->where('references.table_name', 'like', 'soc_%')
        ->pluck('constraints.constraint_name')
        ->all();

    expect($foreignKeys)->toBe([]);
});
