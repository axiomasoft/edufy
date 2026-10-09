<?php
declare(strict_types=1);
// Prototype API; no production release authority. Fresh parser results stay private.
final class CDAOwnSourceVerifier {
    private object $authority; private ?array $fresh=null;
    public function __construct(private readonly string $root){$this->authority=new stdClass;}
    public static function canonical(mixed $v):string{if(is_array($v)){if(!array_is_list($v))ksort($v);foreach($v as &$x)$x=json_decode(self::canonical($x),true);}return json_encode($v,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    public static function hash(mixed $v):string{return hash('sha256',self::canonical($v));}
    public static function selected(array $scan,string $role):array{return ['runtime'=>$role==='realtime'?'community':'notifications','role'=>$role,'revision'=>'prototype-v1','process'=>['di_admission'=>['audit_sha256'=>self::hash($scan),'recipe_sha256'=>self::hash($scan['registrations'])]],'records'=>[]];}
    public function verify_coverage(array $candidate,array $selected,?array $cache=null):array{
        $fresh=cdaScan($this->root,array_keys($candidate['files']));return $this->consume($candidate,$fresh,$selected,$cache,$this->authority);
    }
    public function verify_staged_gate(array $candidate,array $selectedByRole,?array $caches=null):array{
        $this->fresh=cdaScan($this->root,array_keys($candidate['files']));$result=[];
        try{foreach($selectedByRole as $role=>$selected){if($selected['role']!==$role)throw new CDADenied('staged role equality');$result[$role]=$this->consume($candidate,$this->fresh,$selected,$caches[$role]??null,$this->authority);}return$result;}finally{$this->fresh=null;}
    }
    public function reused_symbols(array $candidate,array $selected,?array $cache=null):array{return$this->verify_staged_gate($candidate,[$selected['role']=>$selected],$cache===null?null:[$selected['role']=>$cache]);}
    private function consume(array $candidate,array $fresh,array $selected,?array $cache,object $authority):array{
        if($authority!==$this->authority||$candidate!==$fresh)throw new CDADenied('staged exact parser/member equality');
        if(!in_array($selected['role'],['console','http','worker','scheduler','realtime'],true)||$selected['runtime']!==($selected['role']==='realtime'?'community':'notifications'))throw new CDADenied('selected role');
        $hash=self::hash($candidate);$pointer=$selected['process']['di_admission'];
        if($pointer!==['audit_sha256'=>$hash,'recipe_sha256'=>self::hash($fresh['registrations'])])throw new CDADenied('composition DI join');
        if($cache!==null && $cache!==['runtime'=>$selected['runtime'],'process'=>$selected['role'],'revision'=>$selected['revision'],'composition_sha256'=>self::hash($selected)])throw new CDADenied('cached selected identity');
        foreach($fresh['members'] as $m){
            if($m['static_class']===null||$m['member']===null)throw new CDADenied('unresolved static member unavailable');
            if($m['static_class']==='Illuminate\\Container\\BoundMethod' && $m['member']==='call'){
                if($m['path']!=='vendor/laravel/framework/src/Illuminate/Container/Container.php'||$m['enclosing_symbol']!=='Illuminate\\Container\\Container::call'||$m['sha256']!=='8bbfbc5955205f817106077355a493952e685bc376653236a7188f20ff634ea8'||$m['call_span']!==[20630,20694])throw new CDADenied('raw static BoundMethod::call unavailable');
            }
        }return ['audit_sha256'=>$hash,'selected_composition_sha256'=>self::hash($selected),'role'=>$selected['role'],'prototype_only'=>true];
    }
}
function cdaSourceCases(string $root,array $scan):array{
    $rows=[];$v=new CDAOwnSourceVerifier($root);$positivePaths=array_values(array_filter(array_keys($scan['files']),fn($p)=>!str_ends_with($p,'source-fixture.php')));$positive=cdaScan($root,$positivePaths);
    foreach(['console','http','worker','scheduler','realtime']as$role)foreach(['cold','cached']as$state)foreach(['verify_coverage','verify_staged_gate','reused_symbols']as$api){
        foreach([['raw',$scan],['controlled',$positive]]as[$kind,$data]){$selection=CDAOwnSourceVerifier::selected($data,$role);$cache=$state==='cold'?null:['runtime'=>$selection['runtime'],'process'=>$role,'revision'=>'prototype-v1','composition_sha256'=>CDAOwnSourceVerifier::hash($selection)];
            $run=fn()=>$api==='verify_staged_gate'?$v->$api($data,[$role=>$selection],$cache===null?null:[$role=>$cache]):$v->$api($data,$selection,$cache);
            $out=$kind==='raw'?deny($run):$run();$rows[]=['id'=>"$role.$state.$api.$kind",'result'=>$out,'source_execution'=>false,'classification_override'=>false];
        }
    }
    foreach(['query','dynamic','dynamic-member']as$name){$path=substr(__DIR__,strlen($root)+1).'/'.$name.'-fixture.php';$one=cdaScan($root,[$path]);$selection=CDAOwnSourceVerifier::selected($one,'console');$run=fn()=>$v->verify_coverage($one,$selection);$rows[]=['id'=>'isolated_member.'.$name,'result'=>$name==='query'?$run():deny($run)];}
    $forged=$scan;$forged['members']=array_values(array_filter($forged['members'],fn($m)=>$m['enclosing_symbol']!=='CDACorrectionFixture\\raw'));$sel=CDAOwnSourceVerifier::selected($forged,'console');$rows[]=['id'=>'self_rehashed_raw_member_omission','result'=>deny(fn()=>$v->verify_coverage($forged,$sel))];
    $selected=CDAOwnSourceVerifier::selected($positive,'console');
    $mut=$positive;$mut['members'][0]['member']='forged';$s=CDAOwnSourceVerifier::selected($mut,'console');$rows[]=['id'=>'self_rehashed_member_forgery','result'=>deny(fn()=>$v->verify_coverage($mut,$s))];
    $s=$selected;$s['process']['di_admission']['audit_sha256']=str_repeat('0',64);$rows[]=['id'=>'stale_composition_pointer','result'=>deny(fn()=>$v->verify_coverage($positive,$s))];
    $cache=['runtime'=>'notifications','process'=>'worker','revision'=>'prototype-v1','composition_sha256'=>CDAOwnSourceVerifier::hash($selected)];$rows[]=['id'=>'cached_role_mismatch','result'=>deny(fn()=>$v->verify_coverage($positive,$selected,$cache))];
    $bridge=array_values(array_filter($positive['members'],fn($m)=>$m['static_class']==='Illuminate\\Container\\BoundMethod'));
    $raw=array_values(array_filter($scan['members'],fn($m)=>str_ends_with($m['path'],'source-fixture.php')));
    if(count($bridge)!==1||count($raw)!==4||$raw[1]['member']!=='getCallReflector')throw new LogicException('exact member scanner');
    return ['cases'=>$rows,'case_count'=>count($rows),'bridge'=>$bridge,'raw_members'=>$raw,'production_source_gate'=>false,'attribute_index'=>$scan['attributes'],'fresh_scan_each_direct_call'=>true];
}
