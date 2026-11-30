<?php

// How often the schedule wakes scan.php, in seconds. The value saved in
// Settings → TagShift replaces this once the WebUI has been opened.
$tagshift_interval = 60;

// Append sweep lines to the PHP error log.
$tagshift_debug = false;

// Leave empty to allow any absolute path the rTorrent user can write.
// Set to a directory (for example /media) to refuse destinations outside it.
$tagshift_path_prefix = "";
