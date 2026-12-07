<?php
/**
 * Journey films. A recorded test run proves a journey works, but nobody outside the task can watch a raw
 * take: minutes of a screen where nothing moves, no word on what is being shown, several clips per run.
 * `muster video <slug>` turns the take and its timeline into one film: a title card, a caption on every
 * step, waits cut down and marked as cut, an end card with the result. The uncut take stays beside it.
 *
 * It needs ffmpeg and PHP's GD with FreeType. Where they are missing the film is reported as not made.
 */
declare(strict_types=1);

namespace Muster;

const FILM_W = 1920;
const FILM_H = 1080;
const FILM_HEADER = 72;
const FILM_BAR = 148;
const FILM_FPS = 30;
/** Seconds of a cut wait that stay in the film, under a label that says how long the wait was. */
const WAIT_KEPT = 1.5;
/** The film comes back this long before a wait ends, so the viewer sees the change arrive. */
const WAIT_LEAD = 0.4;
const CARD_SECONDS = ['title' => 3.5, 'comparison' => 6.0, 'end' => 5.0];
const LOOK_FOR_MAX = 140;

function film_color(\GdImage $im, string $hex, int $alpha = 0): int
{
    [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
    return (int) imagecolorallocatealpha($im, (int) $r, (int) $g, (int) $b, $alpha);
}

/** A regular and a bold font file for the cards and captions, or null when the machine has none Muster knows. */
function film_fonts(array $config): ?array
{
    $pairs = [
        [$config['video']['font'] ?? null, $config['video']['font_bold'] ?? ($config['video']['font'] ?? null)],
        ['/System/Library/Fonts/Supplemental/Arial.ttf', '/System/Library/Fonts/Supplemental/Arial Bold.ttf'],
        ['/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'],
        ['/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf', '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf'],
        ['/usr/share/fonts/dejavu/DejaVuSans.ttf', '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf'],
        ['C:\\Windows\\Fonts\\arial.ttf', 'C:\\Windows\\Fonts\\arialbd.ttf'],
    ];
    foreach ($pairs as [$regular, $bold]) {
        if (is_string($regular) && is_file($regular) && is_string($bold) && is_file($bold)) {
            return ['regular' => $regular, 'bold' => $bold];
        }
    }
    return null;
}

function text_width(string $font, float $size, string $text): int
{
    $box = imagettfbbox($size, 0, $font, $text);
    return $box === false ? 0 : (int) abs($box[2] - $box[0]);
}

/** Break a text into lines that fit a width; at most $max lines, the last one ending in three dots when cut. */
function wrap_text(string $font, float $size, string $text, int $width, int $max = 99): array
{
    $lines = [];
    $line = '';
    $words = preg_split('/\s+/', trim($text)) ?: [];
    foreach ($words as $i => $word) {
        $try = $line === '' ? $word : "$line $word";
        if ($line !== '' && text_width($font, $size, $try) > $width) {
            $lines[] = $line;
            $line = $word;
            if (count($lines) === $max) {
                $last = $lines[$max - 1];
                while ($last !== '' && text_width($font, $size, "$last...") > $width) {
                    $last = (string) preg_replace('/\s*\S+$/', '', $last);
                }
                $lines[$max - 1] = "$last...";
                return $lines;
            }
        } else {
            $line = $try;
        }
    }
    if ($line !== '') {
        $lines[] = $line;
    }
    return $lines;
}

function draw_text(\GdImage $im, array $fonts, string $weight, float $size, int $x, int $y, string $hex, string $text): void
{
    imagettftext($im, $size, 0, $x, $y, film_color($im, $hex), $fonts[$weight], $text);
}

function rounded_box(\GdImage $im, int $x1, int $y1, int $x2, int $y2, int $r, int $color): void
{
    imagefilledrectangle($im, $x1 + $r, $y1, $x2 - $r, $y2, $color);
    imagefilledrectangle($im, $x1, $y1 + $r, $x2, $y2 - $r, $color);
    foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy]) {
        imagefilledellipse($im, $cx, $cy, $r * 2, $r * 2, $color);
    }
}

/** A tick or a cross, drawn: a font may lack the glyph. */
function draw_mark(\GdImage $im, int $cx, int $cy, int $size, bool $ok, string $hex): void
{
    imagesetthickness($im, max(3, (int) round($size / 4)));
    $c = film_color($im, $hex);
    if ($ok) {
        imageline($im, $cx - $size, $cy, $cx - (int) ($size / 3), $cy + (int) ($size * 0.7), $c);
        imageline($im, $cx - (int) ($size / 3), $cy + (int) ($size * 0.7), $cx + $size, $cy - (int) ($size * 0.7), $c);
    } else {
        imageline($im, $cx - $size, $cy - $size, $cx + $size, $cy + $size, $c);
        imageline($im, $cx - $size, $cy + $size, $cx + $size, $cy - $size, $c);
    }
    imagesetthickness($im, 1);
}

function minutes(float $seconds): string
{
    $s = (int) round($seconds);
    return $s < 60 ? "$s s" : intdiv($s, 60) . ' min ' . ($s % 60) . ' s';
}

function film_canvas(bool $transparent): \GdImage
{
    $im = imagecreatetruecolor(FILM_W, FILM_H);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    imagefilledrectangle($im, 0, 0, FILM_W, FILM_H, $transparent ? film_color($im, '#000000', 127) : film_color($im, '#0d1117'));
    imagealphablending($im, true);
    return $im;
}

/** The frame drawn over the recording during one step: who and what on top, the step and what to look for below. */
function step_overlay(array $fonts, array $t, string $project, int $index, ?string $waited, ?string $caption = null): \GdImage
{
    $im = film_canvas(true);
    $steps = $t['steps'];
    $step = $steps[$index];
    $n = count($steps);
    $ok = $step['result'] === 'pass';

    imagefilledrectangle($im, 0, 0, FILM_W, FILM_HEADER, film_color($im, '#161b22'));
    draw_text($im, $fonts, 'bold', 22, 32, 46, '#e6edf3', $project);
    draw_text($im, $fonts, 'regular', 22, 32 + text_width($fonts['bold'], 22, $project) + 20, 46, '#8b949e', wrap_text($fonts['regular'], 22, (string) $t['title'], 1100, 1)[0] ?? '');
    $segment = min(56, (int) floor(520 / $n));
    $left = FILM_W - 32 - $n * $segment;
    if (!empty($step['where'])) {
        // Where the viewer is: a journey often crosses from one site or screen to another.
        $where = 'SHOWING  ' . strtoupper((string) $step['where']);
        $w = text_width($fonts['bold'], 16, $where) + 36;
        rounded_box($im, $left - $w - 28, 18, $left - 28, 54, 10, film_color($im, '#1f6feb'));
        draw_text($im, $fonts, 'bold', 16, $left - $w - 10, 43, '#ffffff', $where);
    }
    foreach ($steps as $i => $s) {
        $color = $i < $index ? ($s['result'] === 'pass' ? '#3fb950' : '#f85149') : ($i === $index ? '#58a6ff' : '#30363d');
        rounded_box($im, $left + $i * $segment, 30, $left + ($i + 1) * $segment - 6, 42, 5, film_color($im, $color));
    }

    $top = FILM_H - FILM_BAR;
    imagefilledrectangle($im, 0, $top, FILM_W, FILM_H, film_color($im, '#161b22'));
    imagefilledrectangle($im, 0, $top, FILM_W, $top + 3, film_color($im, $ok ? '#3fb950' : '#f85149'));
    draw_text($im, $fonts, 'bold', 18, 40, $top + 40, '#58a6ff', 'STEP ' . ($index + 1) . " OF $n");
    draw_text($im, $fonts, 'bold', 34, 40, $top + 86, '#e6edf3', wrap_text($fonts['bold'], 34, (string) $step['name'], 1560, 1)[0] ?? '');
    draw_text($im, $fonts, 'regular', 23, 40, $top + 126, '#b1bac4', wrap_text($fonts['regular'], 23, (string) ($caption ?? $step['look_for']), 1560, 1)[0] ?? '');
    // The result: a pill with the word on the left and a drawn mark on the right.
    rounded_box($im, 1656, $top + 30, 1880, $top + 118, 16, film_color($im, $ok ? '#238636' : '#da3633'));
    draw_text($im, $fonts, 'bold', 26, 1682, $top + 85, '#ffffff', $ok ? 'PASS' : 'FAIL');
    draw_mark($im, 1836, $top + 74, 13, $ok, '#ffffff');

    if ($waited !== null) {
        $label = "Waited $waited with nothing changing on screen. Cut from this film.";
        $w = text_width($fonts['bold'], 24, $label) + 64;
        $x = (int) ((FILM_W - $w) / 2);
        rounded_box($im, $x, $top - 96, $x + $w, $top - 36, 14, film_color($im, '#1c2128'));
        draw_text($im, $fonts, 'bold', 24, $x + 32, $top - 56, '#d29922', $label);
    }
    return $im;
}

function title_card(array $fonts, array $t, string $project, string $date): \GdImage
{
    $im = film_canvas(false);
    draw_text($im, $fonts, 'bold', 24, 140, 180, '#58a6ff', strtoupper($project));
    $y = 280;
    foreach (wrap_text($fonts['bold'], 62, (string) $t['title'], 1640, 2) as $line) {
        draw_text($im, $fonts, 'bold', 62, 140, $y, '#e6edf3', $line);
        $y += 84;
    }
    $y += 10;
    draw_text($im, $fonts, 'bold', 20, 140, $y, '#8b949e', 'WHAT THIS SHOWS');
    $y += 48;
    foreach (wrap_text($fonts['regular'], 30, (string) $t['proves'], 1640, 3) as $line) {
        draw_text($im, $fonts, 'regular', 30, 140, $y, '#e6edf3', $line);
        $y += 46;
    }
    $y += 34;
    $shown = array_slice($t['steps'], 0, 7);
    foreach ($shown as $i => $step) {
        draw_text($im, $fonts, 'bold', 24, 140, $y, '#58a6ff', (string) ($i + 1));
        draw_text($im, $fonts, 'regular', 24, 190, $y, '#b1bac4', wrap_text($fonts['regular'], 24, (string) $step['name'], 1560, 1)[0] ?? '');
        $y += 40;
    }
    if (count($t['steps']) > count($shown)) {
        draw_text($im, $fonts, 'regular', 24, 190, $y, '#8b949e', 'and ' . (count($t['steps']) - count($shown)) . ' more');
    }
    draw_text($im, $fonts, 'regular', 20, 140, FILM_H - 70, '#8b949e', "Recorded $date. Waits are cut and marked where they were; the uncut take is kept with this film.");
    return $im;
}

/** What changed, side by side: the proof a viewer can check with their own eyes. */
function comparison_card(array $fonts, array $c, int $index, int $count, string $videoDir): \GdImage
{
    $im = film_canvas(false);
    $match = $c['result'] === 'match';
    draw_text($im, $fonts, 'bold', 20, 140, 130, '#58a6ff', 'WHAT CHANGED  ' . ($index + 1) . " OF $count");
    draw_text($im, $fonts, 'bold', 44, 140, 196, '#e6edf3', wrap_text($fonts['bold'], 44, (string) $c['title'], 1240, 1)[0] ?? '');
    if (!empty($c['expected'])) {
        draw_text($im, $fonts, 'regular', 24, 140, 246, '#b1bac4', wrap_text($fonts['regular'], 24, 'Expected: ' . $c['expected'], 1640, 1)[0] ?? '');
    }
    rounded_box($im, 1440, 110, 1780, 210, 18, film_color($im, $match ? '#238636' : '#da3633'));
    draw_mark($im, 1480, 160, 13, $match, '#ffffff');
    draw_text($im, $fonts, 'bold', 30, 1530, 175, '#ffffff', $match ? 'MATCH' : 'DIFFERS');
    // Wide pictures (a strip of a page) are stacked; others stand side by side.
    $sizes = array_map(fn ($side) => @getimagesize("$videoDir/" . $c[$side]['image']) ?: [4, 3], ['left', 'right']);
    $wide = min($sizes[0][0] / max(1, $sizes[0][1]), $sizes[1][0] / max(1, $sizes[1][1])) > 2.4;
    $boxes = $wide ? ['left' => [140, 320, 1640, 262], 'right' => [140, 630, 1640, 262]] : ['left' => [140, 340, 790, 560], 'right' => [990, 340, 790, 560]];
    foreach ($boxes as $side => [$x, $y, $bw, $bh]) {
        draw_text($im, $fonts, 'bold', 22, $x, $y - 20, '#8b949e', (string) ($c[$side]['label'] ?? ucfirst($side)));
        rounded_box($im, $x, $y, $x + $bw, $y + $bh, 12, film_color($im, '#161b22'));
        $file = "$videoDir/" . $c[$side]['image'];
        $shot = str_ends_with(strtolower($file), '.png') ? @imagecreatefrompng($file) : @imagecreatefromjpeg($file);
        if ($shot) {
            $scale = min(($bw - 24) / imagesx($shot), ($bh - 24) / imagesy($shot));
            $w = (int) (imagesx($shot) * $scale);
            $h = (int) (imagesy($shot) * $scale);
            imagecopyresampled($im, $shot, $x + (int) (($bw - $w) / 2), $y + (int) (($bh - $h) / 2), 0, 0, $w, $h, imagesx($shot), imagesy($shot));
        }
    }
    if (!empty($c['how'])) {
        draw_text($im, $fonts, 'regular', 22, 140, 960, '#8b949e', wrap_text($fonts['regular'], 22, 'How it was checked: ' . $c['how'], 1640, 1)[0] ?? '');
    }
    return $im;
}

function end_card(array $fonts, array $t, bool $proven, float $real, float $film, int $cuts, float $cutSeconds): \GdImage
{
    $im = film_canvas(false);
    rounded_box($im, 140, 120, 140 + ($proven ? 330 : 520), 220, 20, film_color($im, $proven ? '#238636' : '#da3633'));
    draw_text($im, $fonts, 'bold', 48, 172, 190, '#ffffff', $proven ? 'PROVEN' : 'NOT PROVEN');
    $y = 300;
    foreach (wrap_text($fonts['bold'], 40, (string) $t['title'], 1640, 2) as $line) {
        draw_text($im, $fonts, 'bold', 40, 140, $y, '#e6edf3', $line);
        $y += 58;
    }
    $y += 20;
    $shown = array_slice($t['steps'], 0, 9);
    foreach ($shown as $step) {
        $ok = $step['result'] === 'pass';
        draw_mark($im, 156, $y - 10, 11, $ok, $ok ? '#3fb950' : '#f85149');
        $text = (string) $step['name'] . (!$ok && !empty($step['note']) ? ': ' . $step['note'] : '');
        draw_text($im, $fonts, $ok ? 'regular' : 'bold', 26, 196, $y, $ok ? '#b1bac4' : '#f85149', wrap_text($fonts['regular'], 26, $text, 1560, 1)[0] ?? '');
        $y += 46;
    }
    if (count($t['steps']) > count($shown)) {
        draw_text($im, $fonts, 'regular', 24, 196, $y, '#8b949e', 'and ' . (count($t['steps']) - count($shown)) . ' more');
    }
    $facts = 'The real run took ' . minutes($real) . '. This film is ' . minutes($film) . ($cuts ? ": $cuts wait" . ($cuts === 1 ? '' : 's') . ' cut, ' . minutes($cutSeconds) . ' in all.' : ': nothing was cut.');
    draw_text($im, $fonts, 'regular', 22, 140, FILM_H - 110, '#e6edf3', $facts);
    draw_text($im, $fonts, 'regular', 20, 140, FILM_H - 70, '#8b949e', 'The uncut take is kept with this film as the proof.');
    return $im;
}

/** Problems that stop a film and warnings that do not. Returns [timeline or null, problems, warnings]. */
function read_timeline(string $videoDir): array
{
    $file = "$videoDir/timeline.json";
    if (!is_file($file)) {
        return [null, ['there is no timeline: ' . basename(dirname($videoDir)) . '/video/timeline.json. It holds "title", "proves" (what the journey shows, in one sentence) and "steps": each with "name", "look_for" (what the viewer should see), "result" (pass or fail), "clip" (a recording in the same folder), "start" and "end" in seconds, and "waits" for stretches the recorder knows were only waiting. The record-journey skill writes it.'], []];
    }
    $t = json_decode((string) file_get_contents($file), true);
    if (!is_array($t)) {
        return [null, ['video/timeline.json is not valid JSON'], []];
    }
    $problems = [];
    $warnings = [];
    foreach (['title' => 'what the journey is, as a person would say it', 'proves' => 'what the film shows, in one sentence'] as $key => $what) {
        if (!is_string($t[$key] ?? null) || trim($t[$key]) === '') {
            $problems[] = "\"$key\" is missing: $what";
        }
    }
    if (empty($t['steps']) || !is_array($t['steps'])) {
        $problems[] = 'the timeline has no steps';
        return [null, $problems, $warnings];
    }
    $durations = [];
    foreach ($t['steps'] as $i => $step) {
        $n = 'step ' . ($i + 1);
        if (!is_string($step['name'] ?? null) || trim($step['name']) === '') {
            $problems[] = "$n has no \"name\"";
        }
        if (!is_string($step['look_for'] ?? null) || trim($step['look_for']) === '') {
            $problems[] = "$n has no \"look_for\": one line that tells the viewer what to watch for";
        } elseif (strlen($step['look_for']) > LOOK_FOR_MAX) {
            $warnings[] = "$n: \"look_for\" is " . strlen($step['look_for']) . ' characters; past ' . LOOK_FOR_MAX . ' it is cut in the caption bar';
        }
        if (!in_array($step['result'] ?? null, ['pass', 'fail'], true)) {
            $problems[] = "$n: \"result\" is pass or fail";
        }
        $start = $step['start'] ?? null;
        $end = $step['end'] ?? null;
        $timed = is_numeric($start) && is_numeric($end) && (float) $end > (float) $start;
        if (!$timed) {
            $problems[] = "$n: \"end\" must come after \"start\", both in seconds from the start of the clip";
        }
        foreach ((array) ($step['moments'] ?? []) as $moment) {
            if (!is_numeric($moment['at'] ?? null) || !is_string($moment['text'] ?? null) || trim($moment['text']) === '') {
                $problems[] = "$n: a moment needs \"at\" (seconds into the clip) and \"text\" (what happens then)";
            } elseif ($timed && ((float) $moment['at'] < (float) $start || (float) $moment['at'] > (float) $end)) {
                $problems[] = "$n: the moment at {$moment['at']} s is outside the step ({$start} to {$end} s)";
            }
        }
        $clip = (string) ($step['clip'] ?? '');
        if ($clip === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $clip) || !is_file("$videoDir/$clip")) {
            $problems[] = "$n: the clip \"$clip\" is not in the run's video folder";
            continue;
        }
        if (!$timed) {
            continue;
        }
        if ((float) $end - (float) $start < 1.5) {
            $warnings[] = "$n lasts under 1.5 seconds: too short to read its caption";
        }
        if (!isset($durations[$clip])) {
            [$code, $out] = run(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=width:format=duration', '-of', 'json', "$videoDir/$clip"], null, 60);
            $info = $code === 0 ? json_decode($out, true) : null;
            $durations[$clip] = is_array($info) ? [(float) ($info['format']['duration'] ?? 0), (int) ($info['streams'][0]['width'] ?? 0)] : [0.0, 0];
            if ($durations[$clip][1] > 0 && $durations[$clip][1] < 1280) {
                $warnings[] = "the clip $clip is {$durations[$clip][1]} pixels wide: under 1280 it looks soft in a film of 1920";
            }
        }
        if ($durations[$clip][0] > 0 && (float) $end > $durations[$clip][0] + 0.5) {
            $problems[] = "$n ends at {$end} s but the clip $clip is only " . round($durations[$clip][0], 1) . ' s long';
        }
    }
    foreach ((array) ($t['comparisons'] ?? []) as $i => $c) {
        $n = 'comparison ' . ($i + 1);
        if (!is_string($c['title'] ?? null) || trim($c['title']) === '') {
            $problems[] = "$n has no \"title\": what changed";
        }
        if (!in_array($c['result'] ?? null, ['match', 'differs'], true)) {
            $problems[] = "$n: \"result\" is match or differs";
        }
        foreach (['left', 'right'] as $side) {
            $image = (string) ($c[$side]['image'] ?? '');
            if ($image === '' || !preg_match('/^[A-Za-z0-9._-]+\.(png|jpe?g)$/i', $image) || !is_file("$videoDir/$image")) {
                $problems[] = "$n: the $side picture \"$image\" is not a PNG or JPEG in the run's video folder";
            }
        }
    }
    $t['durations'] = array_map(fn ($d) => $d[0], $durations);
    return [$problems ? null : $t, $problems, $warnings];
}

/**
 * Stretches of a clip where nothing on screen changes: [[start, end], ...].
 *
 * Judged by the largest change between two frames, not the average: typing one letter or moving the
 * pointer changes few pixels but changes them a lot, while a video codec's noise changes many pixels a
 * little. An average-based detector calls typing "frozen" and would cut real action out of the film.
 */
function still_stretches(string $clip, float $duration, float $min, int $change): array
{
    $rate = 5;
    [, $out] = run(['ffmpeg', '-hide_banner', '-nostats', '-v', 'error', '-i', $clip, '-vf',
        "fps=$rate,scale=480:300:flags=area,format=gray,tblend=all_mode=difference,signalstats,metadata=print:key=lavfi.signalstats.YMAX:file=-", '-an', '-f', 'null', '-'], null, 1800);
    preg_match_all('/pts_time:([0-9.]+)\s+lavfi\.signalstats\.YMAX=([0-9.]+)/', $out, $m, PREG_SET_ORDER);
    $stretches = [];
    $open = null;
    $last = 0.0;
    foreach ($m as [, $at, $max]) {
        $at = (float) $at;
        if ((float) $max <= $change) {
            // This frame equals the one before it: the stillness began at that earlier frame.
            $open ??= max(0.0, $at - 1 / $rate);
        } elseif ($open !== null) {
            $stretches[] = [$open, $at - 1 / $rate];
            $open = null;
        }
        $last = $at;
    }
    if ($open !== null) {
        $stretches[] = [$open, min($duration, $last)];
    }
    return array_values(array_filter($stretches, fn ($s) => $s[1] - $s[0] >= $min));
}

/** One step as pieces of its clip: ['from', 'length', 'waited' => seconds cut after this piece, or null]. */
function step_pieces(array $step, array $cuts): array
{
    $start = (float) $step['start'];
    $end = (float) $step['end'];
    $inside = [];
    foreach ($cuts as [$a, $b]) {
        $a = max($a, $start);
        $b = min($b, $end) - WAIT_LEAD;
        if ($b - $a > WAIT_KEPT + 1.0) {
            $inside[] = [$a, $b];
        }
    }
    sort($inside);
    $merged = [];
    foreach ($inside as [$a, $b]) {
        if ($merged && $a <= $merged[count($merged) - 1][1] + 0.3) {
            $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $b);
        } else {
            $merged[] = [$a, $b];
        }
    }
    $pieces = [];
    $at = $start;
    foreach ($merged as [$a, $b]) {
        if ($a - $at > 0.2) {
            $pieces[] = ['from' => $at, 'length' => $a - $at, 'waited' => null];
        }
        $pieces[] = ['from' => $a, 'length' => WAIT_KEPT, 'waited' => $b - $a];
        $at = $b;
    }
    if ($end - $at > 0.2) {
        $pieces[] = ['from' => $at, 'length' => $end - $at, 'waited' => null];
    }
    return $pieces;
}

/** Split a step's pieces where a new moment begins, and give each piece the caption that holds then. */
function caption_pieces(array $pieces, array $moments, string $fallback): array
{
    usort($moments, fn ($a, $b) => (float) $a['at'] <=> (float) $b['at']);
    $captionAt = function (float $time) use ($moments, $fallback): string {
        $caption = $fallback;
        foreach ($moments as $moment) {
            if ((float) $moment['at'] <= $time + 0.05) {
                $caption = (string) $moment['text'];
            }
        }
        return $caption;
    };
    $out = [];
    foreach ($pieces as $piece) {
        if ($piece['waited'] !== null) {
            $out[] = $piece + ['caption' => $captionAt($piece['from'])];
            continue;
        }
        $from = $piece['from'];
        $end = $piece['from'] + $piece['length'];
        foreach ($moments as $moment) {
            $at = (float) $moment['at'];
            if ($at > $from + 0.4 && $at < $end - 0.4) {
                $out[] = ['from' => $from, 'length' => $at - $from, 'waited' => null, 'caption' => $captionAt($from)];
                $from = $at;
            }
        }
        $out[] = ['from' => $from, 'length' => $end - $from, 'waited' => null, 'caption' => $captionAt($from)];
    }
    return $out;
}

function cmd_video(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $slug = (string) ($opts['_'][0] ?? stop('usage: muster video <slug> [check] [--no-freeze-cut]: one edited film from the run\'s video/timeline.json and its clips', 2));
    $dir = find_run($ws, $slug) ?? stop("no run called $slug under runs/. Create it with: muster run $slug", 2);
    $videoDir = "$dir/video";
    $rel = substr($videoDir, strlen($ws) + 1);

    [$t, $problems, $warnings] = read_timeline($videoDir);
    foreach ($warnings as $line) {
        out("WARN     $line");
    }
    foreach ($problems as $line) {
        out("PROBLEM  $line");
    }
    if ($t === null) {
        out('No film can be made until the timeline is right.');
        return 1;
    }
    if (($opts['_'][1] ?? null) === 'check') {
        out('The timeline is complete: ' . count($t['steps']) . ' step(s), ' . count($t['durations']) . ' clip(s). Make the film with: muster video ' . $slug);
        return 0;
    }

    $fonts = film_fonts($config);
    $missing = array_filter([
        run(['ffmpeg', '-version'])[0] === 0 ? null : 'ffmpeg is not installed',
        function_exists('imagettftext') ? null : 'PHP has no GD with FreeType, which draws the captions',
        $fonts !== null ? null : 'no font was found for the captions: name one as "video": {"font": "<file.ttf>", "font_bold": "<file.ttf>"} in project/muster.json',
    ]);
    if ($missing) {
        out('The film was not made: ' . implode('; ', $missing) . '. Report the journey film as not made; the raw take is still the proof.');
        return 1;
    }
    [, $encoders] = run(['ffmpeg', '-hide_banner', '-encoders']);
    $encoder = str_contains($encoders, ' libx264 ') ? ['-c:v', 'libx264', '-preset', 'veryfast', '-crf', '18'] : (str_contains($encoders, 'h264_videotoolbox') ? ['-c:v', 'h264_videotoolbox', '-b:v', '6M'] : null);
    if ($encoder === null) {
        out('The film was not made: this ffmpeg has no H.264 encoder (libx264), so the result would not play everywhere.');
        return 1;
    }

    $build = "$videoDir/.build";
    run(['rm', '-rf', $build]);
    mkdir($build, 0777, true);
    $project = (string) ($config['name'] ?? 'Project');
    $settings = ($config['video'] ?? []) + ['still_seconds' => 3, 'still_change' => 24];
    $encode = function (array $input, string $overlay, string $out) use ($encoder): bool {
        $filter = '[0:v]fps=' . FILM_FPS . ',scale=' . (FILM_W - 48) . ':' . (FILM_H - FILM_HEADER - FILM_BAR - 24) . ':force_original_aspect_ratio=decrease:force_divisible_by=2:flags=lanczos,'
            . 'pad=' . FILM_W . ':' . FILM_H . ':(ow-iw)/2:' . (FILM_HEADER + 12) . '+(' . (FILM_H - FILM_HEADER - FILM_BAR - 24) . '-ih)/2:color=0x0d1117,setsar=1[v];[v][1:v]overlay=0:0,format=yuv420p';
        [$code] = run(array_merge(['ffmpeg', '-v', 'error', '-y'], $input, ['-i', $overlay, '-filter_complex', $filter, '-an', '-r', (string) FILM_FPS], $encoder, ['-video_track_timescale', '15360', $out]), null, 1800);
        return $code === 0 && is_file($out);
    };
    $card = function (\GdImage $im, string $name, float $seconds) use ($build, $encoder): ?string {
        imagepng($im, "$build/$name.png");
        [$code] = run(array_merge(['ffmpeg', '-v', 'error', '-y', '-loop', '1', '-t', (string) $seconds, '-i', "$build/$name.png", '-vf', 'fps=' . FILM_FPS . ',format=yuv420p', '-an', '-r', (string) FILM_FPS], $encoder, ['-video_track_timescale', '15360', "$build/$name.mp4"]), null, 300);
        return $code === 0 ? "$build/$name.mp4" : null;
    };

    $frozen = [];
    foreach ($t['durations'] as $clip => $duration) {
        $frozen[$clip] = empty($opts['no-freeze-cut']) ? still_stretches("$videoDir/$clip", $duration, (float) $settings['still_seconds'], (int) $settings['still_change']) : [];
    }

    $parts = [];
    $real = 0.0;
    $comparisons = array_values((array) ($t['comparisons'] ?? []));
    $filmSeconds = CARD_SECONDS['title'] + CARD_SECONDS['end'] + count($comparisons) * CARD_SECONDS['comparison'];
    $cursor = CARD_SECONDS['title'];
    $chapters = [['Introduction', 0.0]];
    $cuts = 0;
    $cutSeconds = 0.0;
    $frames = [];
    $failed = false;
    $date = date('j F Y');
    $parts[] = $card(title_card($fonts, $t, $project, $date), 'title', CARD_SECONDS['title']) ?? $failed = true;
    imagejpeg(title_card($fonts, $t, $project, $date), "$videoDir/poster.jpg", 88);
    foreach ($t['steps'] as $i => $step) {
        $real += (float) $step['end'] - (float) $step['start'];
        $chapters[] = [($i + 1) . '. ' . $step['name'], $cursor];
        $logged = array_map(fn ($w) => [(float) $w[0], (float) $w[1]], array_filter((array) ($step['waits'] ?? []), fn ($w) => is_array($w) && count($w) === 2));
        foreach (caption_pieces(step_pieces($step, array_merge($frozen[$step['clip']] ?? [], $logged)), (array) ($step['moments'] ?? []), (string) $step['look_for']) as $p => $piece) {
            $waited = $piece['waited'];
            $overlay = "$build/overlay-$i-$p.png";
            imagepng(step_overlay($fonts, $t, $project, $i, $waited === null ? null : minutes($waited), $piece['caption']), $overlay);
            $out = "$build/piece-$i-$p.mp4";
            if (!$encode(['-ss', (string) round($piece['from'], 3), '-t', (string) round($piece['length'], 3), '-i', "$videoDir/{$step['clip']}"], $overlay, $out)) {
                $failed = true;
                break 2;
            }
            $parts[] = $out;
            $filmSeconds += $piece['length'];
            $cursor += $piece['length'];
            if ($waited !== null) {
                $cuts++;
                $cutSeconds += $waited - WAIT_KEPT;
            } elseif (!isset($frames[$i])) {
                $frames[$i] = [$out, $piece['length'] / 2];
            }
        }
    }
    $proven = !in_array('fail', array_column($t['steps'], 'result'), true) && !in_array('differs', array_column($comparisons, 'result'), true);
    foreach ($failed ? [] : $comparisons as $k => $c) {
        if ($k === 0) {
            $chapters[] = ['What changed, side by side', $cursor];
        }
        $parts[] = $card(comparison_card($fonts, $c, $k, count($comparisons), $videoDir), "compare-$k", CARD_SECONDS['comparison']) ?? $failed = true;
        $cursor += CARD_SECONDS['comparison'];
    }
    $chapters[] = ['Result: ' . ($proven ? 'proven' : 'not proven'), $cursor];
    if (!$failed) {
        $parts[] = $card(end_card($fonts, $t, $proven, $real, $filmSeconds, $cuts, $cutSeconds), 'end', CARD_SECONDS['end']) ?? $failed = true;
    }
    if (!$failed) {
        file_put_contents("$build/list.txt", implode('', array_map(fn ($p) => "file '" . str_replace("'", "'\\''", (string) $p) . "'\n", $parts)));
        // Chapters, so a viewer can jump to a step in any player that shows them.
        $esc = fn (string $v): string => (string) preg_replace('/([=;#\\\\\n])/', '\\\\$1', $v);
        $meta = ";FFMETADATA1\ntitle=" . $esc((string) $t['title']) . "\n";
        foreach ($chapters as $k => [$title, $at]) {
            $until = $chapters[$k + 1][1] ?? $filmSeconds;
            $meta .= "[CHAPTER]\nTIMEBASE=1/1000\nSTART=" . (int) round($at * 1000) . "\nEND=" . (int) round($until * 1000) . "\ntitle=" . $esc((string) $title) . "\n";
        }
        file_put_contents("$build/meta.txt", $meta);
        [$code] = run(['ffmpeg', '-v', 'error', '-y', '-f', 'concat', '-safe', '0', '-i', "$build/list.txt", '-i', "$build/meta.txt", '-map', '0:v', '-map_metadata', '1', '-map_chapters', '1', '-c', 'copy', '-movflags', '+faststart', "$videoDir/film.mp4"], null, 600);
        $failed = $code !== 0;
    }
    if (!$failed) {
        // One frame per step on a sheet: what to look at before the film is shared.
        $cols = min(3, max(1, count($frames)));
        $rows = (int) ceil(count($frames) / $cols);
        $sheet = imagecreatetruecolor($cols * 640, $rows * 360);
        foreach (array_values($frames) as $k => [$file, $at]) {
            run(['ffmpeg', '-v', 'error', '-y', '-ss', (string) round($at, 2), '-i', $file, '-frames:v', '1', "$build/frame-$k.png"], null, 120);
            $frame = @imagecreatefrompng("$build/frame-$k.png");
            if ($frame) {
                imagecopyresampled($sheet, $frame, ($k % $cols) * 640, intdiv($k, $cols) * 360, 0, 0, 640, 360, FILM_W, FILM_H);
            }
        }
        imagejpeg($sheet, "$videoDir/sheet.jpg", 85);
    }
    run(['rm', '-rf', $build]);
    if ($failed) {
        out('The film was not made: ffmpeg could not cut or join the clips. Run it by hand on one clip to see why. The raw take is still the proof.');
        return 1;
    }

    $run = read_json("$dir/run.json");
    $run['video'] = ['film' => 'video/film.mp4', 'result' => $proven ? 'proven' : 'not proven', 'real_seconds' => round($real, 1), 'film_seconds' => round($filmSeconds, 1), 'cuts' => $cuts, 'made' => date('c')];
    write_json("$dir/run.json", $run);
    out("film     $rel/film.mp4 (" . ($proven ? 'PROVEN' : 'NOT PROVEN: a step failed or a comparison differs') . ')');
    out('The real run took ' . minutes($real) . '; the film is ' . minutes($filmSeconds) . ". Cut: $cuts wait" . ($cuts === 1 ? '' : 's') . ', ' . minutes($cutSeconds) . ', each marked on screen.');
    out("Before it is shared, look at $rel/sheet.jpg: every caption readable, nothing private on screen.");
    if ($filmSeconds > 300) {
        out('WARN     the film is over 5 minutes: few people watch that. Split the journey, or log the waits the recorder knows about ("waits").');
    }
    return 0;
}
