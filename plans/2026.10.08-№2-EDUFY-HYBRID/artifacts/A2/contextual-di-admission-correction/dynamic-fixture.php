<?php
function bounded($app,$callback,$class,$method){return $class::$method($app,$callback);}
