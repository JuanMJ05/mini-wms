<?php

declare(strict_types=1);

use MiniWms\Support\LockFile;

// Started by LockFileTest with the path of a lock file: takes the lock, says whether it got it and
// holds it until its input closes.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$lock = LockFile::acquire($argv[1]);
echo $lock === null ? "busy\n" : "locked\n";
fgets(STDIN);
