# TagShift

ruTorrent plugin that checks the torrent list on a timer and moves, copies, hardlinks, symlinks, or relabels a torrent when its **status** and **tags** match a rule.

AutoTools AutoMove runs once, when a download finishes, through a single label regular expression, into one directory. TagShift keeps checking. One rule can require several tags at the same time (`movies` and `4k`), any one of a set (`tv` or `anime`), or an exact set. Later rules see tags and paths the earlier rules just changed, unless the rule says to stop.

## Tags

ruTorrent stores one label. TagShift treats that label as a tag list, split on commas, semicolons, or pipes.

```
movies, 4k, remux
```

Set it in the label field, or let a rule write it. The same list is what the next rule matches.

## Install

1. Unzip so the folder lands at `ruTorrent/plugins/tagshift/`.
2. Reload the WebUI once. That registers the rTorrent schedule. The same thing happens every time you open ruTorrent.
3. Settings → TagShift. Leave **Enable scheduled checks** on and click OK.
4. If AutoTools AutoMove would also move these torrents, turn AutoMove off. The two plugins do not coordinate.

The copy of `rules.json` in the plugin is disabled and has no rules, so opening the WebUI does not start moving anything. After you click OK, ruTorrent stores the settings in `tagshift.dat` under the settings directory (`share/settings/` or `share/users/<user>/settings/`). Delete that file to go back to the empty `rules.json`. Removing the plugin runs `done.php`, which deletes the rTorrent schedule.

## Rule fields

| Field | Meaning |
| --- | --- |
| statuses | Empty matches any. Otherwise `downloading`, `seeding`, `finished`, `paused`, `stopped`, `hashing`, `error`. |
| tags + tagMode | `all` (every tag), `any` (one is enough), `exact` (no extras). |
| excludeTags | Fail the rule if any of these tags are present. |
| nameContains | Substring, or a `/regex/i`. |
| trackerContains | Substring of a tracker host. Slower: it asks rTorrent per torrent. |
| minRatio / maxRatio | Share ratio, as a decimal (`2` means 2.0). rTorrent's raw ratio is divided by 1000. |
| minSeedHours | Hours since `d.timestamp.finished`. |
| operation | `move`, `copy`, `hardlink`, `softlink`, or `label`. |
| pathTemplate | Directory, unless it contains `{name}`, in which case it is the full target path. |
| setLabel | Replaces the tag list. Supports the same tokens. |
| addTags / removeTags | Used when setLabel is empty. |
| stopAfter | Stop the torrent after a successful file operation. A move that stops is left closed. |
| onlyOnce | Writes the rule id into `d.custom tagshift_done` so later sweeps skip it. |
| stopRules | Do not try later rules on this torrent. |

Path tokens: `{name}` `{label}` `{tag}` `{tag:tv|anime}` `{tags}` `{status}` `{ratio}` `{year}` `{tracker}`.

`{tag:tv|anime}` picks the first tag on the torrent that is in the list.

Paths must be absolute and at least two segments deep (`/media/movies`, not `/movie.mkv`). `..` is refused. Set `$tagshift_path_prefix` in `conf.php` to lock every destination under one directory.

## What each operation does

- **move** closes the torrent, renames the data (copy + delete if the rename crosses filesystems), points rTorrent at the new directory, and starts it again unless stopAfter is set.
- **copy / hardlink / softlink** leave rTorrent on the original path and add a second copy or link. Hardlink falls back to copy when the filesystem refuses the link. A directory softlink is one symlink, not a tree of them.
- **label** only changes the label and tags.

Status words, from rTorrent flags:

- hashing: hash check in progress
- error: message mentions error / unregistered, and is not a normal `Tracker:` announce line
- seeding: complete, open, and active
- finished: complete, but not actively seeding
- downloading: incomplete, open, and active
- paused: incomplete, open, not active
- stopped: not open

## Sweep by hand

Settings → TagShift → **Sweep now** runs the saved rules immediately. The schedule uses the same code (`scan.php`).

## Permissions

The user that runs rTorrent must be able to create the destination directories. PHP must be the same binary ruTorrent already uses for other plugins.
