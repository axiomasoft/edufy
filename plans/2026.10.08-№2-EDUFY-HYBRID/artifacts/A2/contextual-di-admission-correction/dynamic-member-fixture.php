<?php
function bounded($app,$callback,$class,$method){return \Illuminate\Container\BoundMethod::$method($app,$callback);}
