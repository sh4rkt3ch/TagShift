<?php

require_once(dirname(__FILE__) . "/tagshift.php");

$tagshift = rTagShift::load();
$scheduleOk = $tagshift->setHandlers();

$theSettings->registerPlugin($plugin["name"], $pInfo["perms"]);

$jResult .= "theWebUI.tagshift=" . json_encode(array(
    "enabled" => $tagshift->enabled ? 1 : 0,
    "interval" => $tagshift->interval,
    "rules" => $tagshift->rules,
    "scheduleOk" => $scheduleOk ? 1 : 0,
    "scheduleError" => $tagshift->scheduleError,
)) . ";";
