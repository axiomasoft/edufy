<?php
namespace PeerSourceFixture;
use Illuminate\Container\BoundMethod as ImportedBoundMethod;
function direct($container,$callback){return ImportedBoundMethod::call($container,$callback);}
function unrelated(){return ImportedBoundMethod::getCallReflector('fixture');}
