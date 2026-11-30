<?php

require_once(dirname(__FILE__) . "/logic.php");

function expect($cond, $message)
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: " . $message . "\n");
        exit(1);
    }
}

$dune = array(
    "name" => "Dune.Part.Two.2024.2160p.REMUX",
    "status" => "finished",
    "tags" => array("movies", "4k", "remux"),
    "ratio" => 0.82,
    "path" => "/incoming/Dune.Part.Two.2024.2160p.REMUX",
    "seedHours" => 6,
    "tracker" => "passthepopcorn.me",
    "linkPath" => "",
    "doneRuleIds" => array(),
);
$rule = array(
    "id" => "r-4k",
    "name" => "4K films",
    "enabled" => true,
    "statuses" => array("finished"),
    "tags" => array("movies", "4k"),
    "tagMode" => "all",
    "excludeTags" => array(),
    "nameContains" => "",
    "trackerContains" => "",
    "minRatio" => null,
    "maxRatio" => null,
    "minSeedHours" => null,
    "operation" => "move",
    "pathTemplate" => "/media/movies/4k",
    "setLabel" => "",
    "addTags" => array(),
    "removeTags" => array(),
    "stopAfter" => false,
    "onlyOnce" => true,
    "stopRules" => true,
);

expect(tagshift_tags_match("all", array("movies", "4k"), array("movies")) === false, "all-of should fail");
$verdict = tagshift_judge($dune, $rule, "");
expect($verdict["kind"] === "act", "dune should move");
expect($verdict["destination"] === "/media/movies/4k/Dune.Part.Two.2024.2160p.REMUX", "destination " . $verdict["destination"]);

$rule["pathTemplate"] = "../secret/{name}";
$bad = tagshift_judge($dune, $rule, "");
expect($bad["kind"] === "skip", "dot-dot refused");

$rule["pathTemplate"] = "/media/movies/4k";
$dune["status"] = "downloading";
expect(tagshift_judge($dune, $rule, "")["kind"] === "no", "downloading does not match finished");

$prefixed = tagshift_judge(array_merge($dune, array("status" => "finished")), array_merge($rule, array("pathTemplate" => "/other/place")), "/media");
expect($prefixed["kind"] === "skip", "prefix locks the destination");

$hashing = tagshift_status_of(array("hashing" => 1, "message" => "", "complete" => 0, "is_open" => 1, "is_active" => 1));
expect($hashing === "hashing", "hashing wins");
$seeding = tagshift_status_of(array("hashing" => 0, "message" => "Tracker: ok", "complete" => 1, "is_open" => 1, "is_active" => 1));
expect($seeding === "seeding", "tracker announce is not an error");

$bundle = tagshift_decode_rules(array(
    "version" => 1,
    "enabled" => true,
    "interval" => 60,
    "rules" => array($rule),
));
expect(count($bundle) === 1 && $bundle[0]["id"] === "r-4k", "a rules.json object unwraps to its rules");
expect(count(tagshift_decode_rules(array($rule))) === 1, "a bare rules array still loads");

echo "ok\n";
