<?php

require_once(dirname(__FILE__) . "/logic.php");

if (!defined("TAGSHIFT_LOGIC_ONLY")) {
    require_once(dirname(__FILE__) . "/../../php/cache.php");
    require_once(dirname(__FILE__) . "/../../php/utility/json.php");
    require_once(dirname(__FILE__) . "/../../php/settings.php");
    if (!isset($tagshift_interval)) {
        eval(FileUtil::getPluginConf("tagshift"));
    }
}

if (!isset($tagshift_interval)) {
    $tagshift_interval = 60;
}
if (!isset($tagshift_debug)) {
    $tagshift_debug = false;
}
if (!isset($tagshift_path_prefix)) {
    $tagshift_path_prefix = "";
}

function tagshift_read_bundle()
{
    $fallback = ["enabled" => true, "interval" => (int) $GLOBALS["tagshift_interval"], "rules" => []];
    $path = dirname(__FILE__) . "/rules.json";
    if (!is_readable($path)) {
        return $fallback;
    }
    $data = json_decode(file_get_contents($path), true);
    if (!is_array($data)) {
        return $fallback;
    }
    $rules = [];
    if (isset($data["rules"]) && is_array($data["rules"])) {
        $rules = $data["rules"];
    }
    $interval = isset($data["interval"]) ? (int) $data["interval"] : $fallback["interval"];
    return [
        "enabled" => !array_key_exists("enabled", $data) || tagshift_as_bool($data["enabled"], true),
        "interval" => $interval,
        "rules" => tagshift_sanitize_rules($rules),
    ];
}

class rTagShift
{
    public $hash = "tagshift.dat";
    public $enabled = true;
    public $interval = 60;
    public $rules = [];
    public $scheduleError = "";

    // One object and one rCache for this process. A second instance of the
    // same cache key does not share the load stamp, so a later store can
    // miss the copy the browser already saved.
    private static $instance = null;
    private static $cache = null;

    public static function load()
    {
        if (self::$instance instanceof self && self::$cache instanceof rCache) {
            return self::$instance;
        }
        $bundle = tagshift_read_bundle();
        self::$cache = new rCache();
        $obj = new self();
        $obj->enabled = $bundle["enabled"];
        $obj->interval = $bundle["interval"];
        $obj->rules = $bundle["rules"];
        $loaded = self::$cache->get($obj);
        if ($loaded && !($obj instanceof self)) {
            $obj = new self();
            $obj->enabled = $bundle["enabled"];
            $obj->interval = $bundle["interval"];
            $obj->rules = $bundle["rules"];
        }
        if (!is_array($obj->rules)) {
            $obj->rules = [];
        }
        $obj->rules = tagshift_sanitize_rules($obj->rules);
        $obj->interval = max(15, min(86400, (int) $obj->interval));
        $obj->enabled = tagshift_as_bool($obj->enabled, true);
        self::$instance = $obj;
        return self::$instance;
    }

    public function store()
    {
        if (!(self::$cache instanceof rCache)) {
            self::$cache = new rCache();
        }
        self::$instance = $this;
        return self::$cache->set($this);
    }

    public function setHandlers()
    {
        $this->scheduleError = "";
        try {
            global $theSettings;
            if (!isset($theSettings) || !is_object($theSettings)) {
                $theSettings = rTorrentSettings::get();
            }
            $script = dirname(__FILE__) . "/scan.php";
            $shell = getCmd("execute") . "={sh,-c," . escapeshellarg(Utility::getPHP()) . " " . escapeshellarg($script) . " " . escapeshellarg(User::getUser()) . " & exit 0}";
            $seconds = max(15, (int) $this->interval);
            if ($this->enabled) {
                // getAlignedScheduleCommand is seconds and only exists on
                // ruTorrent master after 5.2. Released builds have
                // getAbsScheduleCommand (seconds) or getScheduleCommand (minutes).
                if (method_exists($theSettings, "getAlignedScheduleCommand")) {
                    $cmd = $theSettings->getAlignedScheduleCommand("tagshift", $seconds, $shell);
                } elseif (method_exists($theSettings, "getAbsScheduleCommand")) {
                    $cmd = $theSettings->getAbsScheduleCommand("tagshift", $seconds, $shell);
                } else {
                    $cmd = $theSettings->getScheduleCommand("tagshift", max(1, (int) round($seconds / 60)), $shell);
                }
            } else {
                $cmd = $theSettings->getRemoveScheduleCommand("tagshift");
            }
            $req = new rXMLRPCRequest($cmd);
            if (method_exists($req, "success")) {
                $ok = $req->success();
            } else {
                $ok = $req->run() && empty($req->fault);
            }
            if (!$ok && !$this->enabled) {
                return true;
            }
            if (!$ok) {
                $why = (isset($req->faultString) && $req->faultString !== "") ? $req->faultString : "rTorrent did not accept the schedule.";
                $this->scheduleError = $why;
                return false;
            }
            return true;
        } catch (Throwable $e) {
            $this->scheduleError = $e->getMessage();
            return false;
        }
    }
}

function tagshift_js($value)
{
    return JSON::jsValue($value);
}

function tagshift_json($value)
{
    $encoded = JSON::safeEncode($value);
    return ($encoded === false) ? "null" : $encoded;
}

function tagshift_multicall($withExtras)
{
    $fields = [
        getCmd("d.hash="),
        getCmd("d.name="),
        getCmd("d.base_path="),
        getCmd("d.custom1="),
        getCmd("d.complete="),
        getCmd("d.is_open="),
        getCmd("d.is_active="),
        getCmd("d.hashing="),
        getCmd("d.message="),
        getCmd("d.ratio="),
        getCmd("d.size_bytes="),
        getCmd("d.base_filename="),
        getCmd("d.is_multi_file="),
        getCmd("d.directory="),
    ];
    if ($withExtras) {
        $fields[] = getCmd("d.timestamp.finished=");
        $fields[] = getCmd("d.custom=") . "tagshift_done";
    }
    $req = new rXMLRPCRequest(new rXMLRPCCommand("d.multicall2", array_merge(["", "default"], $fields)));
    if ($req->success()) {
        return [$req->val, count($fields), $withExtras];
    }
    $req = new rXMLRPCRequest(new rXMLRPCCommand("d.multicall", array_merge(["default"], $fields)));
    if ($req->success()) {
        return [$req->val, count($fields), $withExtras];
    }
    return null;
}

function tagshift_tracker_blob($hash)
{
    $req = new rXMLRPCRequest(new rXMLRPCCommand("t.multicall", [$hash, "", getCmd("t.url=")]));
    if (!$req->success() || !is_array($req->val)) {
        return "";
    }
    $hosts = [];
    foreach ($req->val as $url) {
        $host = parse_url($url, PHP_URL_HOST);
        $hosts[] = $host ? $host : $url;
    }
    return implode(" ", $hosts);
}

function tagshift_rpc_text($value)
{
    $value = (string) $value;
    if (class_exists("rXMLRPCRequest") && method_exists("rXMLRPCRequest", "unescapeValue")) {
        $value = rXMLRPCRequest::unescapeValue($value);
    }
    return $value;
}

function tagshift_label_text($value)
{
    return rawurldecode(tagshift_rpc_text($value));
}

function tagshift_label_store($tags)
{
    return rawurlencode(implode(", ", $tags));
}

function tagshift_point_torrent($hash, $directory, $directoryBase)
{
    return tagshift_rpc([
        new rXMLRPCCommand("d.directory.set", [$hash, $directory]),
        new rXMLRPCCommand("d.directory_base.set", [$hash, $directoryBase]),
    ]);
}

function tagshift_disabled_by_ini()
{
    $enabled = null;
    $files = [dirname(__FILE__) . "/../../conf/plugins.ini"];
    if (class_exists("FileUtil")) {
        $files[] = rtrim(FileUtil::getSettingsPath(), "/") . "/plugins.ini";
    }
    foreach ($files as $file) {
        if (!is_readable($file)) {
            continue;
        }
        $ini = @parse_ini_file($file, true, INI_SCANNER_RAW);
        if (!is_array($ini) || !isset($ini["tagshift"]) || !is_array($ini["tagshift"]) || !array_key_exists("enabled", $ini["tagshift"])) {
            continue;
        }
        $enabled = strtolower(trim((string) $ini["tagshift"]["enabled"]));
    }
    return $enabled === "no" || $enabled === "off" || $enabled === "false" || $enabled === "0" || $enabled === "";
}

function tagshift_rpc($commands)
{
    $req = new rXMLRPCRequest();
    foreach ($commands as $command) {
        $req->addCommand($command);
    }
    return $req->success();
}

function tagshift_finish_move($hash, $src, $dst, $directory, $directoryBase, $wasActive, $rule, $torrentName, &$lines)
{
    $parent = dirname($dst);
    if (!tagshift_ensure_dir($parent) || !is_writable($parent)) {
        $lines[] = $rule["name"] . ': could not create "' . $parent . '"';
        return false;
    }
    if (file_exists($dst) && !tagshift_same_path($src, $dst)) {
        $lines[] = $rule["name"] . ': destination already exists, left "' . $torrentName . '" at ' . $src;
        return false;
    }
    $moving = !tagshift_same_path($src, $dst);
    if (!tagshift_rpc([new rXMLRPCCommand("d.stop", $hash), new rXMLRPCCommand("d.close", $hash)])) {
        $lines[] = $rule["name"] . ': could not close "' . $torrentName . '"';
        return false;
    }
    $how = "same";
    if ($moving) {
        $how = tagshift_place_data($src, $dst);
        if ($how === false) {
            $lines[] = $rule["name"] . ': move failed for "' . $torrentName . '"';
            if ($wasActive) {
                tagshift_rpc([new rXMLRPCCommand("d.start", $hash)]);
            }
            return false;
        }
    }
    if (!tagshift_point_torrent($hash, $directory, $directoryBase)) {
        $lines[] = $rule["name"] . ': rTorrent rejected the new directory for "' . $torrentName . '"';
        if ($wasActive && $how !== "renamed") {
            tagshift_rpc([new rXMLRPCCommand("d.start", $hash)]);
        }
        return false;
    }
    if ($how === "copied" && !tagshift_delete_tree($src)) {
        $lines[] = $rule["name"] . ': rTorrent is using the copy, but the original could not be fully removed';
    }
    return true;
}

function tagshift_apply($row, $rule, $verdict, &$lines)
{
    $hash = $row["hash"];
    $op = $rule["operation"];
    $wasActive = !empty($row["is_active"]);
    $commands = [];

    if ($op !== "label") {
        $src = $row["path"];
        $dest = $verdict["destination"];
        $single = tagshift_is_single($row);
        $target = $dest;
        $directory = dirname($dest);
        $directoryBase = $dest;
        if ($single) {
            $directory = rtrim($dest, "/");
            $directoryBase = $directory;
            $target = $directory . "/" . tagshift_file_name($row);
            if ($src === "" || !file_exists($src)) {
                if (is_file($target)) {
                    $src = $target;
                } else {
                    $lines[] = $rule["name"] . ': missing files for "' . $row["name"] . '"';
                    return false;
                }
            }
        } elseif ($src === "" || !file_exists($src)) {
            $lines[] = $rule["name"] . ': missing files for "' . $row["name"] . '"';
            return false;
        }
        if ($op === "move") {
            if (!tagshift_finish_move($hash, $src, $target, $directory, $directoryBase, $wasActive, $rule, $row["name"], $lines)) {
                return false;
            }
            $placed = true;
        } else {
            $parent = dirname($target);
            if (!tagshift_ensure_dir($parent) || !is_writable($parent)) {
                $lines[] = $rule["name"] . ': could not create "' . $parent . '"';
                return false;
            }
            if (file_exists($target)) {
                $lines[] = $rule["name"] . ': destination already exists, left "' . $row["name"] . '" at ' . $src;
                return false;
            }
            $fellBack = false;
            if (!tagshift_copy_tree($src, $target, $op, $fellBack)) {
                $lines[] = $rule["name"] . ': ' . $op . ' failed for "' . $row["name"] . '"';
                return false;
            }
            if ($fellBack) {
                $lines[] = $rule["name"] . ': hardlink failed, copied "' . $row["name"] . '" instead';
            }
            $placed = true;
        }
    } else {
        $placed = true;
    }

    $commands[] = new rXMLRPCCommand("d.custom1.set", [$hash, tagshift_label_store($verdict["tags"])]);
    if (!empty($rule["onlyOnce"])) {
        $done = $row["doneRuleIds"];
        $done[] = $rule["id"];
        $done = array_values(array_unique($done));
        if (strlen(implode(",", $done)) > 500) {
            $done = array_slice($done, -12);
        }
        $commands[] = new rXMLRPCCommand("d.custom.set", [$hash, "tagshift_done", implode(",", $done)]);
    }
    if ($placed && $op === "move") {
        if (empty($rule["stopAfter"]) && $wasActive) {
            $commands[] = new rXMLRPCCommand("d.start", $hash);
        }
    } elseif ($placed && !empty($rule["stopAfter"]) && $wasActive) {
        $commands[] = new rXMLRPCCommand("d.stop", $hash);
        $commands[] = new rXMLRPCCommand("d.close", $hash);
    }
    $commands[] = new rXMLRPCCommand("d.save_full_session", $hash);
    if (!tagshift_rpc($commands)) {
        $lines[] = $rule["name"] . ': rTorrent rejected the update for "' . $row["name"] . '"';
        return false;
    }
    if ($placed) {
        $lines[] = $verdict["detail"];
    }
    return true;
}

function tagshift_run()
{
    global $tagshift_debug, $tagshift_path_prefix;
    $user = class_exists("User") ? User::getUser() : "default";
    $lockPath = sys_get_temp_dir() . "/tagshift-" . md5($user) . ".lock";
    $lock = @fopen($lockPath, "c");
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        if ($lock) {
            fclose($lock);
        }
        return ["Another TagShift sweep is already running."];
    }

    $lines = [];
    if (tagshift_disabled_by_ini()) {
        $lines[] = "TagShift is disabled in plugins.ini.";
        flock($lock, LOCK_UN);
        fclose($lock);
        return $lines;
    }
    $plugin = rTagShift::load();
    if (!$plugin->enabled) {
        $lines[] = "TagShift is disabled.";
    } elseif (!count($plugin->rules)) {
        $lines[] = "No rules saved.";
    } else {
        $pulled = tagshift_multicall(true);
        if ($pulled === null) {
            $pulled = tagshift_multicall(false);
        }
        if ($pulled === null) {
            $lines[] = "Could not read the torrent list from rTorrent.";
        } else {
            list($vals, $width, $extras) = $pulled;
            if (!is_array($vals)) {
                $vals = [];
            }
            $needTracker = false;
            foreach ($plugin->rules as $rule) {
                if (!empty($rule["enabled"]) && trim($rule["trackerContains"]) !== "") {
                    $needTracker = true;
                    break;
                }
            }
            $acted = 0;
            $now = time();
            for ($i = 0; $i + $width <= count($vals); $i += $width) {
                $finishedAt = ($extras) ? (int) $vals[$i + 14] : 0;
                $doneRaw = ($extras) ? (string) $vals[$i + 15] : "";
                $doneIds = [];
                foreach (explode(",", $doneRaw) as $part) {
                    $part = trim($part);
                    if ($part !== "") {
                        $doneIds[] = $part;
                    }
                }
                $row = [
                    "hash" => (string) $vals[$i],
                    "name" => tagshift_rpc_text($vals[$i + 1]),
                    "path" => tagshift_rpc_text($vals[$i + 2]),
                    "tags" => tagshift_split_tags(tagshift_label_text($vals[$i + 3])),
                    "complete" => (int) $vals[$i + 4],
                    "is_open" => (int) $vals[$i + 5],
                    "is_active" => (int) $vals[$i + 6],
                    "hashing" => (int) $vals[$i + 7],
                    "message" => (string) $vals[$i + 8],
                    "ratio" => ((float) $vals[$i + 9]) / 1000,
                    "seedHours" => ($finishedAt > 0 && $finishedAt <= $now) ? (($now - $finishedAt) / 3600) : 0,
                    "tracker" => "",
                    "linkPath" => "",
                    "doneRuleIds" => $doneIds,
                    "multi" => ((int) $vals[$i + 12]) === 1,
                    "directory" => tagshift_rpc_text($vals[$i + 13]),
                ];
                $row["status"] = tagshift_status_of($row);
                if ($needTracker) {
                    $row["tracker"] = tagshift_tracker_blob($row["hash"]);
                }
                foreach ($plugin->rules as $rule) {
                    $verdict = tagshift_judge($row, $rule, $tagshift_path_prefix);
                    if ($verdict["kind"] === "no") {
                        continue;
                    }
                    if ($verdict["kind"] === "skip") {
                        $lines[] = $verdict["reason"];
                        if (!empty($verdict["remember"]) && !empty($rule["onlyOnce"])) {
                            if (!in_array($rule["id"], $row["doneRuleIds"], true)) {
                                $row["doneRuleIds"][] = $rule["id"];
                                tagshift_rpc([new rXMLRPCCommand("d.custom.set", [
                                    $row["hash"],
                                    "tagshift_done",
                                    implode(",", $row["doneRuleIds"]),
                                ])]);
                            }
                        }
                        if (!empty($rule["stopRules"])) {
                            break;
                        }
                        continue;
                    }
                    $before = $row;
                    if (tagshift_apply($row, $rule, $verdict, $lines)) {
                        $acted++;
                        $row["tags"] = $verdict["tags"];
                        $row["status"] = $verdict["status"];
                        if ($rule["operation"] === "move") {
                            if (tagshift_is_single($before)) {
                                $row["path"] = rtrim($verdict["destination"], "/") . "/" . tagshift_file_name($before);
                                $row["directory"] = $verdict["destination"];
                            } else {
                                $row["path"] = $verdict["destination"];
                                $row["directory"] = dirname($verdict["destination"]);
                            }
                            $row["linkPath"] = "";
                        } elseif ($rule["operation"] !== "label") {
                            $row["linkPath"] = $verdict["destination"];
                        }
                        if (!empty($rule["stopAfter"])) {
                            $row["is_active"] = 0;
                        }
                        if (!empty($rule["onlyOnce"]) && !in_array($rule["id"], $row["doneRuleIds"], true)) {
                            $row["doneRuleIds"][] = $rule["id"];
                        }
                    } else {
                        $row = $before;
                    }
                    if (!empty($rule["stopRules"])) {
                        break;
                    }
                }
            }
            array_unshift($lines, $acted === 1 ? "Sweep finished. 1 torrent updated." : "Sweep finished. " . $acted . " torrents updated.");
        }
    }

    flock($lock, LOCK_UN);
    fclose($lock);
    if (!empty($tagshift_debug)) {
        foreach ($lines as $line) {
            error_log("tagshift: " . $line);
        }
    }
    if (count($lines) > 200) {
        $lines = array_slice($lines, 0, 200);
    }
    return $lines;
}
