<?php

// How often the schedule wakes scan.php, in seconds. The value saved in
// Settings → TagShift replaces this once the WebUI has been opened.
$tagshift_interval = 60;

// Append sweep lines to the PHP error log.
$tagshift_debug = false;

// Empty uses ruTorrent's $topDirectory. Set a directory to refuse
// destinations outside it. A symlink that resolves outside that directory
// is refused as well.
$tagshift_path_prefix = "";
