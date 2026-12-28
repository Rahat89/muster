<?php
/**
 * The report page and the index of runs, as pages made to be read: the answer first (the decision and why),
 * then what is open, what it looks like, and each report in full, folded. One file, its own style and
 * script, nothing loaded from elsewhere, so a page can be opened from disk or sent as it is.
 */
declare(strict_types=1);

namespace Muster;

const PAGE_STYLE = <<<'CSS'
:root{--bg:#f4f6f9;--card:#fff;--ink:#1b2430;--dim:#5d6878;--line:#dde3ea;--soft:#eef1f5;--link:#0b62d6;
--good:#1a7f37;--good-bg:#e7f5ec;--good-line:#b5dfc1;--warn:#8a5a00;--warn-bg:#fff5d9;--warn-line:#efd489;
--bad:#c4202b;--bad-bg:#fdebec;--bad-line:#f2b8bc;--none:#57606a;--none-bg:#eef1f5;--none-line:#d5dbe3}
@media (prefers-color-scheme:dark){:root:not([data-theme=light]){--bg:#0c1117;--card:#141b24;--ink:#e4eaf1;--dim:#94a1b1;--line:#28323e;--soft:#1b242f;--link:#6aa8ff;
--good:#4cc76a;--good-bg:#11271a;--good-line:#1f4a2c;--warn:#e2b345;--warn-bg:#2a220e;--warn-line:#5a4716;
--bad:#ff7d83;--bad-bg:#2d1416;--bad-line:#642a2e;--none:#94a1b1;--none-bg:#1b242f;--none-line:#303b48}}
:root[data-theme=dark]{--bg:#0c1117;--card:#141b24;--ink:#e4eaf1;--dim:#94a1b1;--line:#28323e;--soft:#1b242f;--link:#6aa8ff;
--good:#4cc76a;--good-bg:#11271a;--good-line:#1f4a2c;--warn:#e2b345;--warn-bg:#2a220e;--warn-line:#5a4716;
--bad:#ff7d83;--bad-bg:#2d1416;--bad-line:#642a2e;--none:#94a1b1;--none-bg:#1b242f;--none-line:#303b48}
*{box-sizing:border-box}html{scroll-behavior:smooth;scroll-padding-top:64px}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif;overflow-wrap:anywhere}
a{color:var(--link)}code{font:13px/1.4 ui-monospace,SFMono-Regular,Menlo,monospace;background:var(--soft);border-radius:4px;padding:1px 5px}
.bar{position:sticky;top:0;z-index:5;display:flex;align-items:center;gap:12px;padding:10px 24px;background:var(--card);border-bottom:1px solid var(--line)}
.bar a{text-decoration:none;font-weight:600}.bar .crumb{color:var(--dim);flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
button{font:inherit;color:var(--ink);background:var(--card);border:1px solid var(--line);border-radius:6px;padding:4px 10px;cursor:pointer}
button:hover{border-color:var(--dim)}:focus-visible{outline:2px solid var(--link);outline-offset:2px}
main{max-width:1180px;margin:0 auto;padding:24px 24px 48px}
.card,main>section{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:22px 26px;margin:0 0 18px}
h1{font-size:26px;line-height:1.25;margin:0 0 10px}h2{font-size:18px;margin:0 0 12px;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
h3{font-size:15px;margin:14px 0 6px}h4,h5,h6{font-size:14px;margin:12px 0 4px}
.n{font-size:12px;font-weight:600;color:var(--dim);background:var(--soft);border-radius:999px;padding:1px 9px}
.n.bad{color:var(--bad);background:var(--bad-bg)}.n.warn{color:var(--warn);background:var(--warn-bg)}
.dim{color:var(--dim)}.chips{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 14px}
.chip{font-size:12.5px;color:var(--dim);background:var(--soft);border-radius:999px;padding:2px 10px}
.verdict{display:flex;gap:14px;align-items:flex-start;border:1px solid var(--none-line);background:var(--none-bg);border-radius:10px;padding:14px 18px;margin:0 0 16px}
.verdict .mark{font-size:22px;line-height:1.3;font-weight:700}.verdict .what{font-size:22px;font-weight:700;line-height:1.3}.verdict .why{margin-top:2px}
.verdict.ship{border-color:var(--good-line);background:var(--good-bg)}.verdict.ship .what,.verdict.ship .mark{color:var(--good)}
.verdict.ship-with-notes{border-color:var(--warn-line);background:var(--warn-bg)}.verdict.ship-with-notes .what,.verdict.ship-with-notes .mark{color:var(--warn)}
.verdict.fix-first{border-color:var(--bad-line);background:var(--bad-bg)}.verdict.fix-first .what,.verdict.fix-first .mark{color:var(--bad)}
.verdict.no-verdict-yet .what,.verdict.no-verdict-yet .mark{color:var(--none)}
.plain{margin:0 0 14px}.plain h2{font-size:15px;margin:0 0 4px}.plain p{margin:0 0 8px;font-size:16px;max-width:90ch}
.counts{margin:0 0 4px}.counts b{font-size:16px}.facts{margin:0 0 12px;color:var(--dim);font-size:13.5px}
.jump{display:flex;flex-wrap:wrap;gap:8px;margin:0;padding:12px 0 0;border-top:1px solid var(--line)}
.jump a{text-decoration:none;font-size:13.5px;border:1px solid var(--line);border-radius:999px;padding:3px 12px;color:var(--ink)}.jump a:hover{border-color:var(--link);color:var(--link)}
.tools{margin-left:auto;font-size:13px;font-weight:400}
.finding{border:1px solid var(--line);border-left:4px solid var(--none-line);border-radius:8px;margin:0 0 8px;background:var(--card)}
.finding>summary{list-style:none;cursor:pointer;display:grid;grid-template-columns:12px auto 1fr;align-items:baseline;gap:2px 10px;padding:9px 14px}
.finding>summary::-webkit-details-marker{display:none}
.finding>summary::before{content:"+";color:var(--dim);font-weight:700}.finding>summary:hover .title{color:var(--link)}.finding[open]>summary::before{content:"-"}
.finding .title{font-weight:600;min-width:0}.finding .tail{grid-column:3;display:flex;flex-wrap:wrap;gap:4px 10px;align-items:baseline;font-size:13px;color:var(--dim);min-width:0}
.finding .body{padding:2px 14px 12px 36px;border-top:1px solid var(--line)}.finding .body p{margin:10px 0 0;max-width:100ch}
.sev,.status,.vchip{font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.03em;border-radius:5px;padding:1px 7px;white-space:nowrap;color:var(--none);background:var(--none-bg);border:1px solid var(--none-line)}
.sev.blocker,.sev.major,.vchip.fail,.met-no{color:var(--bad);background:var(--bad-bg);border-color:var(--bad-line)}
.sev.minor,.sev.low,.vchip.notes{color:var(--warn);background:var(--warn-bg);border-color:var(--warn-line)}
.status.fixed,.vchip.pass,.met-yes{color:var(--good);background:var(--good-bg);border-color:var(--good-line)}
.finding.sev-blocker,.finding.sev-major{border-left-color:var(--bad)}.finding.sev-minor,.finding.sev-low{border-left-color:var(--warn)}
.kind{font-size:12px;color:var(--dim);border:1px solid var(--line);border-radius:5px;padding:0 6px;white-space:nowrap}
.shots{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:12px;margin:12px 0 4px}
figure{margin:0}.shot{display:block;border:1px solid var(--line);border-radius:8px;overflow:hidden;background:var(--soft);cursor:zoom-in}
.shot:hover{border-color:var(--link)}.shot img{display:block;width:100%;height:150px;object-fit:cover;object-position:top left}
figcaption{font-size:12.5px;color:var(--dim);margin-top:5px;line-height:1.4}
.when{font-size:10.5px;font-weight:700;text-transform:uppercase;border:1px solid var(--line);border-radius:4px;padding:0 5px;margin-right:2px}
.when.before{color:var(--warn);border-color:var(--warn-line)}.when.after{color:var(--good);border-color:var(--good-line)}
table{border-collapse:collapse;width:100%;margin:6px 0 4px}th,td{border-bottom:1px solid var(--line);padding:7px 10px;text-align:left;vertical-align:top}
th{font-size:12.5px;color:var(--dim);font-weight:600;background:var(--soft)}td.num,th.num,.tally th:nth-child(n+5){text-align:right;white-space:nowrap}.tally th:first-child,.tally td:first-child{width:36px;color:var(--dim)}.nw{white-space:nowrap}
.scroll{overflow-x:auto}.two{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:0 28px}
ul{margin:4px 0 10px;padding-left:20px}li{margin:2px 0}
details.fold{border:1px solid var(--line);border-radius:8px;margin:0 0 8px;padding:0 14px}details.fold>summary{cursor:pointer;font-weight:600;padding:9px 0}
details.fold[open]{padding-bottom:12px}details.fold[open]>summary{border-bottom:1px solid var(--line);margin-bottom:10px}
.md pre{background:var(--soft);padding:10px 12px;border-radius:6px;overflow-x:auto;white-space:pre-wrap}.md pre code{padding:0;background:none}
.md table{display:block;overflow-x:auto}.md th,.md td{border:1px solid var(--line)}
video{width:100%;border-radius:8px;background:#000}.foot{color:var(--dim);font-size:13px;text-align:center;margin:20px 0 0}
.badge{font-weight:700;white-space:nowrap}.badge.ship{color:var(--good)}.badge.ship-with-notes{color:var(--warn)}.badge.fix-first{color:var(--bad)}.badge.no-verdict-yet{color:var(--none)}
#viewer{width:100vw;height:100vh;max-width:none;max-height:none;margin:0;padding:0;border:0;background:rgba(9,12,16,.95);color:#f1f4f8}
#viewer[open]{display:grid;grid-template-rows:auto 1fr}#viewer::backdrop{background:rgba(9,12,16,.95)}
html:has(#viewer[open]){overflow:hidden}
.vbar{display:flex;align-items:center;gap:12px;padding:10px 16px;border-bottom:1px solid #2a3340;font-size:14px}
.vcount{color:#9aa7b6;white-space:nowrap}.vcap{flex:1;min-width:0}.vbar a{color:#9cc4ff;white-space:nowrap}
#viewer button{color:#f1f4f8;background:#1b242f;border-color:#3a4654}#viewer button:hover{border-color:#9aa7b6}
.vstage{overflow:auto;display:flex;justify-content:center;align-items:flex-start;padding:16px 64px;min-height:0;cursor:zoom-out}
.vstage img{display:block;max-width:100%;height:auto;border-radius:6px;background:#fff;cursor:default}
#viewer.whole .vstage{align-items:center}#viewer.whole .vstage img{max-height:100%;width:auto;object-fit:contain}
.vnav{position:fixed;top:50%;transform:translateY(-50%);width:44px;height:64px;font-size:26px;line-height:1;padding:0}
.vnav.prev{left:10px}.vnav.next{right:10px}
@media (max-width:700px){main{padding:14px 10px 40px}.card,main>section{padding:16px 14px}.bar{padding:8px 12px}.vstage{padding:12px 8px 72px}.vnav{top:auto;bottom:10px;transform:none}}
@media print{.bar,.jump,.tools,#viewer{display:none}body{background:#fff}.card,main>section{border:0;padding:0}}
CSS;

/** Set before anything is drawn, so a reader who chose a theme never sees the other one flash. */
const PAGE_THEME_SCRIPT = <<<'JS'
try{var t=localStorage.getItem("muster-theme");if(t)document.documentElement.dataset.theme=t}catch(e){}
JS;

const PAGE_SCRIPT = <<<'JS'
(function(){
var root=document.documentElement;
document.addEventListener("click",function(ev){
  var b=ev.target.closest("[data-act]");if(!b)return;
  var act=b.dataset.act;
  if(act==="theme"){
    var dark=root.dataset.theme?root.dataset.theme==="dark":matchMedia("(prefers-color-scheme:dark)").matches;
    root.dataset.theme=dark?"light":"dark";
    try{localStorage.setItem("muster-theme",root.dataset.theme)}catch(e){}
  }else if(act==="fold"){
    var all=[].slice.call(document.querySelectorAll("#"+b.dataset.target+" details"));
    var open=all.some(function(d){return !d.open});
    all.forEach(function(d){d.open=open});
    b.textContent=open?"Close all":"Open all";
  }
});
var shots=[].slice.call(document.querySelectorAll("a.shot"));
var dlg=document.getElementById("viewer");
if(!dlg||!dlg.showModal||!shots.length)return;
var stage=dlg.querySelector(".vstage"),img=stage.querySelector("img"),cap=dlg.querySelector(".vcap"),
    count=dlg.querySelector(".vcount"),file=dlg.querySelector(".vfile"),fit=dlg.querySelector("[data-act=fit]"),at=0,from=null;
function show(i){
  at=(i+shots.length)%shots.length;var a=shots[at],src=a.getAttribute("href");
  img.src=src;img.alt=a.dataset.caption||"";cap.textContent=a.dataset.caption||src;
  count.textContent=(at+1)+" of "+shots.length;file.href=src;stage.scrollTop=0;
}
shots.forEach(function(a,i){a.addEventListener("click",function(ev){
  if(ev.metaKey||ev.ctrlKey||ev.shiftKey||ev.altKey||ev.button)return;
  ev.preventDefault();from=a;show(i);dlg.showModal();
})});
dlg.addEventListener("click",function(ev){
  var b=ev.target.closest("[data-act]");
  if(!b){if(ev.target===dlg||ev.target===stage)dlg.close();return}
  if(b.dataset.act==="close")dlg.close();
  else if(b.dataset.act==="prev")show(at-1);
  else if(b.dataset.act==="next")show(at+1);
  else if(b.dataset.act==="fit"){fit.textContent=dlg.classList.toggle("whole")?"Full width":"Whole image";stage.scrollTop=0}
});
dlg.addEventListener("keydown",function(ev){
  if(ev.key==="ArrowLeft"){show(at-1);ev.preventDefault()}
  else if(ev.key==="ArrowRight"){show(at+1);ev.preventDefault()}
});
dlg.addEventListener("close",function(){img.removeAttribute("src");if(from)from.focus()});
})();
JS;

/**
 * The scripts a page of Muster's carries, as the page server's rule names them: each by the hash of its
 * text. A browser then runs those and no other script on a served page, so text that reached a report
 * from a page under test can never run as one.
 */
function page_script_rule(): string
{
    return implode(' ', array_map(fn (string $script) => "'sha256-" . base64_encode(hash('sha256', $script, true)) . "'", [PAGE_THEME_SCRIPT, PAGE_SCRIPT]));
}

/** The page around a body: the bar on top with the way back, the style, the script, the screenshot viewer. */
function page_shell(string $title, string $crumb, string $body, ?string $up, array $words = []): string
{
    // A project's own severities are coloured by whether they block.
    $own = '';
    foreach ($words['severities'] ?? [] as $name => $blocks) {
        if (!isset(SEVERITIES[$name])) {
            $tone = $blocks ? 'bad' : 'warn';
            $own .= ".sev.$name{color:var(--$tone);background:var(--$tone-bg);border-color:var(--$tone-line)}.finding.sev-$name{border-left-color:var(--$tone)}";
        }
    }
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($title) . '</title><script>' . PAGE_THEME_SCRIPT . '</script><style>' . PAGE_STYLE . $own . '</style></head><body>'
        . '<header class="bar">' . ($up !== null ? '<a href="' . e($up) . '">All runs</a>' : '<strong>Runs</strong>') . '<span class="crumb">' . e($crumb) . '</span>'
        . '<button type="button" data-act="theme">Light / dark</button></header><main>' . $body
        . '<p class="foot">Made by muster report on ' . e(date('Y-m-d H:i T')) . '.</p></main>'
        . '<dialog id="viewer" aria-label="Screenshot"><div class="vbar"><span class="vcount"></span><span class="vcap"></span>'
        . '<a class="vfile" target="_blank" rel="noopener">Open the file</a><button type="button" data-act="fit">Whole image</button>'
        . '<button type="button" data-act="close">Close</button></div><div class="vstage"><img alt=""></div>'
        . '<button type="button" class="vnav prev" data-act="prev" aria-label="Previous screenshot">&lsaquo;</button>'
        . '<button type="button" class="vnav next" data-act="next" aria-label="Next screenshot">&rsaquo;</button></dialog>'
        . '<script>' . PAGE_SCRIPT . '</script></body></html>' . "\n";
}

/** Screenshots as a grid of thumbnails. Each is a link to its file, which the viewer opens on the page. */
function figures(array $shots): string
{
    $html = '';
    foreach ($shots as $shot) {
        $caption = $shot['caption'] !== '' ? $shot['caption'] : $shot['file'];
        $when = strtolower($shot['when']);
        $html .= '<figure><a class="shot" href="' . e($shot['file']) . '" data-caption="' . e(($shot['when'] !== '' ? $shot['when'] . ': ' : '') . $caption) . '">'
            . '<img loading="lazy" src="' . e($shot['file']) . '" alt="' . e($shot['caption']) . '"></a><figcaption>'
            . ($shot['when'] !== '' ? '<span class="when' . (in_array($when, ['before', 'after'], true) ? " $when" : '') . '">' . e($shot['when']) . '</span> ' : '') . e($caption) . '</figcaption></figure>';
    }
    return $html === '' ? '' : '<div class="shots">' . $html . '</div>';
}

/** Text a role wrote, with its line breaks kept and `code`, **bold** and links set. Escaped first. */
function report_text(mixed $text): string
{
    return nl2br(md_inline(is_string($text) ? $text : (string) json_encode($text)));
}

/** One finding: a line to scan (severity, title, kind, where, who), which opens to its evidence and screenshots. */
function finding_item(array $f, string $role, string $dir = '', bool $open = false): string
{
    $where = isset($f['file']) ? $f['file'] . (isset($f['line']) ? ':' . $f['line'] : '') : '';
    $status = (string) ($f['status'] ?? 'open');
    $body = (isset($f['evidence']) ? '<p>' . report_text($f['evidence']) . '</p>' : '') . figures(finding_shots($f, $dir));
    foreach ([
        isset($f['__repeated']) ? 'This one is repeated in a later report (' . $f['__repeated'] . '), which speaks for it.' : null,
        isset($f['verified']) ? 'Verified: ' . $f['verified']['verdict'] . ' by ' . ($f['verified']['by'] ?? '') . ', ' . ($f['verified']['date'] ?? '') . ': ' . ($f['verified']['reason'] ?? '') : null,
        isset($f['resolution']) ? ucfirst($status) . ': ' . ($f['resolution']['by'] ?? '') . ', ' . ($f['resolution']['date'] ?? '') . ': ' . ($f['resolution']['reason'] ?? '') : null,
    ] as $line) {
        $body .= $line !== null ? '<p class="dim">' . e($line) . '</p>' : '';
    }
    return '<details class="finding sev-' . e($f['severity']) . '"' . ($open ? ' open' : '') . '><summary><span class="sev ' . e($f['severity']) . '">' . e($f['severity']) . '</span>'
        . '<span class="title">' . e($f['title']) . '</span><span class="tail">'
        . ($status !== 'open' ? '<span class="status ' . e($status) . '">' . e($status) . '</span>' : '')
        . (isset($f['kind']) ? '<span class="kind">' . e($f['kind']) . '</span>' : '')
        . ($where !== '' ? '<code>' . e($where) . '</code>' : '') . '<span class="from">' . e($f['__from'] ?? $role) . '</span></span></summary>'
        . '<div class="body">' . ($body !== '' ? $body : '<p class="dim">Nothing more was written for this finding.</p>') . '</div></details>';
}

/**
 * Where each finding stands, each counted once: outside the task, refuted, open, fixed, or decided and not
 * fixed. A copy that a later report repeats is not counted.
 */
function finding_counts(array $reports, array $words): array
{
    $counts = ['raised' => 0, 'outside' => 0, 'refuted' => 0, 'open' => 0, 'fixed' => 0, 'decided' => 0];
    foreach ($reports as $report) {
        foreach ($report['findings'] as $f) {
            if (!empty($f['__repeated'])) {
                continue;
            }
            $counts['raised']++;
            $counts[!empty($f['outside']) ? 'outside' : (($f['verified']['verdict'] ?? null) === 'refuted' ? 'refuted'
                : (finding_open($f, $words) ? 'open' : (($f['status'] ?? 'open') === 'fixed' ? 'fixed' : 'decided')))]++;
        }
    }
    return $counts;
}

/** Why the decision is what it is, in one line. It follows decision() step by step. */
function decision_why(array $reports, array $config = []): string
{
    $words = report_words($config);
    if (!$reports) {
        return 'No report file has been written for this task yet.';
    }
    $n = fn (int $count, string $one, string $many) => "$count " . ($count === 1 ? $one : $many);
    $blocking = [];
    $lesser = 0;
    $decided = 0;
    $refuted = 0;
    $notDone = 0;
    $bareFail = [];
    foreach ($reports as $report) {
        $hasSerious = false;
        foreach ($report['findings'] as $f) {
            if (!empty($f['outside'])) {
                continue;
            }
            $serious = $words['severities'][$f['severity']] ?? false;
            $hasSerious = $hasSerious || $serious;
            if (!empty($f['__repeated'])) {
                continue;
            }
            $status = $f['status'] ?? 'open';
            if (($f['verified']['verdict'] ?? null) === 'refuted') {
                $refuted++;
            } elseif ($words['statuses'][$status] ?? false) {
                $serious ? $blocking[$f['severity']] = ($blocking[$f['severity']] ?? 0) + 1 : $lesser++;
            } elseif ($status !== 'fixed') {
                $decided++;
            }
        }
        foreach ((array) ($report['done'] ?? []) as $line) {
            $notDone += $line['met'] === 'no' ? 1 : 0;
        }
        if ($report['verdict'] === 'fail' && !$hasSerious) {
            $bareFail[] = $report['role'];
        }
    }
    $stands = [];
    if ($blocking) {
        $parts = array_map(fn ($sev, $count) => "$count $sev", array_keys($blocking), $blocking);
        $stands[] = implode(' and ', $parts) . (array_sum($blocking) === 1 ? ' finding is open' : ' findings are open');
    }
    if ($notDone > 0) {
        $stands[] = $n($notDone, 'line of the definition of done is not met', 'lines of the definition of done are not met');
    }
    foreach ($bareFail as $role) {
        $stands[] = "the $role report says fail with no blocking finding behind it";
    }
    if ($stands) {
        return ucfirst(implode('; ', $stands)) . '.' . ($lesser > 0 ? ' ' . $n($lesser, 'lesser finding is open too.', 'lesser findings are open too.') : '');
    }
    $notes = array_filter([
        $lesser > 0 ? $n($lesser, 'finding is open', 'findings are open') . ' and ' . ($lesser === 1 ? 'does not block' : 'none of them blocks') : null,
        $decided > 0 ? $n($decided, 'finding was decided and not fixed', 'findings were decided and not fixed') : null,
        $refuted > 0 ? $n($refuted, 'finding was refuted on verification', 'findings were refuted on verification') : null,
    ]);
    if ($notes) {
        return ucfirst(implode('; ', $notes)) . '.';
    }
    foreach ($reports as $report) {
        if ($report['verdict'] !== 'pass') {
            return "Nothing is open. The {$report['role']} report gives the verdict {$report['verdict']}.";
        }
    }
    return 'Nothing is open, and every report passes.';
}

/** A run's name without its date. */
function run_title(string $name, array $run): string
{
    $title = trim((string) ($run['title'] ?? ''));
    return $title !== '' ? $title : (preg_match('/^\d{4}-\d{2}-\d{2}-(.+)$/', $name, $m) ? $m[1] : $name);
}

function report_html(string $slug, string $decision, array $reports, array $notes, ?array $film = null, string $dir = '', string $plain = '', array $config = [], array $run = []): string
{
    $words = report_words($config);
    $class = strtolower(str_replace(' ', '-', $decision));
    $section = fn (string $id, string $title, string $count, string $body, string $tools = '', string $tone = '') => '<section id="' . $id . '"><h2>' . e($title)
        . ($count !== '' ? ' <span class="n' . ($tone !== '' ? " $tone" : '') . '">' . e($count) . '</span>' : '') . $tools . '</h2>' . $body . '</section>';
    $fold = fn (string $target) => '<span class="tools"><button type="button" data-act="fold" data-target="' . $target . '">Open all</button></span>';

    // Each finding in one place, by where it stands.
    $order = array_flip(array_keys($words['severities']));
    $rank = fn (array $f) => [($words['severities'][$f['severity']] ?? false) ? 0 : 1, $order[$f['severity']] ?? 99];
    $lists = ['open' => [], 'decided' => [], 'outside' => [], 'refuted' => []];
    foreach ($reports as $report) {
        foreach ($report['findings'] as $f) {
            if (!empty($f['__repeated'])) {
                continue;
            }
            $part = !empty($f['outside']) ? 'outside' : (($f['verified']['verdict'] ?? null) === 'refuted' ? 'refuted'
                : (finding_open($f, $words) ? 'open' : (($f['status'] ?? 'open') !== 'fixed' ? 'decided' : null)));
            if ($part !== null) {
                $lists[$part][] = [$f, $report['role']];
            }
        }
    }
    // The worst first; within one severity, the order the reports gave them.
    foreach ($lists as $part => $list) {
        $keyed = array_map(fn ($pair, $i) => [$rank($pair[0]), $i, $pair], $list, array_keys($list));
        usort($keyed, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $lists[$part] = array_column($keyed, 2);
    }
    $items = fn (array $list, bool $openBlocking = false) => implode('', array_map(
        fn ($pair) => finding_item($pair[0], $pair[1], $dir, $openBlocking && ($words['severities'][$pair[0]['severity']] ?? false)),
        $list
    ));

    $counts = finding_counts($reports, $words);
    $proof = [];
    foreach ($reports as $report) {
        if ($shots = shots_of($report)) {
            $proof[$report['role']] = array_merge($proof[$report['role']] ?? [], $shots);
        }
    }
    $proofCount = array_sum(array_map('count', $proof));
    $doneLines = [];
    foreach ($reports as $report) {
        foreach ((array) ($report['done'] ?? []) as $d) {
            $doneLines[] = $d + ['role' => $report['role']];
        }
    }
    $notDone = array_values(array_filter($doneLines, fn ($d) => $d['met'] === 'no'));
    $seen = $dir !== '' ? outside_lines($dir) : [];
    $waiting = array_values(array_filter((array) ($run['waiting'] ?? []), 'is_string'));

    // The top of the page: what the task is, the decision and why, and where to go.
    $chips = array_merge((array) ($run['repos'] ?? []), array_filter([
        $run['type'] ?? null, $run['size'] ?? null, !empty($run['risky']) ? 'risky' : null,
        $run['created'] ?? (preg_match('/^\d{4}-\d{2}-\d{2}/', $slug, $m) ? $m[0] : null),
        !empty($run['built_by']) ? 'built by ' . implode(', ', (array) $run['built_by']) : null,
    ]));
    $facts = array_filter([
        !empty($run['rounds']) ? rounds_words(run_rounds($run)) : null,
        isset($run['started']) ? budget_words($run) : null,
        $doneLines ? (count($doneLines) - count($notDone)) . ' of ' . count($doneLines) . ' lines of the definition of done met' : null,
        count($reports) . (count($reports) === 1 ? ' report' : ' reports'),
    ]);
    $jump = array_filter([
        $waiting ? ['waiting', 'Waits on you', count($waiting)] : null,
        ['open', 'Open findings', $counts['open']],
        $notDone ? ['done', 'Definition of done', count($notDone) . ' not met'] : null,
        $proofCount ? ['shots', 'Screenshots', $proofCount] : null,
        $lists['decided'] ? ['decided', 'Decided, not fixed', count($lists['decided'])] : null,
        $lists['outside'] || $seen ? ['outside', 'Outside this task', count($lists['outside']) + count($seen)] : null,
        $reports ? ['reports', 'Reports', count($reports)] : null,
        $notes ? ['notes', 'Notes', count($notes)] : null,
    ]);
    $mark = ['ship' => '&#10003;', 'ship-with-notes' => '&#10003;', 'fix-first' => '!', 'no-verdict-yet' => '?'][$class] ?? '';
    $html = '<div class="card"><h1>' . e(run_title($slug, $run)) . '</h1>'
        . '<div class="chips">' . implode('', array_map(fn ($chip) => '<span class="chip">' . e($chip) . '</span>', $chips)) . '</div>'
        . '<div class="verdict ' . e($class) . '"><div class="mark">' . $mark . '</div><div><div class="what">' . e($decision) . '</div>'
        . '<div class="why">' . e(decision_why($reports, $config)) . '</div></div></div>'
        . ($plain !== '' ? '<div class="plain"><h2>In plain words</h2>' . implode('', array_map(fn ($p) => '<p>' . nl2br(e(trim($p))) . '</p>', preg_split('/\n\s*\n/', $plain) ?: [])) . '</div>' : '')
        . ($reports ? '<p class="counts"><b>' . $counts['raised'] . '</b> raised &middot; <b>' . $counts['fixed'] . '</b> fixed &middot; <b>' . $counts['decided'] . '</b> decided, not fixed &middot; <b>' . $counts['open'] . '</b> open'
            . ($counts['outside'] ? ' &middot; <b>' . $counts['outside'] . '</b> outside the task' : '') . ($counts['refuted'] ? ' &middot; <b>' . $counts['refuted'] . '</b> refuted' : '') . '</p>' : '')
        . '<p class="facts">' . e(implode(' · ', $facts)) . '</p>'
        . '<nav class="jump">' . implode('', array_map(fn ($j) => '<a href="#' . $j[0] . '">' . e($j[1]) . ' <span class="dim">' . e((string) $j[2]) . '</span></a>', $jump)) . '</nav></div>';

    if ($film !== null) {
        // The journey, as a person can watch it, comes before anything to read.
        $html .= '<section id="film"><h2>The recorded journey' . (isset($film['result']) ? ' <span class="n">' . e($film['result']) . '</span>' : '') . '</h2>'
            . '<video controls preload="metadata" src="video/film.mp4"' . (!empty($film['poster']) ? ' poster="video/poster.jpg"' : '') . '></video>'
            . '<p class="dim">Waits are cut and marked where they were; the uncut take is in the run\'s video folder.</p></section>';
    }
    if ($waiting) {
        $html .= $section('waiting', 'Waits on you', (string) count($waiting), '<ul>' . implode('', array_map(fn ($line) => '<li>' . report_text($line) . '</li>', $waiting)) . '</ul>');
    }
    $html .= $section('open', 'Open findings', (string) $counts['open'], $lists['open']
        ? '<p class="dim">The worst first. One that blocks is open; press a line to open or close it.</p>' . $items($lists['open'], true)
        : '<p class="dim">None.</p>', count($lists['open']) > 1 ? $fold('open') : '',
        !$lists['open'] ? '' : (($words['severities'][$lists['open'][0][0]['severity']] ?? false) ? 'bad' : 'warn'));
    if ($notDone) {
        $html .= $section('done', 'Definition of done', count($notDone) . ' not met', '<div class="scroll"><table><tr><th>Line</th><th>Met</th><th>Evidence</th><th>From</th></tr>'
            . implode('', array_map(fn ($d) => '<tr><td>' . e($d['line']) . '</td><td><span class="status met-no">no</span></td><td>' . report_text($d['evidence'] ?? '') . '</td><td class="nw">' . e($d['role']) . '</td></tr>', $notDone))
            . '</table></div>', '', 'bad');
    }
    if ($proof) {
        $html .= $section('shots', 'Proof screenshots', (string) $proofCount, '<p class="dim">Press one to see it large; the arrow keys step through them and Esc closes.</p>'
            . implode('', array_map(fn ($role, $shots) => (count($proof) > 1 ? '<h3>' . e($role) . ' <span class="n">' . count($shots) . '</span></h3>' : '') . figures($shots), array_keys($proof), $proof)));
    }
    if ($lists['decided']) {
        // A project with closing statuses of its own has more ways than "accepted" to decide and not fix.
        $html .= $section('decided', count($words['statuses']) > count(STATUSES) ? 'Decided, not fixed' : 'Accepted, not fixed', (string) count($lists['decided']), $items($lists['decided']));
    }
    if ($lists['outside'] || $seen) {
        $html .= $section('outside', 'Outside this task', (string) (count($lists['outside']) + count($seen)),
            '<p class="dim">Seen while working on it, and not part of it. Nothing here changes the decision above; it is for the developer to file or drop.</p>'
            . $items($lists['outside']) . ($seen ? '<ul>' . implode('', array_map(fn ($line) => '<li>' . report_text($line) . '</li>', $seen)) . '</ul>' : ''));
    }
    if ($lists['refuted']) {
        $html .= $section('refuted', 'Refuted on verification', (string) count($lists['refuted']), '<p class="dim">Kept so that nobody reports them again.</p>' . $items($lists['refuted']));
    }

    if ($reports) {
        $rows = '';
        $full = '';
        foreach ($reports as $i => $report) {
            $by = implode(', ', array_filter([$report['tool'] ?? null, $report['model'] ?? null]));
            $mine = finding_counts([$report], $words);
            $repeated = count(array_filter($report['findings'], fn ($f) => !empty($f['__repeated'])));
            $rows .= '<tr><td>' . ($i + 1) . '</td><td>' . e($report['role']) . '</td><td>' . e($by) . '</td><td><span class="vchip ' . e($report['verdict']) . '">' . e($report['verdict']) . '</span></td>'
                . '<td class="num">' . count($report['findings']) . ($repeated ? ' <span class="dim">(' . $repeated . ' repeated later)</span>' : '') . '</td><td class="num">' . $mine['fixed'] . '</td><td class="num">' . $mine['open'] . '</td></tr>';
            $full .= '<details class="fold"><summary>' . e($report['role']) . ': ' . e($report['verdict']) . ($by !== '' ? ' <span class="dim">(' . e($by) . ')</span>' : '') . '</summary>';
            if (!empty($report['summary'])) {
                $full .= '<p>' . report_text($report['summary']) . '</p>';
            }
            $lists2 = '';
            foreach (['checked' => 'Checked', 'not_checked' => 'Not checked'] as $key => $title) {
                if (!empty($report[$key]) && is_array($report[$key])) {
                    $lists2 .= "<div><h3>$title</h3><ul>" . implode('', array_map(fn ($x) => '<li>' . report_text($x) . '</li>', $report[$key])) . '</ul></div>';
                }
            }
            $full .= $lists2 !== '' ? '<div class="two">' . $lists2 . '</div>' : '';
            if (!empty($report['done'])) {
                $full .= '<h3>Definition of done</h3><div class="scroll"><table><tr><th>Line</th><th>Met</th><th>Evidence</th></tr>' . implode('', array_map(
                    fn ($d) => '<tr><td>' . e($d['line']) . '</td><td><span class="status met-' . e($d['met'] === 'n/a' ? 'na' : $d['met']) . '">' . e($d['met']) . '</span></td><td>' . report_text($d['evidence'] ?? '') . '</td></tr>',
                    $report['done']
                )) . '</table></div>';
            }
            if ($report['findings']) {
                $full .= '<h3>Findings <span class="n">' . count($report['findings']) . '</span></h3>' . implode('', array_map(fn ($f) => finding_item($f, $report['role'], $dir), $report['findings']));
            }
            $full .= '</details>';
        }
        $html .= $section('reports', 'Reports', (string) count($reports), '<div class="scroll"><table class="tally"><tr><th>#</th><th>Report</th><th>By</th><th>Verdict</th><th>Raised</th><th>Fixed</th><th>Open</th></tr>'
            . $rows . '</table></div><p class="dim">In the order they were written. Each one in full:</p>' . $full);
    }
    if ($notes) {
        // A note is Markdown: shown as a page inside the page, its headings below the page's own.
        $html .= $section('notes', 'Notes', (string) count($notes), implode('', array_map(
            fn ($name, $text) => '<details class="fold"><summary>' . e($name) . '</summary><div class="md">'
                . preg_replace_callback('~<(/?)h([1-6])\b~', fn ($m) => '<' . $m[1] . 'h' . min(6, (int) $m[2] + 2), md_body($text)) . '</div></details>',
            array_keys($notes),
            $notes
        )));
    }
    return page_shell(run_title($slug, $run) . ': ' . $decision, $slug, $html, '../index.html', $words);
}

/** runs/index.html: every run that has a report page, newest first, with its decision and open findings. */
function write_runs_index(string $ws): int
{
    $rows = '';
    $count = 0;
    $dirs = glob("$ws/runs/*", GLOB_ONLYDIR) ?: [];
    rsort($dirs);
    foreach ($dirs as $dir) {
        if (!is_file("$dir/report.html")) {
            continue;
        }
        $run = read_json("$dir/run.json");
        $name = basename($dir);
        $decision = (string) ($run['decision'] ?? 'No verdict yet');
        $rows .= '<tr><td class="dim nw">' . e(substr($name, 0, 10)) . '</td><td><a href="' . e($name) . '/report.html"><strong>' . e(run_title($name, $run)) . '</strong></a>'
            . (!empty($run['title']) ? ' <span class="dim">' . e(substr($name, 11) ?: $name) . '</span>' : '')
            . (!empty($run['plain']) ? '<br><span class="dim">' . e($run['plain']) . '</span>' : '') . '</td><td class="nw">' . e(implode(', ', (array) ($run['repos'] ?? []))) . '</td>'
            . '<td class="nw"><span class="badge ' . e(strtolower(str_replace(' ', '-', $decision))) . '">' . e($decision) . '</span></td><td class="num">' . e((string) ($run['open_findings'] ?? '')) . '</td>'
            . '<td>' . (is_file("$dir/video/film.mp4") ? 'film' : '') . '</td></tr>';
        $count++;
    }
    $body = '<div class="card"><h1>Runs</h1>' . ($rows === '' ? '<p class="dim">No run has a report page yet.</p>'
        : '<div class="scroll"><table><tr><th>Date</th><th>Task</th><th>Repos</th><th>Decision</th><th class="num">Open findings</th><th></th></tr>' . $rows . '</table></div>') . '</div>';
    write_file("$ws/runs/index.html", page_shell('Runs', $count . ($count === 1 ? ' run' : ' runs') . ' with a report page', $body, null));
    return $count;
}
