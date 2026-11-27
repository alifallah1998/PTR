<?php
/**
 * Plugin Name: Practice — TOEFL Reading (Single File)
 * Description: Self-contained ETS-style TOEFL Reading simulator with multi-module support. Pagination, per-type scoring, history, graphs, ETS-style fill-in-blank, submission review, persistent answers, leave-page guard, auto-advance, question navigator (wrapping), flagging, per-question and per-type timing, exam/practice modes, and 1/2/3+ module flows with hard/soft boundaries.
 * Version:     2.6.1
 * Author:      You
 */

if (!defined('ABSPATH')) exit;

define('PTR_VERSION', '2.6.1');
define('PTR_DIR', plugin_dir_path(__FILE__));
define('PTR_URL', plugin_dir_url(__FILE__));

/* =============================================================
 * 1. REGISTER CPT "practice"
 * ============================================================= */
add_action('init', function () {
    if (post_type_exists('practice')) return;
    register_post_type('practice', [
        'label' => 'Practice',
        'public' => true,
        'show_in_rest' => true,
        'has_archive' => false,
        'supports' => ['title', 'editor', 'thumbnail'],
        'rewrite' => ['slug' => 'practice'],
        'menu_icon' => 'dashicons-welcome-learn-more',
    ]);
}, 5);

/* =============================================================
 * 2. CUSTOM TABLES
 * ============================================================= */
register_activation_hook(__FILE__, 'ptr_install_tables');
function ptr_install_tables() {
    global $wpdb;
    $charset = $wpdb->get_charset_collate();
    $a = $wpdb->prefix . 'practice_attempts';
    $r = $wpdb->prefix . 'practice_responses';
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    dbDelta("CREATE TABLE $a (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        practice_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        started_at DATETIME NOT NULL,
        submitted_at DATETIME NULL,
        status VARCHAR(30) NOT NULL DEFAULT 'in_progress',
        raw_correct INT NOT NULL DEFAULT 0,
        raw_total INT NOT NULL DEFAULT 0,
        scaled INT NOT NULL DEFAULT 0,
        module_index INT NOT NULL DEFAULT 0,
        module_started_at DATETIME NULL,
        module_times LONGTEXT NULL,
        PRIMARY KEY (id),
        KEY practice_id (practice_id),
        KEY user_id (user_id),
        KEY status (status)
    ) $charset;");

    dbDelta("CREATE TABLE $r (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        attempt_id BIGINT UNSIGNED NOT NULL,
        question_key VARCHAR(120) NOT NULL,
        q_type VARCHAR(32) NOT NULL DEFAULT '',
        question_type_label VARCHAR(64) NOT NULL DEFAULT '',
        answer LONGTEXT NULL,
        is_correct TINYINT(1) NULL,
        points_earned INT NOT NULL DEFAULT 0,
        time_spent INT NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        UNIQUE KEY attempt_question (attempt_id, question_key),
        KEY attempt_id (attempt_id)
    ) $charset;");
}
add_action('plugins_loaded', function () {
    if (get_option('ptr_tables_v') !== PTR_VERSION) {
        ptr_install_tables();
        update_option('ptr_tables_v', PTR_VERSION);
    }
});

/* =============================================================
 * 2b. OPTIONAL MAINTENANCE CRON
 * ============================================================= */
add_action('init', function () {
    if (!wp_next_scheduled('ptr_purge_anon')) {
        wp_schedule_event(time() + 3600, 'daily', 'ptr_purge_anon');
    }
});
add_action('ptr_purge_anon', function () {
    global $wpdb;
    $a = $wpdb->prefix . 'practice_attempts';
    $r = $wpdb->prefix . 'practice_responses';
    $cutoff = gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS);
    $wpdb->query($wpdb->prepare(
        "DELETE r FROM $r r INNER JOIN $a a ON a.id = r.attempt_id
         WHERE a.user_id = 0 AND a.started_at < %s", $cutoff
    ));
    $wpdb->query($wpdb->prepare(
        "DELETE FROM $a WHERE user_id = 0 AND started_at < %s", $cutoff
    ));
});

/* =============================================================
 * 3. ACF FIELD GROUP
 * ============================================================= */
add_action('acf/init', function () {
    if (!function_exists('acf_add_local_field_group')) return;
    acf_add_local_field_group([
        'key' => 'group_practice_reading',
        'title' => 'Reading Test Content',
        'fields' => [
            [
                'key' => 'field_reading_sections',
                'label' => 'Reading Sections (JSON)',
                'name' => 'reading_sections',
                'type' => 'textarea',
                'instructions' => 'Paste the JSON per the schema. Validated on save. Supports either {sections:[...]} (legacy single module) or {modules:[{title,description,timeLimit,sections:[...]}, ...]}.',
                'rows' => 20,
                'required' => 1,
            ],
            [
                'key' => 'field_reading_time_limit',
                'label' => 'Time Limit (minutes)',
                'name' => 'reading_time_limit',
                'type' => 'number',
                'default_value' => 35,
                'min' => 1,
            ],
        ],
        'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'practice']]],
    ]);
});

/* =============================================================
 * 4. NORMALIZATION HELPERS
 * ============================================================= */
function ptr_normalize_form(array $form): array {
    $modules = [];

    if (!empty($form['modules']) && is_array($form['modules'])) {
        foreach ($form['modules'] as $mi => $m) {
            $desc = $m['description'] ?? [];
            if (is_string($desc)) {
                $desc = preg_split('/\n\s*\n/', trim($desc));
            }
            $modules[] = [
                'index'       => $mi,
                'title'       => (string)($m['title'] ?? ('Module ' . ($mi + 1))),
                'description' => array_values(array_filter((array)$desc, 'strlen')),
                'timeLimit'   => isset($m['timeLimit']) ? (int)$m['timeLimit'] : 0,
                'sections'    => $m['sections'] ?? [],
            ];
        }
    } else {
        $modules[] = [
            'index'       => 0,
            'title'       => 'Reading Section',
            'description' => [],
            'timeLimit'   => 0,
            'sections'    => $form['sections'] ?? [],
        ];
    }

    $pages = [];
    $globalPi = 0;
    foreach ($modules as $mi => $m) {
        foreach ($m['sections'] as $s) {
            foreach (($s['passages'] ?? []) as $p) {
                foreach (($p['questions'] ?? []) as $qi => $q) {
                    // For complete_words, each blank counts as a separate question number.
                    $blanksCount = 1;
                    if (($q['type'] ?? '') === 'complete_words' && !empty($q['blanks']) && is_array($q['blanks'])) {
                        $blanksCount = max(1, count($q['blanks']));
                    }
                    $pages[] = [
                        'question'    => $q,
                        'key'         => "p{$globalPi}_q{$qi}",
                        'passage'     => $p,
                        'type'        => $q['type'] ?? '',
                        'moduleIndex' => $mi,
                        'blanksCount' => $blanksCount,
                    ];
                }
                $globalPi++;
            }
        }
    }

    // Compute per-module question number ranges (with blank-aware numbering).
    $runningNumber = 1;
    $perModuleQuestionStart = [];
    $perModuleQuestionCount = [];
    foreach ($modules as $mi => $m) {
        $perModuleQuestionStart[$mi] = $runningNumber;
        $count = 0;
        foreach ($pages as $pg) {
            if ((int)$pg['moduleIndex'] !== $mi) continue;
            $count += $pg['blanksCount'];
        }
        $perModuleQuestionCount[$mi] = $count;
        $runningNumber += $count;
    }

    $perModule = array_fill(0, max(1, count($modules)), 0);
    foreach ($pages as $pg) $perModule[$pg['moduleIndex']]++;

    return [
        'modules' => $modules,
        'pages' => $pages,
        'perModule' => $perModule,
        'perModuleQuestionStart' => $perModuleQuestionStart,
        'perModuleQuestionCount' => $perModuleQuestionCount,
    ];
}

function ptr_module_hard_boundary(array $modules): bool {
    return count($modules) === 2;
}

/* =============================================================
 * 5. VALIDATOR
 * ============================================================= */
function ptr_validate_reading_form(array $form): array {
    $errors = [];

    if (isset($form['modules'])) {
        if (!is_array($form['modules']) || empty($form['modules'])) {
            return ['modules must be a non-empty array when provided'];
        }
        foreach ($form['modules'] as $mi => $m) {
            $mn = $mi + 1;
            if (empty($m['title'])) $errors[] = "Module $mn: title required";
            if (isset($m['description']) && !is_string($m['description']) && !is_array($m['description'])) {
                $errors[] = "Module $mn: description must be a string or array of strings";
            }
            if (isset($m['timeLimit']) && (!is_numeric($m['timeLimit']) || (int)$m['timeLimit'] < 1)) {
                $errors[] = "Module $mn: timeLimit must be a positive integer";
            }
            if (empty($m['sections']) || !is_array($m['sections'])) {
                $errors[] = "Module $mn: sections must be a non-empty array";
                continue;
            }
            $sub = ptr_validate_reading_form(['sections' => $m['sections']]);
            foreach ($sub as $e) $errors[] = "Module $mn: $e";
        }
        return $errors;
    }

    if (empty($form['sections']) || !is_array($form['sections'])) {
        return ['sections must be a non-empty array'];
    }
    foreach ($form['sections'] as $si => $section) {
        $sn = $si + 1;
        if (($section['type'] ?? '') !== 'reading') {
            $errors[] = "Section $sn: type must be 'reading'";
            continue;
        }
        if (empty($section['passages']) || !is_array($section['passages'])) {
            $errors[] = "Section $sn: passages must be a non-empty array";
            continue;
        }
        foreach ($section['passages'] as $pi => $p) {
            $label = "S{$sn} P" . ($pi + 1);
            if (empty($p['title'])) $errors[] = "$label: title required";
            if (empty($p['body']) && empty($p['paragraphs'])) $errors[] = "$label: body or paragraphs required";
            if (empty($p['questions']) || !is_array($p['questions'])) {
                $errors[] = "$label: questions must be non-empty";
                continue;
            }
            foreach ($p['questions'] as $qi => $q) {
                $errors = array_merge($errors, ptr_validate_question($q, "$label Q" . ($qi + 1), $p));
            }
        }
    }
    return $errors;
}

function ptr_validate_question(array $q, string $label, array $passage): array {
    $errors = [];
    $type = $q['type'] ?? '';
    $allowed = ['mcq', 'complete_words', 'insert_text', 'summary'];
    if (!in_array($type, $allowed, true)) {
        return ["$label: unknown type '$type' (allowed: " . implode(', ', $allowed) . ")"];
    }
    if (empty($q['questionType'])) {
        $errors[] = "$label: questionType (TOEFL label) is required";
    }
    if ($type === 'mcq') {
        if (empty($q['prompt'])) $errors[] = "$label: prompt required";
        if (empty($q['options']) || count($q['options']) < 2) $errors[] = "$label: >=2 options required";
        foreach (($q['options'] ?? []) as $oi => $opt) {
            $on = $oi + 1;
            if (!isset($opt['key']) || !is_string($opt['key'])) $errors[] = "$label option $on: key must be a string";
            if (!isset($opt['text']) || !is_string($opt['text'])) $errors[] = "$label option $on: text must be a string";
        }
        $keys = array_column($q['options'] ?? [], 'key');
        if (!in_array($q['answerKey'] ?? null, $keys, true)) $errors[] = "$label: answerKey not in options";
    }
    if ($type === 'complete_words') {
        if (empty($q['paragraph'])) $errors[] = "$label: paragraph required";
        if (empty($q['blanks']) || !is_array($q['blanks'])) {
            $errors[] = "$label: blanks required";
        } else {
            foreach ($q['blanks'] as $bi => $b) {
                $bn = $bi + 1;
                $miss = (string)($b['missing'] ?? '');
                $full = (string)($b['full'] ?? '');
                $vis  = array_key_exists('visible', $b) ? (string)$b['visible'] : null;

                if ($miss === '') $errors[] = "$label blank $bn: missing required";
                if ($full === '') $errors[] = "$label blank $bn: full required";

                if ($miss !== '' && $full !== '') {
                    if (strpos($full, $miss) === false) {
                        $errors[] = "$label blank $bn: missing '$miss' not found in full '$full'";
                    }
                    if ($vis !== null && $vis !== '') {
                        $expectedHead = $vis . $miss;
                        if (strpos($full, $expectedHead) !== 0) {
                            $errors[] = "$label blank $bn: visible+missing ('{$expectedHead}') "
                                      . "is not a prefix of full ('$full')";
                        }
                    }
                }
            }
            $slots = preg_match_all('/\{\d+\}/', $q['paragraph']);
            if ($slots !== count($q['blanks'])) {
                $errors[] = "$label: paragraph has $slots {n} slots but " . count($q['blanks']) . " blanks defined";
            }
        }
    }
    if ($type === 'insert_text') {
        if (empty($q['prompt'])) $errors[] = "$label: prompt required";
        if (empty($q['sentence'])) $errors[] = "$label: sentence to insert required";
        $paragraph_text = $passage['body'] ?? implode("\n", $passage['paragraphs'] ?? []);
        $slots = preg_match_all('/\[\d+\]/', $paragraph_text);
        if ((int)($q['answerKey'] ?? 0) > $slots) $errors[] = "$label: answerKey exceeds $slots slots in passage";
        foreach (($q['options'] ?? []) as $oi => $opt) {
            $on = $oi + 1;
            if (!isset($opt['key']) || !is_string($opt['key'])) $errors[] = "$label option $on: key must be a string";
            if (!isset($opt['text']) || !is_string($opt['text'])) $errors[] = "$label option $on: text must be a string";
        }
    }
    if ($type === 'summary') {
        if (empty($q['prompt'])) $errors[] = "$label: prompt required";
        $opts = $q['options'] ?? [];
        if (count($opts) !== 6) $errors[] = "$label: summary expects exactly 6 options";
        foreach ($opts as $oi => $opt) {
            $on = $oi + 1;
            if (!isset($opt['key']) || !is_string($opt['key'])) $errors[] = "$label option $on: key must be a string";
            if (!isset($opt['text']) || !is_string($opt['text'])) $errors[] = "$label option $on: text must be a string";
        }
        $keys = array_column($opts, 'key');
        foreach ((array)($q['answerKey'] ?? []) as $a) {
            if (!in_array($a, $keys, true)) $errors[] = "$label: answerKey '$a' not in options";
        }
        $correctCount = count((array)($q['answerKey'] ?? []));
        if ($correctCount < 1) $errors[] = "$label: summary needs at least 1 correct answer";
        $maxSel = isset($q['maxSelections']) ? (int)$q['maxSelections'] : $correctCount;
        if ($maxSel < 1) $errors[] = "$label: maxSelections must be >= 1";
        if ($maxSel > count($opts)) $errors[] = "$label: maxSelections cannot exceed number of options";
    }
    return $errors;
}

add_action('acf/save_post', function ($post_id) {
    if (get_post_type($post_id) !== 'practice') return;
    $json = get_field('reading_sections', $post_id);
    if (!$json) return;
    $data = json_decode($json, true);
    if (!is_array($data)) {
        set_transient('ptr_admin_error_' . get_current_user_id(), 'reading_sections: invalid JSON — ' . json_last_error_msg(), 60);
        return;
    }
    $errors = ptr_validate_reading_form($data);
    if ($errors) {
        set_transient('ptr_admin_error_' . get_current_user_id(),
            "reading_sections has " . count($errors) . " error(s):\n" . implode("\n", $errors), 60);
    }
}, 20);
add_action('admin_notices', function () {
    $key = 'ptr_admin_error_' . get_current_user_id();
    $msg = get_transient($key);
    if ($msg) {
        delete_transient($key);
        echo '<div class="notice notice-error"><p><strong>Practice validation:</strong><br><pre style="white-space:pre-wrap">'
            . esc_html($msg) . '</pre></p></div>';
    }
});

/* =============================================================
 * 6. SCORING
 * ============================================================= */
function ptr_grade_answer(array $q, $answer): array {
    $type = $q['type'] ?? '';
    $points = (int)($q['points'] ?? 1);
    if ($answer === null || $answer === '') return ['correct' => false, 'points' => 0];

    switch ($type) {
        case 'mcq':
        case 'insert_text':
            $ok = (string)$answer === (string)($q['answerKey'] ?? '');
            return ['correct' => $ok, 'points' => $ok ? $points : 0];

        case 'complete_words':
            $blanks = $q['blanks'] ?? [];
            $given = is_array($answer) ? $answer : [];
            $hits = 0;
            foreach ($blanks as $i => $b) {
                $expected = (string)($b['missing'] ?? '');
                $got = (string)($given[$i] ?? '');
                if ($expected !== '' && strcasecmp(trim($got), $expected) === 0) $hits++;
            }
            $total = max(1, count($blanks));
            return ['correct' => $hits === $total, 'points' => (int)round($points * ($hits / $total))];

        case 'summary':
            $key = array_map('strval', (array)($q['answerKey'] ?? []));
            $given = array_map('strval', (array)$answer);
            $hits = count(array_intersect($key, $given));
            return [
                'correct' => $hits === count($key) && count($given) === count($key),
                'points'  => min($hits, $points),
            ];
    }
    return ['correct' => false, 'points' => 0];
}

function ptr_scale_reading(int $raw, int $total): int {
    if ($total <= 0) return 0;
    $pct = $raw / $total;
    $table = [
        [0.95, 30], [0.90, 29], [0.85, 27], [0.80, 25], [0.75, 23],
        [0.70, 22], [0.65, 20], [0.60, 19], [0.55, 17], [0.50, 15],
        [0.40, 11], [0.30, 8],  [0.20, 5],  [0.10, 2],  [0.0, 0],
    ];
    foreach ($table as [$t, $s]) { if ($pct >= $t) return $s; }
    return 0;
}

/* =============================================================
 * 7. DB HELPERS
 * ============================================================= */
function ptr_create_attempt(int $practice_id, int $limit_min, string $mode = 'exam'): array {
    global $wpdb;
    $started = current_time('mysql', true);
    $status  = ($mode === 'practice') ? 'practice_in_progress' : 'in_progress';
    $wpdb->insert($wpdb->prefix . 'practice_attempts', [
        'practice_id' => $practice_id,
        'user_id'     => get_current_user_id(),
        'started_at'  => $started,
        'status'      => $status,
        'module_index' => 0,
        'module_started_at' => $started,
        'module_times' => wp_json_encode([0 => ['started' => $started]]),
    ]);
    return ['id' => (int)$wpdb->insert_id, 'started_at' => $started, 'mode' => $mode];
}
function ptr_get_attempt(int $id): ?array {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}practice_attempts WHERE id = %d", $id
    ), ARRAY_A);
    return $row ?: null;
}
function ptr_attempt_mode(array $attempt): string {
    return (strpos((string)$attempt['status'], 'practice') === 0) ? 'practice' : 'exam';
}
function ptr_attempt_module_times(array $attempt): array {
    $raw = $attempt['module_times'] ?? '';
    if (!$raw) return [];
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}
function ptr_save_response(int $attempt_id, string $key, $answer, bool $ok, int $pts, string $type = '', string $typeLabel = '', int $time_spent = 0) {
    global $wpdb;
    $wpdb->replace($wpdb->prefix . 'practice_responses', [
        'attempt_id' => $attempt_id, 'question_key' => $key,
        'q_type' => $type,
        'question_type_label' => $typeLabel,
        'answer' => wp_json_encode($answer),
        'is_correct' => $ok ? 1 : 0, 'points_earned' => $pts,
        'time_spent' => max(0, $time_spent),
    ]);
}
function ptr_finalize_attempt(int $id, int $raw, int $total, int $scaled, string $mode = 'exam') {
    global $wpdb;
    $status = ($mode === 'practice') ? 'practice_submitted' : 'submitted';
    $wpdb->update($wpdb->prefix . 'practice_attempts', [
        'submitted_at' => current_time('mysql', true),
        'status' => $status,
        'raw_correct' => $raw, 'raw_total' => $total, 'scaled' => $scaled,
    ], ['id' => $id]);
}

function ptr_get_latest_submitted_attempt(int $practice_id): ?array {
    global $wpdb;
    $uid = get_current_user_id();
    if ($uid === 0) return null;
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}practice_attempts
         WHERE practice_id = %d AND user_id = %d AND status = 'submitted'
         ORDER BY submitted_at DESC LIMIT 1",
        $practice_id, $uid
    ), ARRAY_A);
    return $row ?: null;
}

function ptr_get_recent_attempts(int $practice_id, int $limit = 10): array {
    global $wpdb;
    $uid = get_current_user_id();
    if ($uid === 0) return [];
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id, scaled, raw_correct, raw_total, submitted_at
         FROM {$wpdb->prefix}practice_attempts
         WHERE practice_id = %d AND user_id = %d AND status = 'submitted'
         ORDER BY submitted_at DESC LIMIT %d",
        $practice_id, $uid, $limit
    ), ARRAY_A);
    if (!$rows) return [];
    return array_reverse($rows);
}

function ptr_get_type_breakdown(int $attempt_id): array {
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT q_type, question_type_label, is_correct, points_earned, time_spent
         FROM {$wpdb->prefix}practice_responses WHERE attempt_id = %d",
        $attempt_id
    ), ARRAY_A);
    $out = [];
    foreach ($rows as $r) {
        $label = $r['question_type_label'] ?: ($r['q_type'] ?: 'unknown');
        if (!isset($out[$label])) $out[$label] = ['correct' => 0, 'total' => 0, 'points' => 0, 'time' => 0];
        $out[$label]['total']++;
        if ((int)$r['is_correct'] === 1) $out[$label]['correct']++;
        $out[$label]['points'] += (int)$r['points_earned'];
        $out[$label]['time']   += (int)$r['time_spent'];
    }
    return $out;
}

function ptr_format_mmss(int $sec): string {
    if ($sec <= 0) return '0:00';
    $m = (int)floor($sec / 60);
    $s = $sec % 60;
    return $m . ':' . str_pad((string)$s, 2, '0', STR_PAD_LEFT);
}

/**
 * Safely convert any value to a displayable string.
 * Prevents "Array to string conversion" warnings in review when the stored
 * answer is an array (complete_words / summary) but the option text is a string,
 * or vice-versa.
 */
function ptr_review_text($val): string {
    if (is_array($val)) {
        $flat = [];
        array_walk_recursive($val, function ($v) use (&$flat) {
            if (is_scalar($v)) $flat[] = (string)$v;
        });
        return implode(' ', $flat);
    }
    return (string)$val;
}

/**
 * Parse a complete_words paragraph into a list of segments.
 * Each segment is either ['type'=>'text','text'=>...] or
 * ['type'=>'blank','index'=>n-1,'blank'=>array].
 */
function ptr_parse_cw_paragraph(string $paragraph, array $blanks): array {
    $tokens = preg_split('/(\{\d+\})/', $paragraph, -1, PREG_SPLIT_DELIM_CAPTURE);
    $out = [];
    foreach ($tokens as $tok) {
        if (preg_match('/^\{(\d+)\}$/', $tok, $m)) {
            $idx = (int)$m[1] - 1;
            $out[] = ['type' => 'blank', 'index' => $idx, 'blank' => $blanks[$idx] ?? ['missing' => '', 'full' => '']];
        } else {
            $out[] = ['type' => 'text', 'text' => $tok];
        }
    }
    return $out;
}

/**
 * For a blank, return [prefix, missing, suffix] using the same rules
 * as the exam-side widget (explicit "visible" wins; otherwise prefix of full
 * up to first occurrence of missing; suffix is the remainder after missing).
 */
function ptr_cw_parts(array $blank): array {
    $full = (string)($blank['full'] ?? '');
    $miss = (string)($blank['missing'] ?? '');
    if (array_key_exists('visible', $blank) && is_string($blank['visible'])) {
        $prefix = $blank['visible'];
        // suffix = whatever comes after (prefix+missing) in full, if any
        $suffix = '';
        if ($full !== '' && $miss !== '') {
            $pos = strpos($full, $prefix . $miss);
            if ($pos !== false) {
                $suffix = substr($full, $pos + strlen($prefix) + strlen($miss));
            }
        }
        return [$prefix, $miss, $suffix];
    }
    if ($full === '' || $miss === '') return ['', $miss, ''];
    $pos = strpos($full, $miss);
    if ($pos === false) return ['', $miss, ''];
    return [substr($full, 0, $pos), $miss, substr($full, $pos + strlen($miss))];
}

/* =============================================================
 * 8. GRADE + SAVE ONE MODULE (shared by autosave & advance)
 * ============================================================= */
function ptr_grade_and_save_module(int $attempt_id, int $practice_id, int $module_index, array $answers, array $times): array {
    $form = json_decode(get_field('reading_sections', $practice_id), true);
    if (!is_array($form)) return ['ok' => false, 'error' => 'Test content missing.'];
    $norm = ptr_normalize_form($form);
    if (!isset($norm['modules'][$module_index])) {
        return ['ok' => false, 'error' => 'Module does not exist.'];
    }

    $raw = 0; $total = 0;
    foreach ($norm['pages'] as $pg) {
        if ((int)$pg['moduleIndex'] !== (int)$module_index) continue;
        $key = $pg['key'];
        $q = $pg['question'];
        $answer = $answers[$key] ?? null;
        if (is_array($answer)) {
            $answer = array_map('sanitize_text_field', $answer);
        } elseif ($answer !== null) {
            $answer = sanitize_text_field((string)$answer);
        }
        $result = ptr_grade_answer($q, $answer);
        $raw   += $result['points'];
        $total += (int)($q['points'] ?? 1);
        $ts = isset($times[$key]) ? (int)$times[$key] : 0;
        ptr_save_response(
            $attempt_id, $key, $answer, $result['correct'], $result['points'],
            $q['type'] ?? '',
            $q['questionType'] ?? '',
            $ts
        );
    }
    return ['ok' => true, 'raw' => $raw, 'total' => $total];
}

/* =============================================================
 * 9. SUBMIT ENDPOINT — AJAX (practice mode only)
 * ============================================================= */
add_action('wp_ajax_nopriv_ptr_submit', 'ptr_ajax_submit');
add_action('wp_ajax_ptr_submit',        'ptr_ajax_submit');

function ptr_ajax_submit() {
    if (!wp_verify_nonce($_POST['_nonce'] ?? '', 'ptr_submit')) {
        wp_send_json_error(['message' => 'Security check failed.'], 403);
    }
    $attempt_id  = (int)($_POST['attempt_id'] ?? 0);
    $practice_id = (int)($_POST['practice_id'] ?? 0);
    $attempt = ptr_get_attempt($attempt_id);
    if (!$attempt) wp_send_json_error(['message' => 'Invalid attempt.'], 400);
    if (!in_array($attempt['status'], ['in_progress','practice_in_progress'], true)) {
        wp_send_json_error(['message' => 'Attempt already submitted.'], 400);
    }
    if ((int)$attempt['practice_id'] !== $practice_id) {
        wp_send_json_error(['message' => 'Attempt mismatch.'], 400);
    }
    if ((int)$attempt['user_id'] !== 0 && (int)$attempt['user_id'] !== get_current_user_id()) {
        wp_send_json_error(['message' => 'Not your attempt.'], 403);
    }
    $mode = ptr_attempt_mode($attempt);
    $answers = $_POST['answers'] ?? [];
    if (!is_array($answers)) $answers = [];
    $times = $_POST['times'] ?? [];
    if (!is_array($times)) $times = [];

    $form = json_decode(get_field('reading_sections', $practice_id), true);
    if (!is_array($form)) wp_send_json_error(['message' => 'Test content missing.'], 500);
    $norm = ptr_normalize_form($form);

    $raw = 0; $total = 0;
    foreach ($norm['pages'] as $pg) {
        $key = $pg['key'];
        $q = $pg['question'];
        $answer = $answers[$key] ?? null;
        if (is_array($answer)) {
            $answer = array_map('sanitize_text_field', $answer);
        } elseif ($answer !== null) {
            $answer = sanitize_text_field((string)$answer);
        }
        $result = ptr_grade_answer($q, $answer);
        $raw   += $result['points'];
        $total += (int)($q['points'] ?? 1);
        $ts = isset($times[$key]) ? (int)$times[$key] : 0;
        ptr_save_response(
            $attempt_id, $key, $answer, $result['correct'], $result['points'],
            $q['type'] ?? '',
            $q['questionType'] ?? '',
            $ts
        );
    }

    $scaled = ptr_scale_reading($raw, $total);
    ptr_finalize_attempt($attempt_id, $raw, $total, $scaled, $mode);

    wp_send_json_success([
        'scaled'     => $scaled,
        'raw'        => $raw,
        'total'      => $total,
        'mode'       => $mode,
        'report_url' => add_query_arg(['view' => 'report', 'attempt' => $attempt_id], get_permalink($practice_id)),
    ]);
}

/* =============================================================
 * 9b. AUTOSAVE ENDPOINT — writes answers for one module,
 *      NEVER finalizes the attempt.
 * ============================================================= */
add_action('wp_ajax_nopriv_ptr_autosave', 'ptr_ajax_autosave');
add_action('wp_ajax_ptr_autosave',        'ptr_ajax_autosave');

function ptr_ajax_autosave() {
    if (!wp_verify_nonce($_POST['_nonce'] ?? '', 'ptr_autosave')) {
        wp_send_json_error(['message' => 'Security check failed.'], 403);
    }
    $attempt_id  = (int)($_POST['attempt_id'] ?? 0);
    $practice_id = (int)($_POST['practice_id'] ?? 0);
    $module_index = (int)($_POST['module_index'] ?? 0);
    $attempt = ptr_get_attempt($attempt_id);
    if (!$attempt) wp_send_json_error(['message' => 'Invalid attempt.'], 400);
    if (!in_array($attempt['status'], ['in_progress','practice_in_progress'], true)) {
        wp_send_json_error(['message' => 'Attempt already submitted.'], 400);
    }
    if ((int)$attempt['practice_id'] !== $practice_id) wp_send_json_error(['message' => 'Attempt mismatch.'], 400);
    if ((int)$attempt['user_id'] !== 0 && (int)$attempt['user_id'] !== get_current_user_id()) {
        wp_send_json_error(['message' => 'Not your attempt.'], 403);
    }
    $answers = $_POST['answers'] ?? [];
    if (!is_array($answers)) $answers = [];
    $times = $_POST['times'] ?? [];
    if (!is_array($times)) $times = [];

    $res = ptr_grade_and_save_module($attempt_id, $practice_id, $module_index, $answers, $times);
    if (empty($res['ok'])) wp_send_json_error(['message' => $res['error'] ?? 'Save failed.'], 400);
    wp_send_json_success(['saved' => true]);
}

/* =============================================================
 * 9c. DELETE ATTEMPTS ENDPOINT
 * ============================================================= */
add_action('wp_ajax_nopriv_ptr_delete_attempts', 'ptr_ajax_delete_attempts');
add_action('wp_ajax_ptr_delete_attempts',        'ptr_ajax_delete_attempts');

function ptr_ajax_delete_attempts() {
    if (!wp_verify_nonce($_POST['_nonce'] ?? '', 'ptr_delete_attempts')) {
        wp_send_json_error(['message' => 'Security check failed.'], 403);
    }
    $practice_id = (int)($_POST['practice_id'] ?? 0);
    if (!$practice_id) wp_send_json_error(['message' => 'Missing practice ID.'], 400);

    $ids = $_POST['attempt_ids'] ?? [];
    if (!is_array($ids)) $ids = [];
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (empty($ids)) wp_send_json_error(['message' => 'No attempts selected.'], 400);

    global $wpdb;
    $uid       = get_current_user_id();
    $attemptT  = $wpdb->prefix . 'practice_attempts';
    $respT     = $wpdb->prefix . 'practice_responses';

    $placeholders = implode(',', array_fill(0, count($ids), '%d'));
    $params       = array_merge($ids, [$practice_id, $uid]);

    $allowed = $wpdb->get_col($wpdb->prepare(
        "SELECT id FROM $attemptT
         WHERE id IN ($placeholders)
           AND practice_id = %d
           AND user_id = %d",
        $params
    ));

    if (empty($allowed)) wp_send_json_error(['message' => 'No deletable attempts found.'], 403);

    $allowedPh = implode(',', array_fill(0, count($allowed), '%d'));
    $wpdb->query($wpdb->prepare("DELETE FROM $respT WHERE attempt_id IN ($allowedPh)", $allowed));
    $wpdb->query($wpdb->prepare("DELETE FROM $attemptT WHERE id IN ($allowedPh)", $allowed));

    wp_send_json_success(['deleted' => count($allowed), 'ids' => array_map('intval', $allowed)]);
}

/* =============================================================
 * 9d. PRACTICE-MODE CHECK ENDPOINT
 * ============================================================= */
add_action('wp_ajax_nopriv_ptr_check', 'ptr_ajax_check');
add_action('wp_ajax_ptr_check',        'ptr_ajax_check');

function ptr_ajax_check() {
    if (!wp_verify_nonce($_POST['_nonce'] ?? '', 'ptr_check')) {
        wp_send_json_error(['message' => 'Security check failed.'], 403);
    }
    $attempt_id  = (int)($_POST['attempt_id'] ?? 0);
    $practice_id = (int)($_POST['practice_id'] ?? 0);
    $key         = sanitize_text_field($_POST['question_key'] ?? '');
    $attempt = ptr_get_attempt($attempt_id);

    if (!$attempt || (int)$attempt['practice_id'] !== $practice_id) {
        wp_send_json_error(['message' => 'Invalid attempt.'], 400);
    }
    if (ptr_attempt_mode($attempt) !== 'practice') {
        wp_send_json_error(['message' => 'Check is only available in practice mode.'], 403);
    }
    if ((int)$attempt['user_id'] !== 0 && (int)$attempt['user_id'] !== get_current_user_id()) {
        wp_send_json_error(['message' => 'Not your attempt.'], 403);
    }

    $form = json_decode(get_field('reading_sections', $practice_id), true);
    if (!is_array($form)) wp_send_json_error(['message' => 'Test content missing.'], 500);
    $norm = ptr_normalize_form($form);

    $target = null;
    foreach ($norm['pages'] as $pg) {
        if ($pg['key'] === $key) { $target = $pg['question']; break; }
    }
    if (!$target) wp_send_json_error(['message' => 'Question not found.'], 404);

    $answer = $_POST['answer'] ?? null;
    if (is_array($answer)) {
        $answer = array_map('sanitize_text_field', wp_unslash($answer));
    } elseif ($answer !== null) {
        $answer = sanitize_text_field(wp_unslash($answer));
    }

    $result = ptr_grade_answer($target, $answer);

    $correct = null;
    switch ($target['type'] ?? '') {
        case 'mcq':
        case 'insert_text':
            $correct = (string)($target['answerKey'] ?? '');
            break;
        case 'complete_words':
            $correct = array_map(function ($b) { return (string)($b['missing'] ?? ''); }, $target['blanks'] ?? []);
            break;
        case 'summary':
            $correct = array_map('strval', (array)($target['answerKey'] ?? []));
            break;
    }

    wp_send_json_success([
        'correct' => $result['correct'],
        'points'  => $result['points'],
        'max'     => (int)($target['points'] ?? 1),
        'expected'=> $correct,
    ]);
}

/* =============================================================
 * 9e. ENTER MODULE ENDPOINT
 * ============================================================= */
add_action('wp_ajax_nopriv_ptr_enter_module', 'ptr_ajax_enter_module');
add_action('wp_ajax_ptr_enter_module',        'ptr_ajax_enter_module');

function ptr_ajax_enter_module() {
    if (!wp_verify_nonce($_POST['_nonce'] ?? '', 'ptr_enter_module')) {
        wp_send_json_error(['message' => 'Security check failed.'], 403);
    }
    $attempt_id = (int)($_POST['attempt_id'] ?? 0);
    $target     = (int)($_POST['module_index'] ?? 0);
    $attempt    = ptr_get_attempt($attempt_id);
    if (!$attempt) wp_send_json_error(['message' => 'Invalid attempt.'], 400);
    if ((int)$attempt['user_id'] !== 0 && (int)$attempt['user_id'] !== get_current_user_id()) {
        wp_send_json_error(['message' => 'Not your attempt.'], 403);
    }
    if (!in_array($attempt['status'], ['in_progress','practice_in_progress'], true)) {
        wp_send_json_error(['message' => 'Attempt already submitted.'], 400);
    }

    $form = json_decode(get_field('reading_sections', $attempt['practice_id']), true);
    if (!is_array($form)) wp_send_json_error(['message' => 'Test content missing.'], 500);
    $norm = ptr_normalize_form($form);
    if (!isset($norm['modules'][$target])) wp_send_json_error(['message' => 'Module does not exist.'], 404);

    $currentModule = (int)($attempt['module_index'] ?? 0);
    $hard = ptr_module_hard_boundary($norm['modules']);
    if ($hard && $target < $currentModule) {
        wp_send_json_error(['message' => 'You cannot return to a previous module.'], 403);
    }

    $times = ptr_attempt_module_times($attempt);
    $now = current_time('mysql', true);
    if (empty($times[$target]['started'])) {
        $times[$target]['started'] = $now;
    }

    global $wpdb;
    $wpdb->update($wpdb->prefix . 'practice_attempts', [
        'module_index'      => $target,
        'module_started_at' => $times[$target]['started'],
        'module_times'      => wp_json_encode($times),
    ], ['id' => $attempt_id]);

    $modLimit = $norm['modules'][$target]['timeLimit'] ?: ((int)get_field('reading_time_limit', $attempt['practice_id']) ?: 35);
    $startedTs = strtotime($times[$target]['started'] . ' UTC');
    $remaining = max(0, $startedTs + $modLimit * 60 - time());

    wp_send_json_success([
        'ok'                => true,
        'module_index'      => $target,
        'module_count'      => count($norm['modules']),
        'hard_boundary'     => $hard,
        'remaining_seconds' => $remaining,
    ]);
}

/* =============================================================
 * 9f. ADVANCE MODULE ENDPOINT — save+grade current module, then
 *     either redirect to next module interstitial or finalize.
 * ============================================================= */
add_action('wp_ajax_nopriv_ptr_advance_module', 'ptr_ajax_advance_module');
add_action('wp_ajax_ptr_advance_module',        'ptr_ajax_advance_module');

function ptr_ajax_advance_module() {
    if (!wp_verify_nonce($_POST['_nonce'] ?? '', 'ptr_advance_module')) {
        wp_send_json_error(['message' => 'Security check failed.'], 403);
    }
    $attempt_id = (int)($_POST['attempt_id'] ?? 0);
    $attempt    = ptr_get_attempt($attempt_id);
    if (!$attempt) wp_send_json_error(['message' => 'Invalid attempt.'], 400);
    if ((int)$attempt['user_id'] !== 0 && (int)$attempt['user_id'] !== get_current_user_id()) {
        wp_send_json_error(['message' => 'Not your attempt.'], 403);
    }
    if (!in_array($attempt['status'], ['in_progress','practice_in_progress'], true)) {
        wp_send_json_error(['message' => 'Attempt already submitted.'], 400);
    }

    $practice_id = (int)$attempt['practice_id'];
    $form = json_decode(get_field('reading_sections', $practice_id), true);
    if (!is_array($form)) wp_send_json_error(['message' => 'Test content missing.'], 500);
    $norm = ptr_normalize_form($form);

    $currentModule = (int)($attempt['module_index'] ?? 0);
    $nextModule = $currentModule + 1;
    $hasNext = isset($norm['modules'][$nextModule]);

    $answers = $_POST['answers'] ?? [];
    if (!is_array($answers)) $answers = [];
    $times = $_POST['times'] ?? [];
    if (!is_array($times)) $times = [];

    // Save + grade current module.
    $save = ptr_grade_and_save_module($attempt_id, $practice_id, $currentModule, $answers, $times);
    if (empty($save['ok'])) wp_send_json_error(['message' => $save['error'] ?? 'Save failed.'], 400);

    // Update module timing.
    $modTimes = ptr_attempt_module_times($attempt);
    $modTimes[$currentModule]['submitted'] = current_time('mysql', true);
    if ($hasNext && empty($modTimes[$nextModule]['started'])) {
        $modTimes[$nextModule]['started'] = current_time('mysql', true);
    }

    global $wpdb;
    $wpdb->update($wpdb->prefix . 'practice_attempts', [
        'module_index'      => $hasNext ? $nextModule : $currentModule,
        'module_started_at' => $hasNext ? $modTimes[$nextModule]['started'] : $attempt['module_started_at'],
        'module_times'      => wp_json_encode($modTimes),
    ], ['id' => $attempt_id]);

    if ($hasNext) {
        wp_send_json_success([
            'next'         => true,
            'module_index' => $nextModule,
            'redirect_url' => add_query_arg([
                'view'    => 'module',
                'attempt' => $attempt_id,
                'module'  => $nextModule,
            ], get_permalink($practice_id)),
        ]);
    }

    // Last module: sum all stored responses and finalize.
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT points_earned FROM {$wpdb->prefix}practice_responses WHERE attempt_id = %d",
        $attempt_id
    ), ARRAY_A);
    $raw = 0;
    foreach ($rows as $r) $raw += (int)$r['points_earned'];
    $total = 0;
    foreach ($norm['pages'] as $pg) $total += (int)($pg['question']['points'] ?? 1);
    $scaled = ptr_scale_reading($raw, $total);

    $mode = ptr_attempt_mode($attempt);
    ptr_finalize_attempt($attempt_id, $raw, $total, $scaled, $mode);

    wp_send_json_success([
        'next'       => false,
        'report_url' => add_query_arg([
            'view'    => 'report',
            'attempt' => $attempt_id,
        ], get_permalink($practice_id)),
    ]);
}

/* =============================================================
 * 10. SHORTCODE
 * ============================================================= */
add_shortcode('practice_start', function ($atts) {
    $atts = shortcode_atts(['id' => 0], $atts, 'practice_start');
    $pid = (int)$atts['id'] ?: get_the_ID();
    if (get_post_type($pid) !== 'practice') return '';
    $url = add_query_arg(['practice' => $pid, 'view' => 'start'], get_permalink($pid));
    return '<a class="ptr-start-btn" href="' . esc_url($url) . '">Begin Test</a>';
});

/* =============================================================
 * 11. TEMPLATE OVERRIDE
 * ============================================================= */
add_action('template_redirect', function () {
    if (!is_singular('practice')) return;
    $view = $_GET['view'] ?? 'start';
    if (!in_array($view, ['start', 'exam', 'module', 'report', 'review'], true)) return;

    if ($view === 'start' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ptr_start'])) {
        if (wp_verify_nonce($_POST['_nonce'] ?? '', 'ptr_start')) {
            $pid   = get_queried_object_id();
            $limit = (int)get_field('reading_time_limit', $pid) ?: 35;
            $mode  = ($_POST['mode'] ?? 'exam') === 'practice' ? 'practice' : 'exam';
            $att = ptr_create_attempt($pid, $limit, $mode);
            $form = json_decode((string)get_field('reading_sections', $pid), true);
            $norm = is_array($form) ? ptr_normalize_form($form) : ['modules' => []];
            if (!empty($norm['modules']) && count($norm['modules']) > 1) {
                wp_safe_redirect(add_query_arg([
                    'view' => 'module', 'attempt' => $att['id'], 'module' => 0,
                ], get_permalink($pid)));
            } else {
                wp_safe_redirect(add_query_arg([
                    'view' => 'exam', 'attempt' => $att['id'], 'module' => 0,
                ], get_permalink($pid)));
            }
            exit;
        }
    }

    ptr_render_exam_page(get_queried_object(), $view);
    exit;
});

function ptr_render_progress_chart(array $attempts, int $max = 30): string {
    $n = count($attempts);
    if ($n === 0) {
        return '<p style="color:#777;margin:0">No previous attempts yet — submit a test to start tracking your progress.</p>';
    }
    $w = 620; $h = 180; $padL = 40; $padR = 24; $padT = 20; $padB = 32;
    $plotW = $w - $padL - $padR;
    $plotH = $h - $padT - $padB;
    $xs = [];
    if ($n === 1) { $xs[] = $padL + $plotW / 2; }
    else { for ($i = 0; $i < $n; $i++) { $xs[] = $padL + ($plotW * $i / ($n - 1)); } }
    $ys = [];
    foreach ($attempts as $i => $a) {
        $v = max(0, min($max, (int)$a['scaled']));
        $ys[$i] = $padT + $plotH - ($plotH * $v / $max);
    }
    $svg  = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" width="100%" height="' . $h . '" role="img" aria-label="Score progress chart" style="max-width:100%;font-family:Arial,sans-serif">';
    foreach ([0, 15, 30] as $g) {
        $y = $padT + $plotH - ($plotH * $g / $max);
        $svg .= '<line x1="' . $padL . '" y1="' . $y . '" x2="' . ($w - $padR) . '" y2="' . $y . '" stroke="#e0e0e0" stroke-width="1"/>';
        $svg .= '<text x="' . ($padL - 6) . '" y="' . ($y + 4) . '" font-size="10" text-anchor="end" fill="#666">' . $g . '</text>';
    }
    if ($n >= 2) {
        $pts = [];
        for ($i = 0; $i < $n; $i++) $pts[] = $xs[$i] . ',' . $ys[$i];
        $svg .= '<polyline points="' . implode(' ', $pts) . '" fill="none" stroke="#006cb7" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>';
    }
    $labelEvery = ($n > 6) ? (int)ceil($n / 6) : 1;
    foreach ($attempts as $i => $a) {
        $x = $xs[$i]; $y = $ys[$i];
        $svg .= '<circle cx="' . $x . '" cy="' . $y . '" r="4" fill="#006cb7" stroke="#fff" stroke-width="1.5"/>';
        $svg .= '<text x="' . $x . '" y="' . ($y - 8) . '" font-size="11" font-weight="700" text-anchor="middle" fill="#006cb7">' . (int)$a['scaled'] . '</text>';
        $showDate = ($i === 0 || $i === $n - 1 || ($i % $labelEvery === 0));
        if ($showDate) {
            $dt = substr((string)$a['submitted_at'], 5, 5);
            $svg .= '<text x="' . $x . '" y="' . ($h - 10) . '" font-size="10" text-anchor="middle" fill="#666">' . esc_html($dt) . '</text>';
        }
    }
    $svg .= '</svg>';
    return $svg;
}

function ptr_render_exam_page(WP_Post $post, string $view) {
    $practice_id = $post->ID;
    $time_limit = (int)get_field('reading_time_limit', $practice_id) ?: 35;
    $form = json_decode((string)get_field('reading_sections', $practice_id), true);
    $norm = is_array($form) ? ptr_normalize_form($form) : ['modules' => [], 'pages' => [], 'perModule' => [], 'perModuleQuestionStart' => [], 'perModuleQuestionCount' => []];
    $modules = $norm['modules'];
    $pageList = $norm['pages'];
    $perModule = $norm['perModule'];
    $perModuleQuestionStart = $norm['perModuleQuestionStart'];
    $perModuleQuestionCount = $norm['perModuleQuestionCount'];
    $hardBoundary = ptr_module_hard_boundary($modules);

    $attempt = null;
    $attempt_mode = 'exam';
    if (in_array($view, ['exam', 'report', 'review', 'module'], true)) {
        $attempt_id = (int)($_GET['attempt'] ?? 0);
        $attempt = ptr_get_attempt($attempt_id);
        if (!$attempt || (int)$attempt['practice_id'] !== $practice_id) {
            echo '<p style="padding:40px;font-family:Arial">Invalid attempt. <a href="' . esc_url(get_permalink($practice_id)) . '">Start over</a>.</p>';
            return;
        }
        $attempt_mode = ptr_attempt_mode($attempt);
        if (in_array($view, ['report', 'review'], true)) {
            $uid = (int)$attempt['user_id'];
            if ($uid !== 0 && $uid !== get_current_user_id() && !current_user_can('manage_options')) {
                echo '<p style="padding:40px;font-family:Arial">You are not allowed to view this attempt.</p>';
                return;
            }
        }
    }

    $remaining = 0;
    $currentModule = 0;
    if ($attempt) $currentModule = (int)($attempt['module_index'] ?? 0);

    if ($view === 'exam' && $attempt && $attempt_mode === 'exam') {
        $modLimit = $modules[$currentModule]['timeLimit'] ?? 0;
        if (!$modLimit) $modLimit = $time_limit;
        $started = $attempt['module_started_at'] ?? $attempt['started_at'];
        $expires = strtotime($started . ' UTC') + $modLimit * 60;
        $remaining = max(0, $expires - time());
    }

    $previous = null;
    $recentAttempts = [];
    if ($view === 'start' || $view === 'report' || $view === 'review') {
        $previous = ptr_get_latest_submitted_attempt($practice_id);
        $recentAttempts = ptr_get_recent_attempts($practice_id, 10);
    }

    nocache_headers();
    ?>
