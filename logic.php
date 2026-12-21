<?php

function tagshift_split_tags($value)
{
    $seen = [];
    $out = [];
    foreach (preg_split('/[,;|]/', (string) $value) as $part) {
        $tag = trim($part);
        if ($tag === '') {
            continue;
        }
        $key = strtolower($tag);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = substr($tag, 0, 40);
        if (count($out) >= 16) {
            break;
        }
    }
    return $out;
}

function tagshift_num_or_null($value)
{
    if ($value === null || $value === '') {
        return null;
    }
    if (!is_numeric($value)) {
        return null;
    }
    $n = (float) $value;
    if ($n < 0) {
        return null;
    }
    return round($n, 3);
}

function tagshift_safe_segment($value)
{
    $cleaned = trim(preg_replace('/\s+/', ' ', str_replace(['\\', '/', "\0"], ' ', (string) $value)));
    if ($cleaned === '' || $cleaned === '.' || $cleaned === '..') {
        return 'untitled';
    }
    return substr($cleaned, 0, 180);
}

function tagshift_render($template, $torrent, $mode)
{
    $name = isset($torrent['name']) ? $torrent['name'] : '';
    $tags = (isset($torrent['tags']) && is_array($torrent['tags']) && count($torrent['tags'])) ? $torrent['tags'] : ['untagged'];
    $year = 'unknown';
    if (preg_match('/\b(?:19|20)\d{2}\b/', $name, $m)) {
        $year = $m[0];
    }
    $seg = function ($value) use ($mode) {
        return $mode === 'path' ? tagshift_safe_segment($value) : $value;
    };
    $out = preg_replace_callback('/\{tag:([^}]+)\}/i', function ($match) use ($torrent, $seg) {
        $opts = [];
        foreach (explode('|', $match[1]) as $part) {
            $part = strtolower(trim($part));
            if ($part !== '') {
                $opts[] = $part;
            }
        }
        $hit = null;
        foreach ($torrent['tags'] as $tag) {
            if (in_array(strtolower($tag), $opts, true)) {
                $hit = $tag;
                break;
            }
        }
        if ($hit === null) {
            $hit = count($opts) ? $opts[0] : 'other';
        }
        return $seg($hit);
    }, (string) $template);
    $tokens = [
        '{name}' => $seg($name),
        '{label}' => $seg($tags[0]),
        '{status}' => isset($torrent['status']) ? $torrent['status'] : '',
        '{ratio}' => number_format((float) $torrent['ratio'], 2, '.', ''),
        '{year}' => $year,
        '{tags}' => $mode === 'path'
            ? implode('/', array_map('tagshift_safe_segment', $tags))
            : implode(', ', $tags),
        '{tag}' => $seg($tags[0]),
        '{tracker}' => $seg(!empty($torrent['tracker']) ? $torrent['tracker'] : 'tracker'),
    ];
    return strtr($out, $tokens);
}

function tagshift_path_allowed($path, $prefix)
{
    if (!is_string($path) || strlen($path) < 2 || strlen($path) > 400 || $path[0] !== '/') {
        return false;
    }
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '') {
            continue;
        }
        if ($part === '..' || strpos($part, "\0") !== false) {
            return false;
        }
        $parts[] = $part;
    }
    if (count($parts) < 2) {
        return false;
    }
    $prefix = rtrim((string) $prefix, '/');
    if ($prefix === '') {
        global $topDirectory;
        if (!empty($topDirectory)) {
            $prefix = rtrim((string) $topDirectory, '/');
        }
    }
    if ($prefix === '') {
        return true;
    }
    $norm = rtrim($path, '/');
    if ($norm !== $prefix && strpos($norm, $prefix . '/') !== 0) {
        return false;
    }
    $realPrefix = realpath($prefix);
    if ($realPrefix === false) {
        return false;
    }
    $realPrefix = rtrim($realPrefix, '/');
    $probe = $norm;
    while ($probe !== '' && $probe !== '/' && $probe !== '.') {
        if (file_exists($probe) || is_link($probe)) {
            $real = realpath($probe);
            if ($real === false) {
                return false;
            }
            $real = rtrim($real, '/');
            return $real === $realPrefix || strpos($real, $realPrefix . '/') === 0;
        }
        $next = dirname($probe);
        if ($next === $probe) {
            break;
        }
        $probe = $next;
    }
    return false;
}

function tagshift_is_single($torrent)
{
    if (isset($torrent['multi'])) {
        return empty($torrent['multi']);
    }
    $path = isset($torrent['path']) ? (string) $torrent['path'] : '';
    return $path !== '' && is_file($path);
}

function tagshift_file_name($torrent)
{
    $bits = array_values(array_filter(explode('/', isset($torrent['path']) ? (string) $torrent['path'] : ''), 'strlen'));
    if (count($bits)) {
        return $bits[count($bits) - 1];
    }
    return tagshift_safe_segment(isset($torrent['name']) ? $torrent['name'] : 'download');
}

function tagshift_same_place($torrent, $destination)
{
    if (tagshift_is_single($torrent)) {
        return tagshift_same_path(dirname((string) $torrent['path']), $destination);
    }
    return tagshift_same_path($destination, $torrent['path']);
}

function tagshift_single_directory_wrong($torrent, $rule)
{
    if ($rule['operation'] !== 'move' || !tagshift_is_single($torrent)) {
        return false;
    }
    $destination = rtrim(tagshift_destination($rule, $torrent), '/');
    $path = rtrim((string) $torrent['path'], '/');
    $dir = isset($torrent['directory']) ? rtrim((string) $torrent['directory'], '/') : '';
    $file = tagshift_file_name($torrent);
    $fileDest = $destination . '/' . $file;
    if (tagshift_same_path(dirname($path), $destination)) {
        return $dir !== '' && !tagshift_same_path($dir, $destination);
    }
    // A previous move stored the filename as the directory, so rTorrent
    // looks for file/file and the real file is one level up.
    if ($file !== '' && tagshift_same_path($path, $fileDest . '/' . $file)) {
        return true;
    }
    return $dir !== '' && tagshift_same_path($dir, $fileDest);
}

function tagshift_destination($rule, $torrent)
{
    $rendered = preg_replace('#/{2,}#', '/', tagshift_render(trim($rule['pathTemplate']), $torrent, 'path'));
    if (strpos($rule['pathTemplate'], '{name}') !== false) {
        return $rendered;
    }
    // A single file already lives inside the download directory. rTorrent
    // appends the filename itself, so the destination is the directory.
    // Appending it here makes rTorrent look for file/file and seeding stops.
    if (tagshift_is_single($torrent)) {
        return rtrim($rendered, '/');
    }
    $bits = array_values(array_filter(explode('/', isset($torrent['path']) ? $torrent['path'] : ''), 'strlen'));
    $base = count($bits) ? $bits[count($bits) - 1] : tagshift_safe_segment($torrent['name']);
    return rtrim($rendered, '/') . '/' . tagshift_safe_segment($base);
}

function tagshift_next_tags($rule, $torrent)
{
    if (trim($rule['setLabel']) !== '') {
        return tagshift_split_tags(tagshift_render($rule['setLabel'], $torrent, 'label'));
    }
    $remove = [];
    foreach ($rule['removeTags'] as $tag) {
        $remove[strtolower($tag)] = true;
    }
    $tags = [];
    foreach ($torrent['tags'] as $tag) {
        if (!isset($remove[strtolower($tag)])) {
            $tags[] = $tag;
        }
    }
    foreach ($rule['addTags'] as $add) {
        $add = trim($add);
        if ($add === '') {
            continue;
        }
        $found = false;
        foreach ($tags as $tag) {
            if (strtolower($tag) === strtolower($add)) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            $tags[] = $add;
        }
    }
    return $tags;
}

function tagshift_has_tag($tags, $wanted)
{
    $key = strtolower($wanted);
    foreach ($tags as $tag) {
        if (strtolower($tag) === $key) {
            return true;
        }
    }
    return false;
}

function tagshift_tags_match($mode, $needed, $have)
{
    $want = [];
    foreach ($needed as $tag) {
        $tag = trim($tag);
        if ($tag !== '') {
            $want[] = $tag;
        }
    }
    if (!count($want)) {
        return true;
    }
    if ($mode === 'all') {
        foreach ($want as $tag) {
            if (!tagshift_has_tag($have, $tag)) {
                return false;
            }
        }
        return true;
    }
    if ($mode === 'any') {
        foreach ($want as $tag) {
            if (tagshift_has_tag($have, $tag)) {
                return true;
            }
        }
        return false;
    }
    if (count($have) !== count($want)) {
        return false;
    }
    foreach ($want as $tag) {
        if (!tagshift_has_tag($have, $tag)) {
            return false;
        }
    }
    return true;
}

function tagshift_name_ok($pattern, $name)
{
    $pattern = trim((string) $pattern);
    if ($pattern === '') {
        return true;
    }
    if (preg_match('#^/(.+)/([a-z]*)$#i', $pattern, $m)) {
        $flags = (strpos($m[2], 'i') !== false) ? 'i' : '';
        $re = '/' . $m[1] . '/' . $flags . 'u';
        $ok = @preg_match($re, $name);
        return $ok === 1;
    }
    return stripos($name, $pattern) !== false;
}

function tagshift_same_path($a, $b)
{
    return rtrim((string) $a, '/') === rtrim((string) $b, '/');
}

function tagshift_judge($torrent, $rule, $prefix)
{
    if (empty($rule['enabled'])) {
        return ['kind' => 'no'];
    }
    $done = isset($torrent['doneRuleIds']) ? $torrent['doneRuleIds'] : [];
    if (!empty($rule['onlyOnce']) && in_array($rule['id'], $done, true) && !tagshift_single_directory_wrong($torrent, $rule)) {
        return ['kind' => 'no'];
    }
    if (count($rule['statuses']) && !in_array($torrent['status'], $rule['statuses'], true)) {
        return ['kind' => 'no'];
    }
    if (!tagshift_tags_match($rule['tagMode'], $rule['tags'], $torrent['tags'])) {
        return ['kind' => 'no'];
    }
    foreach ($rule['excludeTags'] as $tag) {
        if (tagshift_has_tag($torrent['tags'], $tag)) {
            return ['kind' => 'no'];
        }
    }
    if (!tagshift_name_ok($rule['nameContains'], $torrent['name'])) {
        return ['kind' => 'no'];
    }
    $trackerNeed = trim($rule['trackerContains']);
    if ($trackerNeed !== '' && stripos((string) $torrent['tracker'], $trackerNeed) === false) {
        return ['kind' => 'no'];
    }
    if ($rule['minRatio'] !== null && (float) $torrent['ratio'] < (float) $rule['minRatio']) {
        return ['kind' => 'no'];
    }
    if ($rule['maxRatio'] !== null && (float) $torrent['ratio'] > (float) $rule['maxRatio']) {
        return ['kind' => 'no'];
    }
    if ($rule['minSeedHours'] !== null && (float) $torrent['seedHours'] < (float) $rule['minSeedHours']) {
        return ['kind' => 'no'];
    }

    $tags = tagshift_next_tags($rule, $torrent);
    $status = !empty($rule['stopAfter']) ? 'stopped' : $torrent['status'];
    $mark = !empty($rule['onlyOnce']) ? ' Marked once (' . $rule['id'] . ').' : '';

    if ($rule['operation'] === 'label') {
        $shown = count($tags) ? implode(', ', $tags) : '(no tags)';
        return [
            'kind' => 'act',
            'destination' => null,
            'tags' => $tags,
            'status' => $status,
            'detail' => 'Relabel "' . $torrent['name'] . '" → ' . $shown . '.' . (!empty($rule['stopAfter']) ? ' Stop.' : '') . $mark,
        ];
    }

    $destination = tagshift_destination($rule, $torrent);
    if (!tagshift_path_allowed($destination, $prefix)) {
        return [
            'kind' => 'skip',
            'remember' => false,
            'reason' => $rule['name'] . ': refused "' . $destination . '". Paths must be absolute, stay under the prefix, and cannot contain ..',
        ];
    }
    if ($rule['operation'] === 'move' && tagshift_same_place($torrent, $destination)) {
        if (!tagshift_single_directory_wrong($torrent, $rule)) {
            return [
                'kind' => 'skip',
                'remember' => true,
                'reason' => $rule['name'] . ': "' . $torrent['name'] . '" is already at ' . $destination,
            ];
        }
    }
    if ($rule['operation'] !== 'move' && !empty($torrent['linkPath']) && tagshift_same_path($torrent['linkPath'], $destination)) {
        return [
            'kind' => 'skip',
            'remember' => true,
            'reason' => $rule['name'] . ': "' . $torrent['name'] . '" is already linked at ' . $destination,
        ];
    }
    $verbs = ['copy' => 'Copy', 'hardlink' => 'Hardlink', 'softlink' => 'Symlink', 'move' => 'Move'];
    $verb = isset($verbs[$rule['operation']]) ? $verbs[$rule['operation']] : 'Move';
    if ($rule['operation'] === 'move') {
        if (tagshift_is_single($torrent)) {
            $detail = 'Move "' . $torrent['name'] . '" into ' . $destination . ' (single file; rTorrent directory stays the folder).' . (!empty($rule['stopAfter']) ? ' Stop.' : '') . $mark;
        } else {
            $detail = 'Move "' . $torrent['name'] . '" → ' . $destination . (!empty($rule['stopAfter']) ? ' and stop' : '') . '.' . $mark;
        }
    } else {
        $detail = $verb . ' "' . $torrent['name'] . '" → ' . $destination . '. rTorrent keeps ' . $torrent['path'] . '.' . (!empty($rule['stopAfter']) ? ' Stop.' : '') . $mark;
    }
    return [
        'kind' => 'act',
        'destination' => $destination,
        'tags' => $tags,
        'status' => $status,
        'detail' => $detail,
    ];
}

function tagshift_as_bool($value, $fallback)
{
    if (is_bool($value)) {
        return $value;
    }
    if ($value === 1 || $value === '1' || $value === 'true') {
        return true;
    }
    if ($value === 0 || $value === '0' || $value === 'false') {
        return false;
    }
    return $fallback;
}

function tagshift_as_tags($value)
{
    if (is_array($value)) {
        return tagshift_split_tags(implode(',', $value));
    }
    if (is_string($value)) {
        return tagshift_split_tags($value);
    }
    return [];
}

function tagshift_decode_rules($value)
{
    if (!is_array($value)) {
        return [];
    }
    // The settings box accepts either a rules array or a whole rules.json
    // object ({ "enabled", "interval", "rules": [ ... ] }).
    if (isset($value["rules"]) && is_array($value["rules"]) && !isset($value["operation"])) {
        return tagshift_sanitize_rules($value["rules"]);
    }
    return tagshift_sanitize_rules($value);
}

function tagshift_sanitize_rules($value)
{
    if (!is_array($value)) {
        return [];
    }
    $ops = ['move' => true, 'copy' => true, 'hardlink' => true, 'softlink' => true, 'label' => true];
    $modes = ['all' => true, 'any' => true, 'exact' => true];
    $statuses = [
        'downloading' => true, 'seeding' => true, 'finished' => true, 'paused' => true,
        'stopped' => true, 'hashing' => true, 'error' => true,
    ];
    $out = [];
    $i = 0;
    foreach ($value as $raw) {
        if (!is_array($raw)) {
            continue;
        }
        $operation = isset($raw['operation']) ? substr((string) $raw['operation'], 0, 20) : '';
        if (!isset($ops[$operation])) {
            continue;
        }
        $mode = isset($raw['tagMode']) ? (string) $raw['tagMode'] : 'all';
        $stat = [];
        if (isset($raw['statuses']) && is_array($raw['statuses'])) {
            foreach ($raw['statuses'] as $status) {
                $status = (string) $status;
                if (isset($statuses[$status])) {
                    $stat[] = $status;
                }
            }
        }
        $id = isset($raw['id']) ? substr((string) $raw['id'], 0, 40) : '';
        $name = isset($raw['name']) ? substr((string) $raw['name'], 0, 80) : '';
        $out[] = [
            'id' => $id !== '' ? $id : ('r' . $i),
            'name' => $name !== '' ? $name : ('Rule ' . ($i + 1)),
            'enabled' => tagshift_as_bool(isset($raw['enabled']) ? $raw['enabled'] : true, true),
            'statuses' => $stat,
            'tags' => tagshift_as_tags(isset($raw['tags']) ? $raw['tags'] : []),
            'tagMode' => isset($modes[$mode]) ? $mode : 'all',
            'excludeTags' => tagshift_as_tags(isset($raw['excludeTags']) ? $raw['excludeTags'] : []),
            'nameContains' => isset($raw['nameContains']) ? substr((string) $raw['nameContains'], 0, 80) : '',
            'trackerContains' => isset($raw['trackerContains']) ? substr((string) $raw['trackerContains'], 0, 80) : '',
            'minRatio' => tagshift_num_or_null(isset($raw['minRatio']) ? $raw['minRatio'] : null),
            'maxRatio' => tagshift_num_or_null(isset($raw['maxRatio']) ? $raw['maxRatio'] : null),
            'minSeedHours' => tagshift_num_or_null(isset($raw['minSeedHours']) ? $raw['minSeedHours'] : null),
            'operation' => $operation,
            'pathTemplate' => isset($raw['pathTemplate']) ? substr((string) $raw['pathTemplate'], 0, 300) : '',
            'setLabel' => isset($raw['setLabel']) ? substr((string) $raw['setLabel'], 0, 200) : '',
            'addTags' => tagshift_as_tags(isset($raw['addTags']) ? $raw['addTags'] : []),
            'removeTags' => tagshift_as_tags(isset($raw['removeTags']) ? $raw['removeTags'] : []),
            'stopAfter' => tagshift_as_bool(isset($raw['stopAfter']) ? $raw['stopAfter'] : false, false),
            'onlyOnce' => tagshift_as_bool(isset($raw['onlyOnce']) ? $raw['onlyOnce'] : true, true),
            'stopRules' => tagshift_as_bool(isset($raw['stopRules']) ? $raw['stopRules'] : true, true),
        ];
        $i++;
        if (count($out) >= 40) {
            break;
        }
    }
    return $out;
}

function tagshift_status_of($row)
{
    if ((int) $row['hashing'] > 0) {
        return 'hashing';
    }
    $msg = (string) $row['message'];
    $trackerMsg = stripos($msg, 'Tracker:') === 0;
    if (!$trackerMsg && $msg !== '') {
        if (stripos($msg, 'unregistered') !== false || stripos($msg, 'not registered') !== false || preg_match('/\berror\b/i', $msg)) {
            return 'error';
        }
    }
    $complete = (int) $row['complete'] === 1;
    $open = (int) $row['is_open'] === 1;
    $active = (int) $row['is_active'] === 1;
    if ($complete && $open && $active) {
        return 'seeding';
    }
    if ($complete) {
        return 'finished';
    }
    if ($open && $active) {
        return 'downloading';
    }
    if ($open) {
        return 'paused';
    }
    return 'stopped';
}

function tagshift_copy_tree($src, $dst, $mode, &$fellBack)
{
    if (is_link($src) || is_file($src)) {
        $parent = dirname($dst);
        if (!is_dir($parent) && !mkdir($parent, 0775, true)) {
            return false;
        }
        if ($mode === 'copy') {
            return copy($src, $dst);
        }
        if ($mode === 'hardlink') {
            if (@link($src, $dst)) {
                return true;
            }
            $fellBack = true;
            return copy($src, $dst);
        }
        if ($mode === 'softlink') {
            return symlink($src, $dst);
        }
        return false;
    }
    if (!is_dir($src)) {
        return false;
    }
    if ($mode === 'softlink') {
        $parent = dirname($dst);
        if (!is_dir($parent) && !mkdir($parent, 0775, true)) {
            return false;
        }
        return symlink($src, $dst);
    }
    if (!is_dir($dst) && !mkdir($dst, 0775, true)) {
        return false;
    }
    $items = scandir($src);
    if ($items === false) {
        return false;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        if (!tagshift_copy_tree($src . '/' . $item, $dst . '/' . $item, $mode, $fellBack)) {
            return false;
        }
    }
    return true;
}

function tagshift_delete_tree($path)
{
    if (is_link($path) || is_file($path)) {
        return unlink($path);
    }
    if (!is_dir($path)) {
        return true;
    }
    $items = scandir($path);
    if ($items === false) {
        return false;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        if (!tagshift_delete_tree($path . '/' . $item)) {
            return false;
        }
    }
    return rmdir($path);
}

function tagshift_ensure_dir($dir)
{
    if (is_dir($dir)) {
        return true;
    }
    return @mkdir($dir, 0775, true);
}

function tagshift_place_data($src, $dst)
{
    $parent = dirname($dst);
    if (!tagshift_ensure_dir($parent)) {
        return false;
    }
    if (@rename($src, $dst)) {
        return "renamed";
    }
    $fellBack = false;
    if (!tagshift_copy_tree($src, $dst, "copy", $fellBack)) {
        return false;
    }
    if (!file_exists($dst)) {
        return false;
    }
    return "copied";
}
