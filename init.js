// @ts-nocheck
/* TagShift settings page. Loaded by ruTorrent inside the plugin sandbox,
   where `plugin`, `theWebUI`, `theUILang`, `$$`, and `rTorrentStub` exist. */

plugin.loadLang();

if (plugin.canChangeOptions()) {
    plugin.addAndShowSettings = theWebUI.addAndShowSettings;
    theWebUI.addAndShowSettings = function (arg) {
        if (plugin.enabled && theWebUI.tagshift) {
            var enabled = $$("tagshift_enabled");
            var interval = $$("tagshift_interval");
            var rules = $$("tagshift_rules");
            var note = $$("tagshift_note");
            if (enabled) enabled.checked = !!Number(theWebUI.tagshift.enabled);
            if (interval) interval.value = theWebUI.tagshift.interval || 60;
            if (rules) rules.value = JSON.stringify(theWebUI.tagshift.rules || [], null, 2);
            if (note) {
                var why = theWebUI.tagshift.scheduleError ? String(theWebUI.tagshift.scheduleError) : "";
                note.textContent = Number(theWebUI.tagshift.scheduleOk) === 0
                    ? ("The schedule did not register. " + (why || "Reopen ruTorrent when rTorrent is running, then click OK."))
                    : "";
            }
        }
        plugin.addAndShowSettings.call(this, arg);
    };

    theWebUI.tagshiftWasChanged = function () {
        if (!theWebUI.tagshift || !$$("tagshift_enabled")) return false;
        var enabledNow = $$("tagshift_enabled").checked ? 1 : 0;
        var saved = JSON.stringify(theWebUI.tagshift.rules || [], null, 2);
        return enabledNow !== (Number(theWebUI.tagshift.enabled) ? 1 : 0)
            || String($$("tagshift_interval").value) !== String(theWebUI.tagshift.interval)
            || $$("tagshift_rules").value !== saved;
    };

    plugin.setSettings = theWebUI.setSettings;
    theWebUI.setSettings = function () {
        plugin.setSettings.call(this);
        if (plugin.enabled && this.tagshiftWasChanged()) {
            this.request("?action=settagshift");
        }
    };

    rTorrentStub.prototype.settagshift = function () {
        this.content = "formEncoding=percent-v1"
            + "&enabled=" + ($$("tagshift_enabled").checked ? "1" : "0")
            + "&interval=" + encodeURIComponent($$("tagshift_interval").value)
            + "&rules=" + encodeURIComponent($$("tagshift_rules").value);
        this.contentType = "application/x-www-form-urlencoded";
        this.mountPoint = "plugins/tagshift/action.php";
        this.dataType = "script";
    };

    theWebUI.tagshiftRun = function () {
        var out = $$("tagshift_run_out");
        if (out) out.textContent = "Sweeping…";
        fetch(fetchURL(plugin.path + "action.php"), {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: "action=tagshiftrun"
        })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                var lines = data && data.lines ? data.lines : [];
                if (out) out.textContent = lines.length ? lines.join("\n") : "Nothing matched.";
            })
            .catch(function () {
                if (out) out.textContent = "Sweep failed. Save settings with OK first, and check that rTorrent is running.";
            });
    };

    var help = theUILang.tagshiftHelp || "Tags live in the torrent label, separated by commas. This box takes a JSON array of rules, or a whole rules.json file.";
    var page = document.createElement("div");
    page.id = "st_tagshift";
    page.innerHTML = ""
        + "<fieldset>"
        + "<legend>TagShift</legend>"
        + "<div><label><input type='checkbox' id='tagshift_enabled' /> Enable scheduled checks</label></div>"
        + "<div style='margin-top:8px'><label for='tagshift_interval'>Check interval (seconds)</label><br />"
        + "<input type='number' min='15' max='86400' id='tagshift_interval' style='width:8em' /></div>"
        + "<p style='margin-top:8px'>" + help.replace(/</g, "") + "</p>"
        + "<div><label for='tagshift_rules'>Rules JSON</label><br />"
        + "<textarea id='tagshift_rules' rows='16' style='width:100%;font-family:monospace'></textarea></div>"
        + "<div style='margin-top:8px'><button type='button' id='tagshift_run' class='Button'>Sweep now</button></div>"
        + "<pre id='tagshift_run_out' style='white-space:pre-wrap;margin-top:8px'></pre>"
        + "<p id='tagshift_note'></p>"
        + "</fieldset>";

    plugin.attachPageToOptions(page, theUILang.tagshift || "TagShift");
    var run = document.getElementById("tagshift_run");
    if (run) {
        run.addEventListener("click", function (event) {
            event.preventDefault();
            theWebUI.tagshiftRun();
        });
    }
}
