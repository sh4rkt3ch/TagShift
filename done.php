<?php

if (!class_exists("rTorrentSettings")) {
    require_once(dirname(__FILE__) . "/../../php/settings.php");
}

$settings = rTorrentSettings::get();
$request = new rXMLRPCRequest($settings->getRemoveScheduleCommand("tagshift"));
if (method_exists($request, "success")) {
    $request->success();
} else {
    $request->run();
}
