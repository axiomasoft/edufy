<?php namespace SourceDIFixture;
            use Illuminate\Container\BoundMethod as Imported;
            use Foreign\Group\{Helper as Alias};
            #[\SensitiveParameter] class Local {
                #[\Override] public string $field;
                public function __construct(#[\SensitiveParameter] public string $name = 'default') {}
                #[\Override] public static function member() {}
            }
            function raw($app) { Imported::call($app, 'nothing'); }
            function reflect($app) { Imported::getCallReflector('nothing'); }
            function first() { return Local::member(...); }
            function arrayCallable() { return [Local::class, 'member']; }
            function unknown($class, $method, $object) { $class::$method(); Local::$method(); $object->$method(); return call_user_func([$class, $method]); }
            function field($class) { return $class::$field; }
            function dispatch($callback) { return forward_static_call($callback); }
            function register($app, $capture) { $app->singleton('synthetic.value', function ($app) use ($capture) { return $capture; }); }
            throw new \RuntimeException('Fixtures must never execute');
        