<?php

/*
 * Load Composer's autoloader, then the website's functions.inc.php, which registers the autoloader
 * for its classes (Log, Database…) in includes/. Composer used to load functions.inc.php itself,
 * through a "files" autoload entry, but that broke installing this package elsewhere (in
 * rs-machine), where includes/ isn't part of it.
 */

require_once __DIR__ . '/../includes/vendor/autoload.php';
require_once __DIR__ . '/../includes/functions.inc.php';
