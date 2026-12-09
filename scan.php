<?php

if (!chdir(dirname(__FILE__))) {
    exit(1);
}

if (isset($argv) && count($argv) > 1) {
    $_SERVER["REMOTE_USER"] = $argv[1];
}

@set_time_limit(0);
ignore_user_abort(true);

require_once(dirname(__FILE__) . "/../../php/cache.php");
require_once(dirname(__FILE__) . "/tagshift.php");
tagshift_run();
