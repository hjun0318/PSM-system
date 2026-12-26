<?php
/**
 * SVG chart builders for the PDF reports (DomPDF renders SVG images through php-svg-lib).
 * Every function returns an <img> tag with the chart embedded as a data URI, so no JavaScript
 * or external library is needed and the same chart works in all report types.
 */
if (!defined('PSM_REPORT_RENDERER')) {
    exit('Direct access not allowed.');
}

function psm_chart_esc($s) {
    return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function psm_chart_img($svg_body, $w, $h, $display_w = null) {
    $display_w = $display_w ?: $w;
    $display_h = round($h * $display_w / $w);
    $svg = '<?xml version="1.0" encoding="UTF-8"?>'
         . '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '" font-family="Helvetica, Arial, sans-serif">'
         . $svg_body . '</svg>';
    return '<img src="data:image/svg+xml;base64,' . base64_encode($svg) . '" style="width: ' . $display_w . 'px; height: ' . $display_h . 'px;" alt="chart">';
}

function psm_chart_text($x, $y, $txt, $size = 9, $color = '#475569', $anchor = 'start', $weight = 'normal') {
    return '<text x="' . round($x, 1) . '" y="' . round($y, 1) . '" font-size="' . $size . '" fill="' . $color . '" text-anchor="' . $anchor . '" font-weight="' . $weight . '">' . psm_chart_esc($txt) . '</text>';
}

/** Choose a "nice" time step (minutes) so that an axis has about $target ticks. */
function psm_chart_time_step($span_sec, $target = 6) {
    foreach ([1, 2, 5, 10, 15, 20, 30, 60, 120] as $m) {
        if ($span_sec / ($m * 60) <= $target) return $m * 60;
    }
    return 240 * 60;
}

/**
 * Chart 1 - Check-in timeline: cumulative number of students present over time.
 * $times: unix timestamps of check-ins. $start_ts: exam start. $total: enrolled students.
 */
function psm_chart_checkin_timeline(array $times, $start_ts, $end_ts, $total, $w = 470, $h = 175) {
    sort($times);
    $pl = 34; $pr = 14; $pt = 16; $pb = 30;
    $cw = $w - $pl - $pr; $ch = $h - $pt - $pb;
    $t0 = min($start_ts - 15 * 60, $times ? $times[0] - 60 : $start_ts - 15 * 60);
    $t1 = max($start_ts + 30 * 60, $times ? end($times) + 5 * 60 : $start_ts + 30 * 60);
    if ($t1 <= $t0) $t1 = $t0 + 3600;
    $ymax = max(1, $total);
    $X = function ($t) use ($t0, $t1, $pl, $cw) { return $pl + ($t - $t0) / ($t1 - $t0) * $cw; };
    $Y = function ($v) use ($ymax, $pt, $ch) { return $pt + $ch - $v / $ymax * $ch; };

    $s = '<rect x="0" y="0" width="' . $w . '" height="' . $h . '" fill="#ffffff"/>';
    // horizontal grid + y labels
    $ystep = max(1, (int)ceil($ymax / 5));
    for ($v = 0; $v <= $ymax; $v += $ystep) {
        $y = $Y($v);
        $s .= '<line x1="' . $pl . '" y1="' . round($y, 1) . '" x2="' . ($pl + $cw) . '" y2="' . round($y, 1) . '" stroke="#e2e8f0" stroke-width="0.8"/>';
        $s .= psm_chart_text($pl - 5, $y + 3, $v, 8, '#64748b', 'end');
    }
    // x ticks
    $step = psm_chart_time_step($t1 - $t0);
    for ($t = (int)(ceil($t0 / $step) * $step); $t <= $t1; $t += $step) {
        $x = $X($t);
        $s .= '<line x1="' . round($x, 1) . '" y1="' . ($pt + $ch) . '" x2="' . round($x, 1) . '" y2="' . ($pt + $ch + 3) . '" stroke="#94a3b8" stroke-width="0.8"/>';
        $s .= psm_chart_text($x, $pt + $ch + 13, date('g:i', $t), 8, '#64748b', 'middle');
    }
    $s .= '<line x1="' . $pl . '" y1="' . ($pt + $ch) . '" x2="' . ($pl + $cw) . '" y2="' . ($pt + $ch) . '" stroke="#94a3b8" stroke-width="1"/>';
    // enrolled reference line
    $ye = $Y($total);
    $s .= '<line x1="' . $pl . '" y1="' . round($ye, 1) . '" x2="' . ($pl + $cw) . '" y2="' . round($ye, 1) . '" stroke="#94a3b8" stroke-width="1" stroke-dasharray="4,3"/>';
    $s .= psm_chart_text($pl + $cw - 3, $ye - 3, 'Enrolled ' . $total, 8, '#64748b', 'end');
    // step line (cumulative present)
    $pts = [[$X($t0), $Y(0)]];
    $n = 0;
    foreach ($times as $t) {
        $x = $X($t);
        $pts[] = [$x, $Y($n)];
        $n++;
        $pts[] = [$x, $Y($n)];
    }
    $pts[] = [$X($t1), $Y($n)];
    $line = implode(' ', array_map(function ($p) { return round($p[0], 1) . ',' . round($p[1], 1); }, $pts));
    $area = $line . ' ' . round($X($t1), 1) . ',' . round($Y(0), 1) . ' ' . round($X($t0), 1) . ',' . round($Y(0), 1);
    $s .= '<polygon points="' . $area . '" fill="#10b981" fill-opacity="0.15" stroke="none"/>';
    $s .= '<polyline points="' . $line . '" fill="none" stroke="#059669" stroke-width="1.8"/>';
    // late zone + start marker
    $xs = $X($start_ts);
    $s .= '<rect x="' . round($xs, 1) . '" y="' . $pt . '" width="' . round($pl + $cw - $xs, 1) . '" height="' . $ch . '" fill="#f59e0b" fill-opacity="0.07"/>';
    $s .= '<line x1="' . round($xs, 1) . '" y1="' . ($pt - 4) . '" x2="' . round($xs, 1) . '" y2="' . ($pt + $ch) . '" stroke="#b45309" stroke-width="1.2" stroke-dasharray="3,2"/>';
    $s .= psm_chart_text($xs + 3, $pt + 4, 'Exam start ' . date('g:i A', $start_ts), 8, '#b45309', 'start', 'bold');
    $s .= psm_chart_text($pl + $cw / 2, $h - 3, 'Time', 8, '#64748b', 'middle');
    $s .= '<text x="9" y="' . ($pt + $ch / 2) . '" font-size="8" fill="#64748b" text-anchor="middle" transform="rotate(-90 9 ' . ($pt + $ch / 2) . ')">Students present</text>';
    return psm_chart_img($s, $w, $h);
}

/** Chart 2 - Donut chart. $segments: [[label, value, color], ...]. Centre shows $center_big / $center_small. */
function psm_chart_donut(array $segments, $center_big, $center_small, $size = 150) {
    $cx = $size / 2; $cy = $size / 2; $ro = $size / 2 - 4; $ri = $ro * 0.6;
    $total = array_sum(array_map(function ($s) { return max(0, $s[1]); }, $segments));
    $s = '<rect x="0" y="0" width="' . $size . '" height="' . $size . '" fill="#ffffff"/>';
    if ($total <= 0) {
        $s .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . (($ro + $ri) / 2) . '" fill="none" stroke="#e2e8f0" stroke-width="' . ($ro - $ri) . '"/>';
    } else {
        $a = -M_PI / 2;
        foreach ($segments as $seg) {
            $v = max(0, $seg[1]);
            if ($v <= 0) continue;
            if ($v >= $total) {   // full ring
                $s .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . (($ro + $ri) / 2) . '" fill="none" stroke="' . $seg[2] . '" stroke-width="' . ($ro - $ri) . '"/>';
                break;
            }
            $b = $a + $v / $total * 2 * M_PI;
            $large = ($b - $a) > M_PI ? 1 : 0;
            $p = function ($r, $ang) use ($cx, $cy) { return round($cx + $r * cos($ang), 2) . ',' . round($cy + $r * sin($ang), 2); };
            $s .= '<path d="M' . $p($ro, $a) . ' A' . $ro . ',' . $ro . ' 0 ' . $large . ' 1 ' . $p($ro, $b)
                . ' L' . $p($ri, $b) . ' A' . $ri . ',' . $ri . ' 0 ' . $large . ' 0 ' . $p($ri, $a) . ' Z" fill="' . $seg[2] . '" stroke="#ffffff" stroke-width="1.5"/>';
            $a = $b;
        }
    }
    $s .= psm_chart_text($cx, $cy + 4, $center_big, 17, '#0f172a', 'middle', 'bold');
    $s .= psm_chart_text($cx, $cy + 17, $center_small, 8, '#64748b', 'middle');
    return psm_chart_img($s, $size, $size);
}

/**
 * Chart 5 - Temporary leave timeline: one bar per leave from leave time to return time.
 * $rows: [[label, leave_ts, return_ts|null], ...]. Bars longer than $long_min minutes are highlighted.
 */
function psm_chart_leave_timeline(array $rows, $start_ts, $end_ts, $long_min = 15, $w = 715) {
    $row_h = 16; $pl = 150; $pr = 14; $pt = 8; $pb = 26;
    $h = $pt + $pb + max(1, count($rows)) * $row_h;
    $cw = $w - $pl - $pr;
    $t0 = $start_ts; $t1 = max($end_ts, $start_ts + 1800);
    foreach ($rows as $r) {
        $t0 = min($t0, $r[1]);
        $t1 = max($t1, $r[2] ?: $r[1]);
    }
    $X = function ($t) use ($t0, $t1, $pl, $cw) { return $pl + ($t - $t0) / max(1, $t1 - $t0) * $cw; };
    $s = '<rect x="0" y="0" width="' . $w . '" height="' . $h . '" fill="#ffffff"/>';
    $step = psm_chart_time_step($t1 - $t0, 8);
    for ($t = (int)(ceil($t0 / $step) * $step); $t <= $t1; $t += $step) {
        $x = round($X($t), 1);
        $s .= '<line x1="' . $x . '" y1="' . $pt . '" x2="' . $x . '" y2="' . ($h - $pb) . '" stroke="#e2e8f0" stroke-width="0.8"/>';
        $s .= psm_chart_text($x, $h - $pb + 12, date('g:i', $t), 8, '#64748b', 'middle');
    }
    foreach ($rows as $i => $r) {
        $y = $pt + $i * $row_h;
        $back = $r[2] ?: $end_ts;
        $mins = max(0, round(($back - $r[1]) / 60));
        $col = !$r[2] ? '#ef4444' : ($mins > $long_min ? '#f59e0b' : '#3b82f6');
        $x1 = $X($r[1]); $x2 = max($x1 + 2, $X($back));
        $s .= psm_chart_text($pl - 6, $y + 11, $r[0], 8, '#334155', 'end');
        $s .= '<rect x="' . round($x1, 1) . '" y="' . ($y + 3) . '" width="' . round($x2 - $x1, 1) . '" height="' . ($row_h - 6) . '" rx="2" fill="' . $col . '"/>';
        $lbl = $r[2] ? ($mins . ' min') : 'not returned';
        if ($x2 + 6 + strlen($lbl) * 4.6 > $w - $pr) {   // no room on the right: write the label inside the bar
            $s .= psm_chart_text($x2 - 4, $y + 11, $lbl, 8, '#ffffff', 'end', 'bold');
        } else {
            $s .= psm_chart_text($x2 + 4, $y + 11, $lbl, 8, $col, 'start', 'bold');
        }
    }
    $s .= '<line x1="' . $pl . '" y1="' . ($h - $pb) . '" x2="' . ($pl + $cw) . '" y2="' . ($h - $pb) . '" stroke="#94a3b8" stroke-width="1"/>';
    $xs = $X($start_ts);
    if ($xs >= $pl && $xs <= $pl + $cw) {
        $s .= '<line x1="' . round($xs, 1) . '" y1="' . $pt . '" x2="' . round($xs, 1) . '" y2="' . ($h - $pb) . '" stroke="#b45309" stroke-width="1" stroke-dasharray="3,2"/>';
    }
    return psm_chart_img($s, $w, $h);
}

/** Chart 6a - Attendance trend line. $points: [[label, rate_pct], ...] in time order. */
function psm_chart_trend(array $points, $w = 715, $h = 170, $target = 80) {
    $pl = 34; $pr = 16; $pt = 14; $pb = 30;
    $cw = $w - $pl - $pr; $ch = $h - $pt - $pb;
    $n = count($points);
    $X = function ($i) use ($n, $pl, $cw) { return $n <= 1 ? $pl + $cw / 2 : $pl + $i / ($n - 1) * $cw; };
    $Y = function ($v) use ($pt, $ch) { return $pt + $ch - $v / 100 * $ch; };
    $s = '<rect x="0" y="0" width="' . $w . '" height="' . $h . '" fill="#ffffff"/>';
    for ($v = 0; $v <= 100; $v += 20) {
        $y = round($Y($v), 1);
        $s .= '<line x1="' . $pl . '" y1="' . $y . '" x2="' . ($pl + $cw) . '" y2="' . $y . '" stroke="#e2e8f0" stroke-width="0.8"/>';
        $s .= psm_chart_text($pl - 5, $y + 3, $v . '%', 8, '#64748b', 'end');
    }
    $yt = round($Y($target), 1);
    $s .= '<line x1="' . $pl . '" y1="' . $yt . '" x2="' . ($pl + $cw) . '" y2="' . $yt . '" stroke="#f59e0b" stroke-width="1" stroke-dasharray="4,3"/>';
    $s .= psm_chart_text($pl + $cw - 2, $yt - 3, 'Target ' . $target . '%', 8, '#b45309', 'end');
    $pts = [];
    $every = max(1, (int)ceil($n / 10));
    foreach ($points as $i => $p) {
        $x = $X($i); $y = $Y($p[1]);
        $pts[] = round($x, 1) . ',' . round($y, 1);
        if ($i % $every === 0 || $i === $n - 1) {
            $s .= psm_chart_text($x, $pt + $ch + 13, $p[0], 7.5, '#64748b', 'middle');
        }
    }
    if ($n > 1) $s .= '<polyline points="' . implode(' ', $pts) . '" fill="none" stroke="#4f46e5" stroke-width="1.8"/>';
    foreach ($points as $i => $p) {
        $x = round($X($i), 1); $y = round($Y($p[1]), 1);
        $col = $p[1] >= $target ? '#10b981' : ($p[1] >= 50 ? '#f59e0b' : '#ef4444');
        $s .= '<circle cx="' . $x . '" cy="' . $y . '" r="3.2" fill="' . $col . '" stroke="#ffffff" stroke-width="1"/>';
        $s .= psm_chart_text($x, $y - 6, round($p[1]) . '%', 7.5, '#1e293b', 'middle', 'bold');
    }
    return psm_chart_img($s, $w, $h);
}

/**
 * Chart 6b - Grouped bar chart: attendance rate of each section in each session.
 * $groups: [group_label => [series_label => rate_pct]], $series: ordered series labels.
 */
function psm_chart_grouped_bars(array $groups, array $series, $w = 715, $h = 185) {
    $palette = ['#4f46e5', '#0ea5e9', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#14b8a6', '#64748b'];
    $pl = 34; $pr = 12; $pt = 22; $pb = 30;
    $cw = $w - $pl - $pr; $ch = $h - $pt - $pb;
    $ng = max(1, count($groups)); $ns = max(1, count($series));
    $gw = $cw / $ng; $bw = min(22, ($gw * 0.8) / $ns);
    $Y = function ($v) use ($pt, $ch) { return $pt + $ch - $v / 100 * $ch; };
    $s = '<rect x="0" y="0" width="' . $w . '" height="' . $h . '" fill="#ffffff"/>';
    for ($v = 0; $v <= 100; $v += 25) {
        $y = round($Y($v), 1);
        $s .= '<line x1="' . $pl . '" y1="' . $y . '" x2="' . ($pl + $cw) . '" y2="' . $y . '" stroke="#e2e8f0" stroke-width="0.8"/>';
        $s .= psm_chart_text($pl - 5, $y + 3, $v . '%', 8, '#64748b', 'end');
    }
    $gi = 0;
    foreach ($groups as $glabel => $vals) {
        $gx = $pl + $gi * $gw + ($gw - $bw * $ns) / 2;
        foreach (array_values($series) as $si => $sname) {
            if (!array_key_exists($sname, $vals) || $vals[$sname] === null) continue;
            $v = max(0, min(100, $vals[$sname]));
            $x = $gx + $si * $bw; $y = $Y($v);
            $s .= '<rect x="' . round($x + 1, 1) . '" y="' . round($y, 1) . '" width="' . round($bw - 2, 1) . '" height="' . round($pt + $ch - $y, 1) . '" fill="' . $palette[$si % count($palette)] . '"/>';
            if ($bw >= 14) $s .= psm_chart_text($x + $bw / 2, $y - 2, round($v), 7, '#334155', 'middle');
        }
        $s .= psm_chart_text($pl + $gi * $gw + $gw / 2, $pt + $ch + 13, $glabel, 7.5, '#64748b', 'middle');
        $gi++;
    }
    $s .= '<line x1="' . $pl . '" y1="' . ($pt + $ch) . '" x2="' . ($pl + $cw) . '" y2="' . ($pt + $ch) . '" stroke="#94a3b8" stroke-width="1"/>';
    $lx = $pl;
    foreach (array_values($series) as $si => $sname) {
        $s .= '<rect x="' . $lx . '" y="4" width="9" height="9" fill="' . $palette[$si % count($palette)] . '"/>';
        $s .= psm_chart_text($lx + 12, 12, $sname, 8, '#334155');
        $lx += 18 + strlen($sname) * 5;
    }
    return psm_chart_img($s, $w, $h);
}
