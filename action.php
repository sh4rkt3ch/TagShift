<?php

require_once(dirname(__FILE__) . "/../../php/utility/json.php");
require_once(dirname(__FILE__) . "/../../php/cache.php");
require_once(dirname(__FILE__) . "/tagshift.php");

function tagshift_input_pairs($raw)
{
    if ($raw === false || $raw === "") {
        $pairs = [];
        foreach ($_POST as $key => $value) {
            $pairs[] = $key . "=" . $value;
        }
        return $pairs;
    }
    return explode("&", $raw);
}

$action = "";
if (isset($_REQUEST["action"])) {
    $action = (string) $_REQUEST["action"];
}

// The settings dialog posts straight at action.php. "?action=settagshift"
// only picks the JavaScript stub; it is not part of the request URL, so
// $_REQUEST["action"] is empty and a guard on it used to drop the save.
$rawBody = file_get_contents("php://input");
if ($action === "" && isset($_SERVER["REQUEST_METHOD"]) && $_SERVER["REQUEST_METHOD"] === "POST" && $rawBody !== false && $rawBody !== "") {
    $action = "settagshift";
}

if ($action === "settagshift") {
    if (!isset($_SERVER["REQUEST_METHOD"]) || $_SERVER["REQUEST_METHOD"] !== "POST") {
        header("HTTP/1.1 405 Method Not Allowed");
        exit;
    }
    $pairs = tagshift_input_pairs($rawBody);
    $escaped = isset($pairs[0]) && $pairs[0] === "formEncoding=percent-v1";
    $enabled = false;
    $interval = 60;
    $rulesRaw = null;
    $seenEnabled = false;
    $seenInterval = false;
    $seenRules = false;
    foreach ($pairs as $pair) {
        $parts = explode("=", $pair, 2);
        if (!isset($parts[1])) {
            continue;
        }
        $value = $escaped ? rawurldecode($parts[1]) : $parts[1];
        if ($parts[0] === "enabled") {
            $seenEnabled = true;
            $enabled = $value === "1";
        } elseif ($parts[0] === "interval") {
            $seenInterval = true;
            $interval = (int) $value;
        } elseif ($parts[0] === "rules") {
            $seenRules = true;
            $rulesRaw = $value;
        }
    }
    if (!$seenEnabled || !$seenInterval || !$seenRules) {
        CachedEcho::send("noty(" . tagshift_js("TagShift: settings were not saved. enabled, interval, and rules are required.") . ",'error');", "application/javascript");
        exit;
    }
    if (strlen($rulesRaw) > 100000) {
        CachedEcho::send("noty(" . tagshift_js("TagShift: rules are too large") . ",'error');", "application/javascript");
        exit;
    }
    $decoded = json_decode($rulesRaw, true);
    if (!is_array($decoded)) {
        CachedEcho::send("noty(" . tagshift_js("TagShift: rules are not valid JSON") . ",'error');", "application/javascript");
        exit;
    }
    $rules = tagshift_decode_rules($decoded);
    $obj = rTagShift::load();
    $obj->enabled = $enabled;
    $obj->interval = max(15, min(86400, $interval));
    $obj->rules = $rules;
    if (!$obj->store()) {
        CachedEcho::send("noty(" . tagshift_js("TagShift could not write its settings file. Check that the ruTorrent settings directory is writable.") . ",'error');", "application/javascript");
        exit;
    }
    $ok = $obj->setHandlers();
    $js = "theWebUI.tagshift=" . tagshift_js([
        "enabled" => $obj->enabled ? 1 : 0,
        "interval" => $obj->interval,
        "rules" => $obj->rules,
        "scheduleOk" => $ok ? 1 : 0,
        "scheduleError" => $obj->scheduleError,
    ]) . ";";
    if ($ok) {
        $js .= "noty(" . tagshift_js("TagShift settings saved.") . ",'success');";
    } else {
        $why = $obj->scheduleError !== "" ? $obj->scheduleError : "rTorrent did not accept the schedule.";
        $js .= "noty(" . tagshift_js("TagShift settings saved, but the schedule did not register. " . $why) . ",'error');";
    }
    CachedEcho::send($js, "application/javascript");
    exit;
}

if ($action === "tagshiftrun") {
    if (!isset($_SERVER["REQUEST_METHOD"]) || $_SERVER["REQUEST_METHOD"] !== "POST") {
        header("HTTP/1.1 405 Method Not Allowed");
        exit;
    }
    @set_time_limit(0);
    $lines = tagshift_run();
    CachedEcho::send(tagshift_json(["ok" => true, "lines" => $lines]), "application/json");
    exit;
}
