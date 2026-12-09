<?php

declare(strict_types=1);

use Edufy\Kernel\Support\ModulePath;

// SocKit compiles the service's surfaces even when only Messenger's providers are registered.
return require ModulePath::resolve(dirname(__DIR__, 3), 'Social/config/social.php');
