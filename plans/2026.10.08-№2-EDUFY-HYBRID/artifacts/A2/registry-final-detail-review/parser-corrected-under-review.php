<?php
/** Nonproduction, dependency-free R2 grammar proof. No application autoloader. */
final class BoundedWitnessParser
{
    private array $t = [];
    private array $pairs = [];
    private array $imports = [];
    private string $namespace = '';
    public function __construct(private string $bytes)
    {
        $offset = 0; $line = 1; $stringEnd = null;
        foreach (token_get_all($bytes, TOKEN_PARSE) as $raw) {
            $id = is_array($raw) ? $raw[0] : null;
            $s = is_array($raw) ? $raw[1] : $raw;
            $token = ['id'=>$id, 's'=>$s, 'from'=>$offset, 'to'=>$offset+strlen($s), 'line'=>$line, 'endLine'=>$line+substr_count($s,"\n")];
            $offset = $token['to']; $line = $token['endLine'];
            // Interpolated strings/heredocs are opaque, including their ${...} braces.
            if ($stringEnd !== null) {
                $k = array_key_last($this->t); $this->t[$k]['to'] = $offset; $this->t[$k]['endLine'] = $line;
                if (($stringEnd === T_END_HEREDOC && $id === T_END_HEREDOC) || ($id === null && $s === $stringEnd)) $stringEnd = null;
                continue;
            }
            if (in_array($id, [T_ENDIF, T_ENDFOR, T_ENDFOREACH, T_ENDWHILE, T_ENDSWITCH, T_ENDDECLARE], true)) {
                throw new LogicException('unsupported-alternative-syntax');
            }
            if ($id === T_START_HEREDOC || ($id === null && ($s === '"' || $s === '`'))) {
                $stringEnd = $id === T_START_HEREDOC ? T_END_HEREDOC : $s;
                $token['id'] = T_CONSTANT_ENCAPSED_STRING; $token['s'] = '<opaque>'; $this->t[] = $token; continue;
            }
            if (!in_array($id, [T_WHITESPACE,T_COMMENT,T_DOC_COMMENT], true)) $this->t[] = $token;
        }
        if ($stringEnd !== null) throw new LogicException('lexical-string');
        $stack = [];
        foreach ($this->t as $i=>$token) {
            if ($token['id'] !== null) continue;
            if (in_array($token['s'], ['(','[','{'],true)) $stack[] = $i;
            if (in_array($token['s'], [')',']','}'],true)) {
                $j = array_pop($stack);
                if ($j === null || ['('=>')','['=>']','{'=>'}'][$this->t[$j]['s']] !== $token['s']) throw new LogicException('delimiter');
                $this->pairs[$j]=$i; $this->pairs[$i]=$j;
            }
        }
        if ($stack) throw new LogicException('delimiter');
    }
    private function s(int $i): string { return $this->t[$i]['s'] ?? ''; }
    private function id(int $i): ?int { return $this->t[$i]['id'] ?? null; }
    private function expect(int &$i, string $s): void { if ($this->s($i) !== $s) throw new LogicException('expected:'.$s); ++$i; }
    private function name(int &$i): string
    {
        if (!in_array($this->id($i), [T_STRING,T_NAME_QUALIFIED,T_NAME_FULLY_QUALIFIED,T_NAME_RELATIVE],true)) throw new LogicException('class-name');
        return $this->s($i++);
    }
    private function resolve(string $name): string
    {
        if (str_starts_with($name,'\\')) return substr($name,1);
        if (str_starts_with(strtolower($name),'namespace\\')) return $this->namespace.'\\'.substr($name,10);
        $parts=explode('\\',$name); $key=strtolower($parts[0]);
        if (isset($this->imports[$key])) { array_shift($parts); return $this->imports[$key].($parts ? '\\'.implode('\\',$parts):''); }
        return ($this->namespace ? $this->namespace.'\\':'').$name;
    }
    private function classRef(int &$i): string { $n=$this->resolve($this->name($i)); $this->expect($i,'::'); $this->expect($i,'class'); return $n; }
    private function span(int $a,int $b): array { return ['from'=>$this->t[$a]['from'],'to'=>$this->t[$b]['to'],'line'=>$this->t[$a]['line'],'endLine'=>$this->t[$b]['endLine']]; }
    private function functionEnd(int $i): int
    {
        $arrow=$this->id($i) === T_FN;
        ++$i; if ($this->s($i)==='&') ++$i;
        $this->expect($i,'('); $i=$this->pairs[$i-1]+1;
        if ($this->id($i)===T_USE) { ++$i; $this->expect($i,'('); $i=$this->pairs[$i-1]+1; }
        if ($this->s($i)===':') { ++$i; if ($this->s($i)==='?') ++$i; $this->name($i); }
        if (!$arrow) { $this->expect($i,'{'); return $this->pairs[$i-1]; }
        $this->expect($i,'=>'); $start=$i;
        for (; $i<count($this->t); ++$i) {
            if ($this->id($i)===null && in_array($this->s($i),['(','[','{'],true)) { $i=$this->pairs[$i]; continue; }
            if (in_array($this->s($i),[',',';',')',']','}'],true)) return $i-1;
        }
        throw new LogicException('arrow-end');
    }
    private function anonymousSpans(): array
    {
        $out=[];
        foreach ($this->t as $i=>$token) {
            if ($token['id']!==T_FN && !($token['id']===T_FUNCTION && in_array($this->s($i+1),['(','&'],true))) continue;
            $start=$this->id($i-1)===T_STATIC ? $i-1 : $i;
            $out[]=$this->span($start,$this->functionEnd($i));
        }
        return $out;
    }
    private function factory(int &$i,string $reader): array
    {
        $start=$i;
        if ($this->id($i)===T_FN) {
            ++$i; $this->expect($i,'('); $this->expect($i,')'); $this->expect($i,'=>');
            $this->receiver($i); if ($this->classRef($i)!==$reader) throw new LogicException('factory-reader'); $this->expect($i,')');
        } else {
            if ($this->id($i)===T_STATIC) ++$i;
            if ($this->id($i)!==T_FUNCTION) throw new LogicException('factory-form'); ++$i;
            $this->expect($i,'('); $this->expect($i,')');
            if ($this->id($i)===T_USE) {
                ++$i; $this->expect($i,'('); $seen=[];
                do {
                    if ($this->s($i)==='&') ++$i;
                    if ($this->id($i)!==T_VARIABLE || isset($seen[$this->s($i)])) throw new LogicException('capture');
                    $seen[$this->s($i++)]=true;
                    if ($this->s($i)!==',') break; ++$i; if ($this->s($i)===')') break;
                } while(true);
                $this->expect($i,')');
            }
            if ($this->s($i)===':') { ++$i; $this->name($i); }
            $this->expect($i,'{'); $i=$this->pairs[$i-1]+1;
        }
        if (!in_array($this->s($i),[',',')'],true)) throw new LogicException('factory-suffix');
        $span=$this->span($start,$i-1);
        foreach ($this->anonymousSpans() as $other) {
            if ($span['from']!==$other['from'] && $span['line']===$other['line'] && $span['endLine']===$other['endLine']) throw new LogicException('factory-line-ambiguity');
        }
        return $span;
    }
    private function receiver(int &$i): void
    {
        foreach (['$this','->','app','->','make','('] as $s) $this->expect($i,$s);
    }
    private function statement(int $start,string $provider): ?array
    {
        $i=$start;
        try { $this->receiver($i); $registrar=$this->classRef($i); $this->expect($i,')'); $this->expect($i,'->'); $this->expect($i,'register'); $this->expect($i,'('); }
        catch (LogicException) { return null; }
        if (!in_array($registrar,['Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar','Platform\\Contracts\\TenantSqlOwnerExemptions'],true)) return null;
        $args=[]; $factoryStart=null; $factorySpan=null;
        while ($this->s($i)!==')') {
            if ($this->id($i)!==T_STRING) throw new LogicException('named-argument');
            $key=$this->s($i++); $this->expect($i,':');
            if (array_key_exists($key,$args)) throw new LogicException('duplicate-argument');
            if ($registrar==='Platform\\Contracts\\TenantSqlOwnerExemptions') {
                if ($key!=='exemption') throw new LogicException('unknown-argument');
                $this->expect($i,'new'); $args[$key]=$this->resolve($this->name($i));
                if ($this->s($i)==='(') { ++$i; $this->expect($i,')'); }
            } elseif ($key==='id') {
                if ($this->id($i)!==T_CONSTANT_ENCAPSED_STRING) throw new LogicException('literal-id');
                $s=$this->s($i++); $quote=$s[0] ?? '';
                if (!in_array($quote,["'",'"'],true) || substr($s,-1)!==$quote) throw new LogicException('literal-id');
                $value=substr($s,1,-1);
                if ($value==='' || strspn($value,'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789._-')!==strlen($value)) throw new LogicException('literal-id');
                $args[$key]=$value;
            } elseif ($key==='readerClass') $args[$key]=$this->classRef($i);
            elseif ($key==='factory') {
                $factoryStart=$i; $end=$this->functionEnd($this->id($i)===T_STATIC ? $i+1:$i);
                $args[$key]=true; $i=$end+1;
            } else throw new LogicException('unknown-argument');
            if ($this->s($i)===')') break;
            $this->expect($i,',');
        }
        $this->expect($i,')'); $this->expect($i,';');
        if ($registrar==='Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar') {
            if (count($args)!==3 || !isset($args['id'],$args['readerClass'],$args['factory'])) throw new LogicException('argument-set');
            $j=$factoryStart; $factorySpan=$this->factory($j,$args['readerClass']);
            if ($j!==$this->functionEnd($this->id($factoryStart)===T_STATIC ? $factoryStart+1:$factoryStart)+1) throw new LogicException('factory-consumption');
        } elseif (count($args)!==1) throw new LogicException('argument-set');
        return ['provider'=>$provider,'registrar'=>$registrar,'id'=>$args['id']??null,'readerClass'=>$args['readerClass']??null,'exemption'=>$args['exemption']??null,'call'=>$this->span($start,$i-1),'factory'=>$factorySpan];
    }
    public function extract(string $provider): array
    {
        $classes=[]; $namespaces=0; $classSeen=false;
        for ($i=0;$i<count($this->t);++$i) {
            if ($this->id($i)===T_NAMESPACE) { if (++$namespaces>1) throw new LogicException('namespace-count'); ++$i; $this->namespace=$this->name($i); $this->expect($i,';'); --$i; }
            elseif ($this->id($i)===T_USE) {
                if ($classSeen) throw new LogicException('late-import');
                ++$i;
                do {
                    if ($this->id($i)===T_NAME_RELATIVE) throw new LogicException('import-relative');
                    $name=$this->name($i); $alias=substr(strrchr('\\'.$name,'\\'),1);
                    if ($this->id($i)===T_AS) { ++$i; if ($this->id($i)!==T_STRING) throw new LogicException('import-alias'); $alias=$this->s($i++); }
                    if (isset($this->imports[strtolower($alias)])) throw new LogicException('import-duplicate');
                    $this->imports[strtolower($alias)]=ltrim($name,'\\');
                    if ($this->s($i)!==',') break; ++$i;
                } while(true);
                $this->expect($i,';'); --$i;
            } elseif ($this->id($i)===T_CLASS && $this->s($i-1)!=='::' && $this->id($i-1)!==T_NEW) {
                $classSeen=true; $j=$i+1; $name=$this->name($j); while($this->s($j)!=='{' && $j<count($this->t)) ++$j;
                if (($this->namespace ? $this->namespace.'\\':'').$name===$provider) $classes[]=[$j,$this->pairs[$j]];
                $i=$this->pairs[$j];
            } elseif (isset($this->pairs[$i]) && in_array($this->s($i),['(','[','{'],true)) $i=$this->pairs[$i];
        }
        if ($namespaces!==1) throw new LogicException('namespace-count');
        if (count($classes)!==1) throw new LogicException('provider-class');
        [$a,$b]=$classes[0]; $boots=[];
        for ($i=$a+1;$i<$b;++$i) {
            if ($this->id($i)===T_FUNCTION && $this->s($i+1)==='boot') {
                $j=$i+2; $this->expect($j,'('); $j=$this->pairs[$j-1]+1;
                while (!in_array($this->s($j),['{',';'],true)) ++$j;
                if ($this->s($j)==='{') $boots[]=[$j,$this->pairs[$j]];
            }
            if (isset($this->pairs[$i]) && in_array($this->s($i),['(','[','{'],true)) $i=$this->pairs[$i];
        }
        if (count($boots)!==1) throw new LogicException('provider-boot');
        [$a,$b]=$boots[0]; $out=[]; $statementStart=true;
        for ($i=$a+1;$i<$b;++$i) {
            if ($statementStart && $this->s($i)==='$this') { $w=$this->statement($i,$provider); if ($w!==null) $out[]=$w; }
            if ($this->s($i)===';') { $statementStart=true; continue; }
            if (isset($this->pairs[$i]) && in_array($this->s($i),['(','[','{'],true)) { $brace=$this->s($i)==='{'; $i=$this->pairs[$i]; if ($brace) $statementStart=true; continue; }
            $statementStart=false;
        }
        return $out;
    }
    public function exact(string $provider,string $id,string $reader): array
    {
        $matches=array_values(array_filter($this->extract($provider),fn($w)=>$w['registrar']==='Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar' && $w['id']===$id));
        if (count($matches)!==1) throw new LogicException('witness-count');
        if ($matches[0]['readerClass']!==$reader) throw new LogicException('reader-mismatch');
        return $matches[0];
    }
    public static function bind(array $w,Closure $factory,string $path,string $sha): void
    {
        $r=new ReflectionFunction($factory);
        if (realpath($r->getFileName() ?: '')!==realpath($path) || $sha!==hash_file('sha256',$path)) throw new LogicException('reflection-source');
        if ($r->getStartLine()!==$w['factory']['line'] || $r->getEndLine()!==$w['factory']['endLine']) throw new LogicException('reflection-span');
    }
}
