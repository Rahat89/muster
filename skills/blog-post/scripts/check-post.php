<?php
/**
 * House-style check for one blog post: a Markdown file with YAML front matter.
 *
 * It checks what a program can check. It cannot judge voice, accuracy or whether the post has a point:
 * read the draft against the skill's reference files for that.
 *
 * Usage: php check-post.php <post.md> [options]
 *   --keyword "<phrase>"    the primary keyword; checked in the title, description, first paragraph, one H2
 *   --desc-min N            description length to aim for, lowest (default 140)
 *   --desc-max N            description length to aim for, highest (default 165)
 *   --desc-hard-max N       description length that is an error (default 170)
 *   --faq-min N             fewest FAQ entries (default 0: not checked)
 *   --faq-in frontmatter|body   where FAQ entries live (default frontmatter)
 *   --min-images N          fewest images in the body (default 0: not checked)
 *   --spelling us|gb|none   which spelling the project writes (default none: not checked)
 *   --title-case on|off     whether the title is Title Case (default on)
 *   --allow-em-dash         do not report em dashes
 *
 * Exit code: 0 with no errors, 1 with errors, 2 for a usage problem.
 */
declare(strict_types=1);

$args = array_slice($argv, 1);
$file = null;
$opt = ['keyword' => null, 'desc-min' => 140, 'desc-max' => 165, 'desc-hard-max' => 170, 'faq-min' => 0, 'faq-in' => 'frontmatter', 'min-images' => 0, 'spelling' => 'none', 'title-case' => 'on', 'allow-em-dash' => false];
for ($i = 0; $i < count($args); $i++) {
    $a = $args[$i];
    if ($a === '--allow-em-dash') {
        $opt['allow-em-dash'] = true;
    } elseif (str_starts_with($a, '--') && array_key_exists(substr($a, 2), $opt) && isset($args[$i + 1])) {
        $key = substr($a, 2);
        $opt[$key] = is_int($opt[$key]) ? (int) $args[++$i] : $args[++$i];
    } elseif (!str_starts_with($a, '--') && $file === null) {
        $file = $a;
    } else {
        fwrite(STDERR, "check-post: unknown or incomplete option: $a\n");
        $file = null;
        break;
    }
}
if ($file === null || !is_file($file)) {
    fwrite(STDERR, "Usage: php check-post.php <post.md> [--keyword \"<phrase>\"] [--faq-min N] [--min-images N] [--spelling us|gb|none]\n       See the top of this file for every option.\n");
    exit(2);
}

$raw = str_replace("\r\n", "\n", (string) file_get_contents($file));
$errors = [];
$warns = [];

if (!preg_match('/^---\n(.*?)\n---\n(.*)$/s', $raw, $m)) {
    echo "ERROR  no front matter: the file must start with a block between two --- lines\n";
    echo basename($file) . ": 1 error\n";
    exit(1);
}
[, $front, $body] = $m;
$bodyStart = substr_count($front, "\n") + 4; // the file line number of the body's first line

$field = function (string $name) use ($front): ?string {
    if (!preg_match('/^' . preg_quote($name, '/') . ':[ \t]*(.*)$/m', $front, $m)) {
        return null;
    }
    $value = trim($m[1]);
    return preg_match('/^(["\'])(.*)\1$/s', $value, $q) ? $q[2] : $value;
};

// Lines inside fenced code blocks are not prose.
$lines = explode("\n", $body);
$inCode = [];
$fenced = false;
foreach ($lines as $n => $line) {
    if (preg_match('/^\s*(```|~~~)/', $line)) {
        $inCode[$n] = true;
        $fenced = !$fenced;
        continue;
    }
    $inCode[$n] = $fenced;
}
$lineNo = fn (int $n): int => $n + $bodyStart;

// Title
$title = $field('title');
$small = ['a', 'an', 'the', 'and', 'but', 'or', 'for', 'nor', 'so', 'yet', 'as', 'at', 'by', 'in', 'of', 'off', 'on', 'per', 'to', 'up', 'via', 'vs'];
if ($title === null || $title === '') {
    $errors[] = 'front matter has no title';
} elseif ($opt['title-case'] === 'on') {
    $words = preg_split('/\s+/', $title);
    $bad = [];
    foreach ($words as $i => $word) {
        $bare = trim($word, '"\'()[]:,.!?');
        if ($bare === '' || !preg_match('/[A-Za-z]/', $bare)) {
            continue;
        }
        $edge = $i === 0 || $i === count($words) - 1 || str_ends_with($words[$i - 1], ':');
        if (in_array(strtolower($bare), $small, true) && !$edge) {
            continue;
        }
        if (!preg_match('/[A-Z]/', $bare)) {
            $bad[] = $bare;
        }
    }
    if ($bad) {
        $warns[] = 'title is not in title case: capitalize ' . implode(', ', array_map(fn ($w) => "\"$w\"", $bad));
    }
}

// Description
$description = $field('description');
if ($description === null || $description === '') {
    $errors[] = 'front matter has no description';
} else {
    $len = mb_strlen($description);
    if ($len > $opt['desc-hard-max']) {
        $errors[] = "description is $len characters; the most allowed is {$opt['desc-hard-max']}";
    } elseif ($len < $opt['desc-min'] || $len > $opt['desc-max']) {
        $warns[] = "description is $len characters; aim for {$opt['desc-min']} to {$opt['desc-max']}";
    }
}

// Unquoted values with a colon are misread by YAML.
foreach (explode("\n", $front) as $line) {
    if (preg_match('/^\s*(?:-\s*)?([A-Za-z_][\w-]*):[ \t]+(.+)$/', $line, $m)) {
        $value = trim($m[2]);
        if (!preg_match('/^["\'\[{|>]/', $value) && str_contains($value, ': ')) {
            $warns[] = "front matter \"{$m[1]}\" has an unquoted value with a colon; put it in quotes";
        }
    }
}

// Body structure
$headings = [];
$images = 0;
foreach ($lines as $n => $line) {
    if ($inCode[$n]) {
        continue;
    }
    if (preg_match('/^# \S/', $line)) {
        $errors[] = 'line ' . $lineNo($n) . ': an H1 in the body; the layout shows the title as the H1';
    }
    if (preg_match('/^(#{2,6})\s+(.+?)\s*#*$/', $line, $m)) {
        $headings[$n] = ['level' => strlen($m[1]), 'text' => $m[2]];
        if (preg_match('/^(conclusion|final thoughts|in conclusion|summary|wrapping up)\b/i', $m[2])) {
            $warns[] = 'line ' . $lineNo($n) . ": heading \"{$m[2]}\"; end on what the reader should do next, with a heading that says so";
        }
    }
    $images += preg_match_all('/!\[[^\]]*\]\(|<img\b/i', $line);
    if (!$opt['allow-em-dash'] && str_contains($line, '—')) {
        $errors[] = 'line ' . $lineNo($n) . ': em dash; use a comma, a colon, a period or parentheses';
    }
}
if ($opt['min-images'] > 0 && $images < $opt['min-images']) {
    $warns[] = "the body has $images image" . ($images === 1 ? '' : 's') . "; this project asks for at least {$opt['min-images']}";
}

// The line of text that follows each heading
$isText = fn (string $l): bool => trim($l) !== '' && !preg_match('/^\s*(#|!\[|<|\||[-*+] |\d+\. |>)/', $l);
foreach ($headings as $n => $h) {
    for ($j = $n + 1; $j < count($lines); $j++) {
        if (trim($lines[$j]) === '') {
            continue;
        }
        if (!$inCode[$j] && $isText($lines[$j]) && preg_match('/^\s*(It|This|That|These|Those|They)\b/', $lines[$j], $m)) {
            $warns[] = 'line ' . $lineNo($j) . ": the section \"{$h['text']}\" opens with \"{$m[1]}\"; name the subject so the sentence can be quoted alone";
        }
        break;
    }
}

// FAQ
$faqHeading = null;
foreach ($headings as $n => $h) {
    if (preg_match('/^(frequently asked questions|faqs?|quick answers|common questions)\b/i', $h['text'])) {
        $faqHeading = $n;
    }
}
if ($opt['faq-min'] > 0) {
    if ($opt['faq-in'] === 'frontmatter') {
        $count = preg_match_all('/^\s*-\s*question:/m', $front);
        if ($faqHeading !== null) {
            $warns[] = 'line ' . $lineNo($faqHeading) . ': a FAQ section in the body; this project keeps FAQ entries in front matter';
        }
    } else {
        $count = 0;
        foreach ($headings as $n => $h) {
            $count += ($faqHeading !== null && $n > $faqHeading && str_ends_with($h['text'], '?')) ? 1 : 0;
        }
    }
    if ($count < $opt['faq-min']) {
        $warns[] = "$count FAQ entr" . ($count === 1 ? 'y' : 'ies') . "; this project asks for at least {$opt['faq-min']}";
    }
}

// Keyword placement
if ($opt['keyword'] !== null && $opt['keyword'] !== '') {
    $kw = $opt['keyword'];
    $has = fn (?string $text): bool => $text !== null && mb_stripos($text, $kw) !== false;
    $firstParagraph = null;
    foreach ($lines as $n => $line) {
        if (!$inCode[$n] && $isText($line)) {
            $firstParagraph = $line;
            break;
        }
    }
    $h2 = implode("\n", array_map(fn ($h) => $h['text'], array_filter($headings, fn ($h) => $h['level'] === 2)));
    foreach (['the title' => $title, 'the description' => $description, 'the first paragraph' => $firstParagraph, 'any H2 heading' => $h2] as $place => $text) {
        if (!$has($text)) {
            $warns[] = "the keyword \"$kw\" is not in $place";
        }
    }
}

// Words and phrases, in prose lines only
$stock = '/\b(delve[sd]?|seamless(ly)?|robust|leverag(e|es|ed|ing)|game[- ]changer|unlock(s|ed|ing)?|elevate[sd]?|empower(s|ed|ing)?|supercharge[sd]?|streamline[sd]?|cutting[- ]edge|ever[- ]evolving|in today\'s|it\'s important to note|it is important to note|whether you\'re an? [^.,]+ or an? )/i';
$british = ['colour' => 'color', 'honour' => 'honor', 'favourite' => 'favorite', 'organise' => 'organize', 'recognise' => 'recognize', 'synchronise' => 'synchronize', 'cancelled' => 'canceled', 'centre' => 'center', 'catalogue' => 'catalog', 'theatre' => 'theater', 'behaviour' => 'behavior', 'judgement' => 'judgment', 'customise' => 'customize', 'analyse' => 'analyze'];
$spelling = match ($opt['spelling']) {
    'us' => $british,
    'gb' => array_flip($british),
    default => [],
};
foreach ($lines as $n => $line) {
    if ($inCode[$n]) {
        continue;
    }
    if (preg_match_all($stock, $line, $m)) {
        foreach (array_unique($m[0]) as $phrase) {
            $warns[] = 'line ' . $lineNo($n) . ": stock phrase \"" . trim($phrase) . '"; say the plain thing';
        }
    }
    foreach ($spelling as $from => $to) {
        if (preg_match('/\b' . $from . '/i', $line)) {
            $warns[] = 'line ' . $lineNo($n) . ": spelling \"$from\"; this project writes \"$to\"";
        }
    }
}

$prose = preg_replace(['/```.*?```/s', '/<[^>]+>/', '/!\[[^\]]*\]\([^)]*\)/'], ' ', $body);
$wordCount = count(array_filter(preg_split('/\s+/', (string) $prose), fn ($w) => preg_match('/[A-Za-z0-9]/', $w)));

foreach ($errors as $e) {
    echo "ERROR  $e\n";
}
foreach ($warns as $w) {
    echo "WARN   $w\n";
}
echo basename($file) . ": $wordCount words, " . count($errors) . ' error' . (count($errors) === 1 ? '' : 's') . ', ' . count($warns) . ' warning' . (count($warns) === 1 ? '' : 's') . "\n";
exit($errors ? 1 : 0);
