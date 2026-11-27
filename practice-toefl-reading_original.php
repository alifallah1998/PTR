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
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>TOEFL Reading — <?php echo esc_html($post->post_title); ?></title>
<style>
*,*::before,*::after{box-sizing:border-box}
html,body{margin:0;height:100%;font-family:Arial,Helvetica,sans-serif;color:#000;background:#fff;font-size:15px;line-height:1.45}
a{color:#006cb7}
button{font:inherit;cursor:pointer}
button:disabled{cursor:not-allowed;opacity:.5}
.exam-header{background:#f2f2f2;border-bottom:1px solid #c8c8c8;display:flex;justify-content:space-between;align-items:center;padding:8px 18px;font-size:13px;color:#333;gap:14px;flex-wrap:wrap}
.exam-header .title{font-weight:700}
.exam-header .nav-controls{display:flex;align-items:center;gap:8px;margin-left:auto}
.exam-header .nav-controls .btn{padding:5px 14px;min-width:auto;font-size:13px}
.exam-header .page-info{font-family:'Courier New',monospace;font-weight:700;color:#333;min-width:80px;text-align:center}
.exam-timer-wrap{display:flex;align-items:center;gap:8px;margin-left:14px}
.exam-timer{font-family:'Courier New',monospace;font-weight:700;font-size:16px;color:#b30000;letter-spacing:1px;background:#fff;border:1px solid #bbb;padding:4px 12px;border-radius:3px}
.exam-timer.warn{color:#fff;background:#b30000;border-color:#b30000}
.exam-timer.hidden{display:none}
.timer-toggle{border:1px solid #bbb;background:#fff;border-radius:3px;padding:4px 8px;font-size:12px;color:#333;line-height:1;display:inline-flex;align-items:center;gap:4px}
.timer-toggle:hover{background:#eaeaea}
.timer-toggle svg{width:14px;height:14px;display:block}
.mode-chip{display:inline-block;background:#eef5fb;border:1px solid #b8d6ea;color:#003a66;font-size:11px;font-weight:700;padding:2px 8px;border-radius:10px;text-transform:uppercase;letter-spacing:.5px}
.mode-chip.practice{background:#fff3cd;border-color:#e0c060;color:#7a5b00}
.module-chip{display:inline-block;background:#f1ecfa;border:1px solid #d6c8f0;color:#4a2a8a;font-size:11px;font-weight:700;padding:2px 8px;border-radius:10px;margin-left:6px}

.exam-main{display:grid;grid-template-columns:1fr 1fr;height:calc(100vh - 44px - var(--ptr-bottom-h, 96px));overflow:hidden}
@media(max-width:900px){.exam-main{grid-template-columns:1fr;height:auto}}
.passage-pane{padding:22px 26px;overflow-y:auto;border-right:1px solid #ccc;background:#fff}
.passage-pane h2{font-size:17px;font-weight:700;margin:0 0 14px}
.passage-body p{margin:0 0 14px;text-align:left;font-size:15px;line-height:1.6}
.slot-marker{background:#fff3cd;border:1px solid #e0c060;padding:1px 5px;border-radius:2px;font-size:12px;color:#7a5b00;margin:0 3px}
.questions-pane{padding:18px 22px;overflow-y:auto;background:#fafafa}
.q-block{background:#fff;border:1px solid #d4d4d4;border-radius:3px;padding:18px 20px;margin-bottom:16px}
.q-num{font-weight:700;margin-bottom:8px;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.q-type-tag{display:inline-block;background:#eef5fb;border:1px solid #b8d6ea;color:#003a66;font-size:11px;font-weight:700;padding:2px 8px;border-radius:10px;vertical-align:middle}
.q-flag-btn{margin-left:auto;border:1px solid #bbb;background:#fff;border-radius:3px;padding:3px 9px;font-size:12px;color:#555;display:inline-flex;align-items:center;gap:4px}
.q-flag-btn:hover{background:#fff8e1;border-color:#e0c060}
.q-flag-btn.active{background:#fff3cd;border-color:#e0c060;color:#7a5b00;font-weight:700}
.q-flag-btn .flag-icon{font-size:13px}
.q-prompt{margin:0 0 12px;font-size:15px;line-height:1.5}
.q-options label{display:flex;gap:10px;align-items:flex-start;padding:8px 10px;border:1px solid transparent;border-radius:3px;cursor:pointer;margin-bottom:4px}
.q-options label:hover{background:#eef5fb;border-color:#b8d6ea}
.q-options label.disabled{opacity:.45;cursor:not-allowed}
.q-options input[type=radio]{margin-top:3px}
.q-options .opt-key{font-weight:700;min-width:20px}
.q-options label.fb-correct{border-color:#0a7a3a;background:#f3fff3}
.q-options label.fb-wrong{border-color:#b30000;background:#fdeeee}

.exam-main.cw-full{grid-template-columns:1fr}
.exam-main.cw-full .passage-pane{display:none}
.exam-main.cw-full .questions-pane{border-right:none}

.cw-paragraph{background:#fff;border:1px solid #d4d4d4;border-radius:3px;padding:22px 24px 30px;font-size:16px;line-height:3.2;color:#111;max-width:980px;margin-left:auto;margin-right:auto}
.cw-blank{display:inline-block;vertical-align:baseline;margin:0 3px;position:relative}
.cw-input{display:inline-block;border:none;outline:none;background-color:transparent;background-image:repeating-linear-gradient(to right,#222 0,#222 calc(1ch - 3px),transparent calc(1ch - 3px),transparent 1ch);background-repeat:repeat-x;background-position:left bottom;background-size:100% 2px;font-family:'Courier New',monospace;font-size:16px;font-weight:700;color:#003a66;text-align:left;padding:0;margin:0;letter-spacing:0;caret-color:#006cb7;height:1.5em;line-height:1.5em;vertical-align:baseline}
.cw-input::selection{background:#cfe4f5}
.cw-input:focus{background-color:#f5faff}
.cw-input.complete{color:#0a7a3a}
.cw-input.complete:focus{background-color:#f3fbf6}
.cw-input.fb-wrong{color:#b30000}
.cw-input.fb-wrong:focus{background-color:#fdeeee}
.cw-hint{font-family:Arial,sans-serif;color:#666;font-size:12px;margin-top:12px}
.cw-answer{position:absolute;left:0;top:75%;margin-top:2px;font-family:'Courier New',monospace;font-size:11px;line-height:1.2;white-space:nowrap;padding:1px 6px;border-radius:3px;pointer-events:none;font-weight:700;z-index:2;box-shadow:0 1px 2px rgba(0,0,0,.08)}
.cw-answer.ok{background:#e6f5ec;color:#0a7a3a;border:1px solid #a8d9b8}
.cw-answer.bad{background:#fde8e8;color:#b30000;border:1px solid #e8a8a8}
.cw-answer .arr{color:#666;font-weight:400;margin-right:3px}

.insert-sentence{background:#eef5fb;border:1px solid #b8d6ea;padding:10px 12px;border-radius:3px;margin:10px 0 14px;font-style:italic}
.summary-options label{display:flex;gap:10px;align-items:flex-start;padding:8px 10px;border:1px solid transparent;border-radius:3px;cursor:pointer;margin-bottom:4px}
.summary-options label:hover{background:#eef5fb;border-color:#b8d6ea}
.summary-options label.disabled{opacity:.45;cursor:not-allowed}
.summary-options label.disabled:hover{background:transparent;border-color:transparent}
.summary-counter{font-size:12px;color:#003a66;background:#eef5fb;border:1px solid #b8d6ea;padding:4px 10px;border-radius:10px;display:inline-block;margin-bottom:10px;font-weight:700}
.summary-counter.full{background:#fff3cd;border-color:#e0c060;color:#7a5b00}

.fb-box{margin-top:14px;border-radius:4px;padding:12px 14px;font-size:14px;border:1px solid #ccc;background:#fafafa}
.fb-box.correct{border-color:#0a7a3a;background:#f3fff3}
.fb-box.incorrect{border-color:#b30000;background:#fdeeee}
.fb-box .fb-title{font-weight:700;margin-bottom:6px}
.fb-box.correct .fb-title{color:#0a7a3a}
.fb-box.incorrect .fb-title{color:#b30000}
.fb-box .fb-expected{color:#333;margin-top:4px}
.q-check-btn{margin-top:12px;border:1px solid #006cb7;background:#006cb7;color:#fff;border-radius:3px;padding:7px 16px;font-size:13px}
.q-check-btn:hover:not(:disabled){background:#005a9a}
.q-check-btn:disabled{background:#9bb;border-color:#9bb;color:#fff}

.exam-bottom{position:fixed;bottom:0;left:0;right:0;background:#f2f2f2;border-top:1px solid #c8c8c8;z-index:20}
.nav-bar{padding:8px 14px;display:flex;flex-wrap:wrap;gap:6px;align-items:center;background:#fafafa;border-bottom:1px solid #ddd;max-height:110px;overflow-y:auto}
.nav-btn{position:relative;flex:0 0 auto;min-width:36px;height:32px;border:1px solid #aaa;background:#fff;border-radius:3px;font-size:13px;font-weight:700;color:#333;cursor:pointer;padding:0 8px}
.nav-btn:hover{background:#eef5fb;border-color:#b8d6ea}
.nav-btn.answered{background:#006cb7;color:#fff;border-color:#006cb7}
.nav-btn.current{outline:2px solid #003a66;outline-offset:1px;box-shadow:0 0 0 2px #fff inset}
.nav-btn.current.answered{background:#006cb7;color:#fff}
.nav-btn.flagged::after{content:"";position:absolute;top:-4px;right:-4px;width:10px;height:10px;background:#f5b800;border-radius:50%;border:1px solid #b88600}
.nav-legend{display:flex;gap:12px;font-size:11px;color:#555;align-items:center;flex-wrap:wrap;padding:4px 14px;border-top:1px solid #e5e5e5;background:#f2f2f2}
.nav-legend .sw{display:inline-block;width:12px;height:12px;border-radius:2px;vertical-align:middle;margin-right:4px;border:1px solid #aaa}
.nav-legend .sw.answered{background:#006cb7;border-color:#006cb7}
.nav-legend .sw.current{outline:2px solid #003a66;outline-offset:1px}
.nav-legend .sw.flagged{background:#fff;position:relative}
.nav-legend .sw.flagged::after{content:"";position:absolute;top:-3px;right:-3px;width:7px;height:7px;background:#f5b800;border-radius:50%;border:1px solid #b88600}

.exam-footer{display:flex;justify-content:space-between;align-items:center;padding:6px 18px;font-size:13px;border-top:1px solid #e5e5e5;background:#f2f2f2}
.nav-info{color:#555}
.btn{border:1px solid #888;background:#fff;border-radius:3px;padding:7px 18px;color:#000;font-size:14px;min-width:90px;text-decoration:none;display:inline-block;text-align:center}
.btn:hover:not(:disabled){background:#eaeaea}
.btn.primary{background:#006cb7;border-color:#006cb7;color:#fff}
.btn.primary:hover:not(:disabled){background:#005a9a}
.btn.danger{background:#b30000;border-color:#b30000;color:#fff}
.btn.danger:hover:not(:disabled){background:#8f0000}

.start-wrap{max-width:820px;margin:60px auto;padding:30px 34px;border:1px solid #ccc;border-radius:4px}
.start-wrap h1{font-size:22px;margin:0 0 18px}
.start-wrap ul{padding-left:22px;line-height:1.8}
.mode-picker{margin:18px 0;border:1px solid #ccc;border-radius:4px;padding:14px 16px;background:#fafafa}
.mode-picker h3{margin:0 0 8px;font-size:16px;color:#003a66}
.mode-picker label{display:block;padding:10px 12px;border:1px solid #ddd;border-radius:3px;background:#fff;margin-bottom:8px;cursor:pointer}
.mode-picker label:hover{border-color:#b8d6ea;background:#eef5fb}
.mode-picker label.checked{border-color:#006cb7;background:#eef5fb;box-shadow:0 0 0 1px #006cb7 inset}
.mode-picker input{margin-right:8px}
.mode-picker .desc{color:#555;font-size:13px;margin-top:4px;display:block;padding-left:22px}
.start-wrap .btn.primary{margin-top:18px;font-size:15px;padding:10px 26px}

.start-cta-box{background:#f8fbff;border:1px solid #b8d6ea;border-radius:4px;padding:14px 16px;margin:16px 0 18px;display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap}
.start-cta-box .cta-text{color:#003a66;font-weight:700;font-size:15px}
.start-cta-box .cta-actions{display:flex;gap:8px;flex-wrap:wrap}
.start-cta-box .btn.primary{font-size:15px;padding:10px 26px;margin:0}

.previous-box{background:#f8fbff;border:1px solid #b8d6ea;border-radius:4px;padding:16px 18px;margin:18px 0}
.previous-box h3{margin:0 0 8px;font-size:16px;color:#003a66}
.previous-box .score{font-size:28px;font-weight:700;color:#006cb7}
.progress-box{background:#fff;border:1px solid #ccc;border-radius:4px;padding:16px 18px;margin:18px 0}
.progress-box h3{margin:0 0 4px;font-size:16px;color:#003a66}
.progress-box .sub{color:#777;font-size:12px;margin-bottom:10px}

.history-box{background:#fff;border:1px solid #ccc;border-radius:4px;padding:16px 18px;margin:18px 0}
.history-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:4px}
.history-head h3{margin:0;font-size:16px;color:#003a66}
.history-actions{display:flex;gap:8px;flex-wrap:wrap}
.history-actions .btn{min-width:auto;padding:5px 12px;font-size:13px}
.history-table{width:100%;border-collapse:collapse;font-size:14px;margin-top:12px}
.history-table th,.history-table td{text-align:left;padding:8px 10px;border-bottom:1px solid #eee}
.history-table th{background:#f2f6f9;font-weight:700;color:#333;font-size:13px}
.history-note{color:#777;font-size:12px;margin:12px 0 0}

.report-wrap{max-width:960px;margin:40px auto;padding:0 20px}
.report-card{border:1px solid #ccc;border-radius:4px;padding:26px 30px;margin-bottom:20px}
.report-score{font-size:46px;font-weight:700;color:#006cb7;line-height:1}
.report-score small{font-size:18px;color:#666;font-weight:400}
.report-meta{color:#555;margin-top:8px}
.review-table{width:100%;border-collapse:collapse;font-size:14px}
.review-table th,.review-table td{text-align:left;padding:8px 10px;border-bottom:1px solid #eee}
.review-table th{background:#f2f6f9;font-weight:700;color:#333}
.review-table .ok{color:#0a7a3a;font-weight:700}
.review-table .bad{color:#b30000;font-weight:700}
.type-chart{display:flex;gap:22px;flex-wrap:wrap;margin-top:12px}
.type-bar{flex:1;min-width:200px;border:1px solid #ccc;border-radius:4px;padding:12px 14px;background:#fff}
.type-bar h4{margin:0 0 6px;font-size:14px;text-transform:capitalize}
.bar-outer{height:14px;background:#eaeaea;border-radius:7px;overflow:hidden;margin:6px 0}
.bar-inner{height:100%;background:#006cb7}
.bar-inner.low{background:#b30000}
.bar-inner.mid{background:#d6a000}
.bar-inner.high{background:#0a7a3a}
.time-bar-outer{height:8px;background:#eaeaea;border-radius:4px;overflow:hidden;margin:6px 0}
.time-bar-inner{height:100%;background:#6f42c1}
.type-bar small{color:#555;display:block}

.review-item{border:1px solid #d4d4d4;border-radius:4px;padding:20px 22px;margin-bottom:18px;background:#fff}
.review-item.correct{border-left:6px solid #0a7a3a}
.review-item.incorrect{border-left:6px solid #b30000}
.review-head{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:10px;flex-wrap:wrap}
.review-num{font-weight:700;font-size:16px}
.review-badge{font-size:12px;font-weight:700;padding:3px 10px;border-radius:10px}
.review-badge.ok{background:#e6f5ec;color:#0a7a3a}
.review-badge.bad{background:#fde8e8;color:#b30000}
.review-type{font-size:12px;color:#003a66;background:#eef5fb;border:1px solid #b8d6ea;padding:2px 8px;border-radius:10px}
.review-time{font-size:12px;color:#6f42c1;background:#f1ecfa;border:1px solid #d6c8f0;padding:2px 8px;border-radius:10px;font-weight:700}
.review-prompt{font-weight:700;margin:0 0 10px}
.review-passage{background:#f7f9fb;border:1px solid #dde5ec;border-radius:3px;padding:14px 16px;margin-bottom:14px;font-size:14px;line-height:1.6;max-height:260px;overflow:auto}
.review-passage h4{margin:0 0 8px;font-size:13px;color:#003a66;text-transform:uppercase;letter-spacing:.5px}
.review-options{list-style:none;padding:0;margin:0}
.review-options li{padding:7px 10px;border:1px solid #e4e4e4;border-radius:3px;margin-bottom:4px;display:flex;gap:10px;align-items:flex-start;font-size:14px}
.review-options li.user-pick{border-color:#b8d6ea;background:#eef5fb}
.review-options li.correct-answer{border-color:#0a7a3a;background:#f3fff3}
.review-options li.user-pick.wrong-pick{border-color:#b30000;background:#fdeeee}
.review-options .tick{margin-left:auto;font-weight:700}
.review-options .tick.ok{color:#0a7a3a}
.review-options .tick.bad{color:#b30000}
.review-answer-block{margin-top:10px;font-size:14px}
.review-answer-block .lbl{font-weight:700;color:#333;margin-right:6px}
.review-answer-block .correct-val{color:#0a7a3a;font-weight:700}
.review-answer-block .user-val{color:#003a66;font-weight:700}
.review-answer-block .wrong-val{color:#b30000;font-weight:700}
.cw-review-para{background:#fbfbfb;border:1px solid #e4e4e4;border-radius:3px;padding:16px 18px 30px;font-family:'Courier New',monospace;line-height:3;font-size:14px}
.cw-review-para .ok{color:#0a7a3a;font-weight:700;border-bottom:2px solid #0a7a3a}
.cw-review-para .bad{color:#b30000;font-weight:700;border-bottom:2px solid #b30000}
.cw-review-para .blank-pos{position:relative;display:inline-block}
.review-points{font-size:12px;color:#777}
.review-filters{display:flex;gap:8px;margin-bottom:16px;flex-wrap:wrap}
.filter-btn{border:1px solid #aaa;background:#fff;padding:5px 12px;border-radius:14px;font-size:13px;color:#333}
.filter-btn.active{background:#006cb7;color:#fff;border-color:#006cb7}
.module-divider{margin:26px 0 14px;padding:10px 14px;background:#f1ecfa;border:1px solid #d6c8f0;border-radius:4px;color:#4a2a8a;font-weight:700;font-size:15px}

.module-desc-table{width:100%;border-collapse:collapse;margin:14px 0 18px;font-size:14px}
.module-desc-table th,.module-desc-table td{border:1px solid #999;padding:8px 10px;text-align:left;vertical-align:top}
.module-desc-table th{background:#b8d6ea;color:#003a66}
.module-list-item{padding:14px 16px;border:1px solid #d4d4d4;border-radius:4px;margin-bottom:10px;background:#fff}
.module-list-item h3{margin:0 0 6px;font-size:16px;color:#003a66}
.module-list-item p{margin:6px 0;color:#333;font-size:14px}

/* HTML passage support */
.passage-body b, .passage-body strong { font-weight: 700; }
.passage-body i, .passage-body em { font-style: italic; }
.passage-body u { text-decoration: underline; }
.passage-body mark { background: #fff3cd; padding: 1px 3px; border-radius: 2px; }
.passage-body span.highlight { background: #fff3cd; padding: 1px 3px; border-radius: 2px; }

@media print{
  .exam-bottom,.exam-footer,.nav-bar,.nav-legend{display:none!important}
  .review-filters{display:none!important}
}
</style>
</head>
<body>
<?php if ($view === 'start'): ?>
  <div class="start-wrap">
    <h1>TOEFL iBT Reading — <?php echo esc_html($post->post_title); ?></h1>
    <p>This section measures your ability to read and understand academic passages in English.</p>
    <ul>
      <li><strong>Exam mode:</strong> timed, scored at the end, recorded in history.</li>
      <li><strong>Practice mode:</strong> no timer, instant feedback per question, not recorded in history.</li>
      <li>You may move between questions using the Next / Previous buttons or the question navigator.</li>
      <li>Fill-in-the-blank answers show one underline per missing letter.</li>
      <li>Answers, flags, and per-question timing are saved in your browser. You may refresh safely.</li>
      <li>Use the flag button on any question to mark it for review.</li>
    </ul>

    <?php if (count($modules) > 1): ?>
      <h2 style="font-size:17px;margin:20px 0 8px;color:#003a66">Reading Section — Task Overview</h2>
      <table class="module-desc-table">
        <thead><tr><th style="width:34%">Type of Task</th><th>Description</th></tr></thead>
        <tbody>
          <tr><td>Complete the words</td><td>Fill in the missing letters in a paragraph.</td></tr>
          <tr><td>Read in Daily Life</td><td>Answer questions about everyday reading material.</td></tr>
          <tr><td>Read an Academic Passage</td><td>Answer questions about academic passages.</td></tr>
        </tbody>
      </table>

      <h2 style="font-size:17px;margin:20px 0 8px;color:#003a66">Modules in this test (<?php echo count($modules); ?>)</h2>
      <?php foreach ($modules as $mi => $m): ?>
        <div class="module-list-item">
          <h3><?php echo esc_html($m['title']); ?></h3>
          <?php foreach ($m['description'] as $para): ?>
            <p><?php echo esc_html($para); ?></p>
          <?php endforeach; ?>
          <?php if ($m['timeLimit'] > 0): ?>
            <p style="color:#555;font-size:13px;margin:4px 0 0"><strong>Time:</strong> <?php echo (int)$m['timeLimit']; ?> minutes</p>
          <?php endif; ?>
          <?php if ($hardBoundary && $mi < count($modules) - 1): ?>
            <p style="color:#b30000;font-size:13px;margin:6px 0 0"><strong>Note:</strong> Once you begin <?php echo esc_html($modules[$mi + 1]['title']); ?>, you will not be able to return to <?php echo esc_html($m['title']); ?>.</p>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>

    <form method="post" id="ptr-start-form">
      <?php wp_nonce_field('ptr_start', '_nonce'); ?>

      <div class="mode-picker">
        <h3>Choose your mode</h3>
        <label class="mode-option checked">
          <input type="radio" name="mode" value="exam" checked>
          <strong>Exam mode</strong>
          <span class="desc">Timed. Your score is recorded in history and shown on the progress chart.</span>
        </label>
        <label class="mode-option">
          <input type="radio" name="mode" value="practice">
          <strong>Practice mode</strong>
          <span class="desc">No timer. Check each answer and see the correct answer before moving on. Attempts are not recorded in history.</span>
        </label>
      </div>

      <div class="start-cta-box">
        <div class="cta-text">
          <?php echo $previous ? 'Ready for another attempt?' : 'Ready to begin?'; ?>
          <?php if ($previous): ?>
            <div style="font-weight:400;color:#555;font-size:13px;margin-top:2px">
              Previous: <strong><?php echo (int)$previous['scaled']; ?> / 30</strong>
              (raw <?php echo (int)$previous['raw_correct']; ?>/<?php echo (int)$previous['raw_total']; ?>).
            </div>
          <?php endif; ?>
        </div>
        <div class="cta-actions">
          <?php if ($previous): ?>
            <a class="btn" href="<?php echo esc_url(add_query_arg(['view' => 'report', 'attempt' => (int)$previous['id']], get_permalink($practice_id))); ?>">View previous report</a>
            <a class="btn" href="<?php echo esc_url(add_query_arg(['view' => 'review', 'attempt' => (int)$previous['id']], get_permalink($practice_id))); ?>">Review previous answers</a>
          <?php endif; ?>
          <button class="btn primary" type="submit" name="ptr_start" value="1"
                  id="ptr-start-btn"
                  data-has-previous="<?php echo $previous ? '1' : '0'; ?>"
                  <?php disabled(empty($pageList)); ?>>
            <?php echo $previous ? 'Re-take Test' : 'Begin Test'; ?>
          </button>
        </div>
      </div>

      <?php if (empty($pageList)): ?>
        <p style="color:#b30000;font-weight:700">No test content found. Add valid JSON in the "Reading Test Content" field on this Practice post.</p>
      <?php endif; ?>

      <?php if ($previous): ?>
        <div class="previous-box">
          <h3>You have already submitted this test.</h3>
          <p>Previous result: <span class="score"><?php echo (int)$previous['scaled']; ?> / 30</span>
             <small>(Raw: <?php echo (int)$previous['raw_correct']; ?> / <?php echo (int)$previous['raw_total']; ?>,
             submitted <?php echo esc_html($previous['submitted_at']); ?>)</small></p>
          <p style="margin-bottom:0">You can re-take the test if you wish; each exam-mode attempt is scored separately.</p>
        </div>
      <?php endif; ?>

      <?php if ($recentAttempts): ?>
        <div class="progress-box">
          <h3>Your progress (last <?php echo count($recentAttempts); ?> exam attempt<?php echo count($recentAttempts) === 1 ? '' : 's'; ?>)</h3>
          <div class="sub">Scaled score out of 30 — most recent on the right.</div>
          <?php echo ptr_render_progress_chart($recentAttempts); ?>
        </div>

        <div class="history-box">
          <div class="history-head">
            <h3>Manage attempt history</h3>
            <div class="history-actions">
              <button type="button" class="btn" id="ptr-hist-select-all">Select all</button>
              <button type="button" class="btn" id="ptr-hist-select-none">Clear</button>
              <button type="button" class="btn danger" id="ptr-hist-delete" disabled>Delete selected</button>
            </div>
          </div>
          <div class="sub">Tick the attempts you want to permanently remove. This also deletes their saved answers and timing data.</div>

          <table class="history-table">
            <thead>
              <tr>
                <th style="width:34px"><input type="checkbox" id="ptr-hist-cb-all" aria-label="Select all attempts"></th>
                <th>#</th>
                <th>Submitted</th>
                <th>Scaled</th>
                <th>Raw</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php
              $ordered = array_reverse($recentAttempts);
              foreach ($ordered as $ix => $a):
                $num = $ix + 1;
                $rid = (int)$a['id'];
              ?>
              <tr>
                <td><input type="checkbox" class="ptr-hist-cb" value="<?php echo $rid; ?>" aria-label="Select attempt <?php echo $num; ?>"></td>
                <td><?php echo $num; ?></td>
                <td><?php echo esc_html($a['submitted_at']); ?></td>
                <td><strong><?php echo (int)$a['scaled']; ?></strong></td>
                <td><?php echo (int)$a['raw_correct']; ?> / <?php echo (int)$a['raw_total']; ?></td>
                <td>
                  <a href="<?php echo esc_url(add_query_arg(['view' => 'report', 'attempt' => $rid], get_permalink($practice_id))); ?>">Report</a> ·
                  <a href="<?php echo esc_url(add_query_arg(['view' => 'review', 'attempt' => $rid], get_permalink($practice_id))); ?>">Review</a>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>

          <p class="history-note">
            Showing the 10 most recent exam-mode attempts. Practice-mode attempts are not recorded here.
          </p>
        </div>

        <script>
        window.PTR_DELETE_AJAX = {
          url: <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>,
          nonce: <?php echo wp_json_encode(wp_create_nonce('ptr_delete_attempts')); ?>,
          practiceId: <?php echo (int)$practice_id; ?>
        };
        </script>
        <script>
        (function () {
          var cfg = window.PTR_DELETE_AJAX;
          if (!cfg) return;
          var cbs      = Array.prototype.slice.call(document.querySelectorAll('.ptr-hist-cb'));
          var cbAll    = document.getElementById('ptr-hist-cb-all');
          var btnAll   = document.getElementById('ptr-hist-select-all');
          var btnNone  = document.getElementById('ptr-hist-select-none');
          var btnDel   = document.getElementById('ptr-hist-delete');
          if (!btnDel) return;
          function selected() { return cbs.filter(function (c) { return c.checked; }); }
          function refresh() {
            var n = selected().length;
            btnDel.disabled = n === 0;
            btnDel.textContent = n === 0 ? 'Delete selected' : 'Delete ' + n + ' selected';
            if (cbAll) { cbAll.checked = n === cbs.length && n > 0; cbAll.indeterminate = n > 0 && n < cbs.length; }
          }
          cbs.forEach(function (c) { c.addEventListener('change', refresh); });
          if (cbAll) cbAll.addEventListener('change', function () { cbs.forEach(function (c) { c.checked = cbAll.checked; }); refresh(); });
          if (btnAll)  btnAll.addEventListener('click',  function () { cbs.forEach(function (c) { c.checked = true;  }); refresh(); });
          if (btnNone) btnNone.addEventListener('click', function () { cbs.forEach(function (c) { c.checked = false; }); refresh(); });
          btnDel.addEventListener('click', function () {
            var ids = selected().map(function (c) { return c.value; });
            if (!ids.length) return;
            var msg = 'Permanently delete ' + ids.length + ' attempt' + (ids.length === 1 ? '' : 's') + '? This also removes their saved answers and timing data and cannot be undone.';
            if (!confirm(msg)) return;
            btnDel.disabled = true; btnDel.textContent = 'Deleting…';
            var fd = new FormData();
            fd.append('action', 'ptr_delete_attempts');
            fd.append('_nonce', cfg.nonce);
            fd.append('practice_id', cfg.practiceId);
            ids.forEach(function (id) { fd.append('attempt_ids[]', id); });
            fetch(cfg.url, { method: 'POST', credentials: 'same-origin', body: fd })
              .then(function (r) { return r.json(); })
              .then(function (res) { if (res && res.success) window.location.reload(); else { alert((res && res.data && res.data.message) ? res.data.message : 'Delete failed.'); refresh(); } })
              .catch(function () { alert('Network error while deleting. Please try again.'); refresh(); });
          });
          refresh();
        })();
        </script>
      <?php endif; ?>
    </form>
  </div>

  <script>
  (function () {
    var opts = document.querySelectorAll('.mode-option');
    var startBtn = document.getElementById('ptr-start-btn');
    var hasPrev = startBtn && startBtn.dataset.hasPrevious === '1';
    function updateButtonLabel() {
      if (!startBtn) return;
      var selected = document.querySelector('.mode-option input[type=radio]:checked');
      var mode = selected ? selected.value : 'exam';
      if (mode === 'practice') startBtn.textContent = 'Start practice';
      else startBtn.textContent = hasPrev ? 'Re-take Test' : 'Begin Test';
    }
    opts.forEach(function (lbl) {
      var inp = lbl.querySelector('input[type=radio]');
      if (!inp) return;
      inp.addEventListener('change', function () {
        opts.forEach(function (l) { l.classList.remove('checked'); });
        if (inp.checked) lbl.classList.add('checked');
        updateButtonLabel();
      });
      if (inp.checked) lbl.classList.add('checked'); else lbl.classList.remove('checked');
    });
    updateButtonLabel();
  })();
  </script>

<?php elseif ($view === 'module'):
    $mi = (int)($_GET['module'] ?? 0);
    if (!isset($modules[$mi])) {
        echo '<p style="padding:40px;font-family:Arial">Invalid module. <a href="' . esc_url(get_permalink($practice_id)) . '">Start over</a>.</p>';
        return;
    }
    $mod = $modules[$mi];
    $prevMod = $mi > 0 ? $modules[$mi - 1] : null;
    $nextMod = isset($modules[$mi + 1]) ? $modules[$mi + 1] : null;
?>
  <div class="start-wrap">
    <h1>
      <?php echo esc_html($mod['title']); ?>
      <span class="module-chip"><?php echo (int)($mi + 1); ?> of <?php echo count($modules); ?></span>
      <span class="mode-chip <?php echo $attempt_mode === 'practice' ? 'practice' : ''; ?>" style="vertical-align:middle;margin-left:8px"><?php echo $attempt_mode === 'practice' ? 'Practice' : 'Exam'; ?></span>
    </h1>
    <?php foreach ($mod['description'] as $para): ?>
      <p><?php echo esc_html($para); ?></p>
    <?php endforeach; ?>
    <?php if ($mod['timeLimit'] > 0 && $attempt_mode === 'exam'): ?>
      <p style="color:#555"><strong>Time for this module:</strong> <?php echo (int)$mod['timeLimit']; ?> minutes.</p>
    <?php endif; ?>
    <?php if ($hardBoundary && $nextMod): ?>
      <p style="color:#b30000;font-weight:700">
        Once you begin this module, you will not be able to return to <?php echo esc_html($prevMod ? $prevMod['title'] : 'the previous module'); ?>.
      </p>
    <?php endif; ?>
    <?php if (!$hardBoundary && $prevMod): ?>
      <p style="color:#555;font-size:13px">
        You may return to <?php echo esc_html($prevMod['title']); ?> from the exam view using the Previous Module button.
      </p>
    <?php endif; ?>

    <form id="ptr-module-form" data-attempt="<?php echo (int)$attempt['id']; ?>" data-module="<?php echo $mi; ?>">
      <button class="btn primary" type="submit">Continue</button>
    </form>
    <script>
    window.PTR_ENTER_MODULE = {
      url: <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>,
      nonce: <?php echo wp_json_encode(wp_create_nonce('ptr_enter_module')); ?>
    };
    </script>
    <script>
    (function(){
      var f = document.getElementById('ptr-module-form');
      if (!f) return;
      f.addEventListener('submit', function(e){
        e.preventDefault();
        var cfg = window.PTR_ENTER_MODULE;
        var fd = new FormData();
        fd.append('action','ptr_enter_module');
        fd.append('_nonce',cfg.nonce);
        fd.append('attempt_id',f.dataset.attempt);
        fd.append('module_index',f.dataset.module);
        fetch(cfg.url,{method:'POST',credentials:'same-origin',body:fd})
          .then(function(r){ return r.json(); })
          .then(function(res){
            if (res && res.success) {
              var qs = new URLSearchParams(location.search);
              qs.set('view','exam'); qs.set('module',f.dataset.module);
              location.search = qs.toString();
            } else {
              alert((res&&res.data&&res.data.message)||'Could not enter module.');
            }
          })
          .catch(function(){ alert('Network error while entering module.'); });
      });
    })();
    </script>
  </div>

<?php elseif ($view === 'exam'):
    $currentModule = max(0, min(count($modules) - 1, (int)($_GET['module'] ?? ($attempt['module_index'] ?? 0))));
    $moduleStartIdx = 0;
    for ($i = 0; $i < $currentModule; $i++) $moduleStartIdx += $perModule[$i];
    $modulePages = array_slice($pageList, $moduleStartIdx, $perModule[$currentModule]);
    $total_pages = count($modulePages);
    $is_practice = ($attempt_mode === 'practice');
    $hasNextModule = ($currentModule + 1 < count($modules));
    $hasPrevModule = ($currentModule > 0) && !$hardBoundary;
    $isLastModule = ($currentModule === count($modules) - 1);
    $moduleQuestionStart = $perModuleQuestionStart[$currentModule] ?? 1;
    $moduleQuestionCount = $perModuleQuestionCount[$currentModule] ?? $total_pages;
?>
  <div class="exam-header">
    <span class="title">
      <?php echo esc_html($modules[$currentModule]['title']); ?>
      <span class="module-chip"><?php echo (int)($currentModule + 1); ?> / <?php echo count($modules); ?></span>
      <span class="mode-chip <?php echo $is_practice ? 'practice' : ''; ?>"><?php echo $is_practice ? 'Practice' : 'Exam'; ?></span>
    </span>
    <div class="nav-controls">
      <?php if ($hasPrevModule): ?>
        <button type="button" class="btn" id="ptr-prev-module" title="Return to <?php echo esc_attr($modules[$currentModule - 1]['title']); ?>">◀ Previous Module</button>
      <?php endif; ?>
      <button type="button" class="btn" id="ptr-prev">◀ Previous</button>
      <span class="page-info" id="ptr-page-info">1 / <?php echo (int)$total_pages; ?></span>
      <button type="button" class="btn" id="ptr-next">Next ▶</button>
    </div>
    <?php if (!$is_practice): ?>
    <div class="exam-timer-wrap">
      <span class="exam-timer" id="exam-timer" data-seconds="<?php echo (int)$remaining; ?>"><?php echo gmdate('H:i:s', $remaining); ?></span>
      <button type="button" class="timer-toggle" id="ptr-timer-toggle" title="Hide timer" aria-label="Hide timer">
        <svg id="ptr-eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>
        <svg id="ptr-eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="display:none"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><path d="M1 1l22 22"/></svg>
      </button>
    </div>
    <?php endif; ?>

    <?php if ($is_practice): ?>
      <button type="button" id="ptr-submit" class="btn primary">Submit Test</button>
    <?php endif; ?>

    <?php if (!$is_practice && $isLastModule): ?>
      <button type="button" id="ptr-submit" class="btn primary" style="display:none">Submit Test</button>
    <?php endif; ?>
  </div>

  <form id="exam-form" novalidate>
    <?php wp_nonce_field('ptr_submit', '_nonce'); ?>
    <?php if ($is_practice): ?>
      <?php wp_nonce_field('ptr_check', '_check_nonce'); ?>
    <?php endif; ?>
    <?php wp_nonce_field('ptr_advance_module', '_advance_nonce'); ?>
    <?php wp_nonce_field('ptr_autosave', '_autosave_nonce'); ?>
    <input type="hidden" name="attempt_id" value="<?php echo (int)$attempt['id']; ?>">
    <input type="hidden" name="practice_id" value="<?php echo (int)$practice_id; ?>">
    <input type="hidden" name="module_index" value="<?php echo (int)$currentModule; ?>">
    <input type="hidden" name="mode" value="<?php echo $is_practice ? 'practice' : 'exam'; ?>">

    <div class="exam-main">
      <div class="passage-pane" id="ptr-passage-pane"></div>
      <div class="questions-pane" id="ptr-questions-pane"></div>
    </div>

    <div class="exam-bottom" id="ptr-exam-bottom">
      <div class="nav-bar" id="ptr-nav-bar" role="navigation" aria-label="Question navigator"></div>
      <div class="nav-legend">
        <span><span class="sw answered"></span>Answered</span>
        <span><span class="sw current"></span>Current</span>
        <span><span class="sw flagged"></span>Flagged for review</span>
        <span style="margin-left:auto"><?php echo (int)$moduleQuestionCount; ?> questions<?php echo $is_practice ? '' : ' · ' . (int)($modules[$currentModule]['timeLimit'] ?: $time_limit) . ' min'; ?></span>
      </div>
      <div class="exam-footer">
        <span class="nav-info" id="ptr-nav-info">Question 1 of <?php echo (int)$total_pages; ?></span>
        <span></span>
      </div>
    </div>
  </form>

  <script>
  window.PTR_AJAX = {
    url: <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>,
    checkNonce: <?php echo wp_json_encode($is_practice ? wp_create_nonce('ptr_check') : ''); ?>,
    advanceNonce: <?php echo wp_json_encode(wp_create_nonce('ptr_advance_module')); ?>,
    autosaveNonce: <?php echo wp_json_encode(wp_create_nonce('ptr_autosave')); ?>
  };
  window.PTR_PAGES            = <?php echo wp_json_encode($modulePages); ?>;
  window.PTR_ATTEMPT_ID       = <?php echo (int)$attempt['id']; ?>;
  window.PTR_PRACTICE_ID      = <?php echo (int)$practice_id; ?>;
  window.PTR_IS_PRACTICE      = <?php echo $is_practice ? 'true' : 'false'; ?>;
  window.PTR_MODULE_INDEX     = <?php echo (int)$currentModule; ?>;
  window.PTR_MODULE_COUNT     = <?php echo (int)count($modules); ?>;
  window.PTR_HARD_BOUNDARY    = <?php echo $hardBoundary ? 'true' : 'false'; ?>;
  window.PTR_HAS_NEXT_MODULE  = <?php echo $hasNextModule ? 'true' : 'false'; ?>;
  window.PTR_IS_LAST_MODULE   = <?php echo $isLastModule ? 'true' : 'false'; ?>;
  window.PTR_NEXT_MODULE_URL  = <?php echo wp_json_encode($hasNextModule ? add_query_arg(['view'=>'module','attempt'=>(int)$attempt['id'],'module'=>$currentModule+1], get_permalink($practice_id)) : ''); ?>;
  window.PTR_QUESTION_START   = <?php echo (int)$moduleQuestionStart; ?>;
  window.PTR_QUESTION_COUNT   = <?php echo (int)$moduleQuestionCount; ?>;
  </script>
  <script>
  (function () {
    var pages = window.PTR_PAGES || [];
    var total = pages.length;
    var current = 0;
    var attemptId = window.PTR_ATTEMPT_ID || 0;
    var practiceId = window.PTR_PRACTICE_ID || 0;
    var isPractice = !!window.PTR_IS_PRACTICE;
    var moduleIndex = window.PTR_MODULE_INDEX || 0;
    var hasNextModule = !!window.PTR_HAS_NEXT_MODULE;
    var isLastModule = !!window.PTR_IS_LAST_MODULE;
    var questionStart = window.PTR_QUESTION_START || 1;
    var questionCount = window.PTR_QUESTION_COUNT || total;

    var storageKey   = 'ptr_answers_' + attemptId;
    var pageKey      = 'ptr_page_' + attemptId + '_m' + moduleIndex;
    var flagKey      = 'ptr_flags_' + attemptId;
    var timerVisKey  = 'ptr_timer_visible_' + attemptId;
    var timeKey      = 'ptr_time_' + attemptId;
    var checkedKey   = 'ptr_checked_' + attemptId;

    var timerEl       = document.getElementById('exam-timer');
    var timerToggle   = document.getElementById('ptr-timer-toggle');
    var eyeOpen       = document.getElementById('ptr-eye-open');
    var eyeClosed     = document.getElementById('ptr-eye-closed');
    var passagePane   = document.getElementById('ptr-passage-pane');
    var questionsPane = document.getElementById('ptr-questions-pane');
    var prevBtn       = document.getElementById('ptr-prev');
    var nextBtn       = document.getElementById('ptr-next');
    var prevModBtn    = document.getElementById('ptr-prev-module');
    var pageInfo      = document.getElementById('ptr-page-info');
    var submitBtn     = document.getElementById('ptr-submit');
    var navBar        = document.getElementById('ptr-nav-bar');
    var navInfo       = document.getElementById('ptr-nav-info');
    var bottomBar     = document.getElementById('ptr-exam-bottom');
    var form          = document.getElementById('exam-form');
    var submitting    = false;

    function syncBottomBarHeight() {
      if (!bottomBar) return;
      var h = bottomBar.getBoundingClientRect().height;
      document.documentElement.style.setProperty('--ptr-bottom-h', Math.ceil(h) + 'px');
    }
    if (typeof ResizeObserver !== 'undefined' && bottomBar) {
      new ResizeObserver(syncBottomBarHeight).observe(bottomBar);
    }
    window.addEventListener('resize', syncBottomBarHeight);
    setTimeout(syncBottomBarHeight, 0);
    setTimeout(syncBottomBarHeight, 200);

    function beforeUnloadHandler(e) {
      if (submitting) return;
      e.preventDefault();
      e.returnValue = 'Your test is in progress. If you leave now, the attempt timer will keep running. Are you sure?';
      return e.returnValue;
    }
    window.addEventListener('beforeunload', beforeUnloadHandler);

    var answerStore = {};
    var flagStore = {};
    var timeStore = {};
    var checkedStore = {};

    function loadJSON(key, fallback) {
      try { var raw = localStorage.getItem(key); if (raw) return JSON.parse(raw); } catch (e) {}
      return fallback;
    }
    function saveJSON(key, val) { try { localStorage.setItem(key, JSON.stringify(val)); } catch (e) {} }

    answerStore  = loadJSON(storageKey, {}) || {};
    flagStore    = loadJSON(flagKey, {}) || {};
    timeStore    = loadJSON(timeKey, {}) || {};
    checkedStore = loadJSON(checkedKey, {}) || {};

    function persistAnswers() { saveJSON(storageKey, answerStore); }
    function persistFlags()   { saveJSON(flagKey, flagStore); }
    function persistTimes()   { saveJSON(timeKey, timeStore); }
    function persistChecked() { saveJSON(checkedKey, checkedStore); }

    function loadPageIndex() {
      try {
        var p = parseInt(localStorage.getItem(pageKey), 10);
        if (!isNaN(p) && p >= 0 && p < total) current = p;
      } catch (e) {}
    }
    function persistPageIndex() { try { localStorage.setItem(pageKey, String(current)); } catch (e) {} }
    function clearStorage() {
      try {
        localStorage.removeItem(storageKey);
        localStorage.removeItem(pageKey);
        localStorage.removeItem(flagKey);
        localStorage.removeItem(timeKey);
        localStorage.removeItem(checkedKey);
      } catch (e) {}
    }

    function escHtml(s) {
      return String(s == null ? '' : s)
        .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
        .replace(/"/g,'&quot;').replace(/'/g,'&#39;');
    }

    function passageHtml(s) {
      return String(s == null ? '' : s);
    }

    var tickStart = null;
    var tickKey = null;
    function startTimerFor(key) { stopTimer(); tickKey = key; tickStart = Date.now(); }
    function stopTimer() {
      if (tickKey && tickStart != null) {
        var elapsed = Math.max(0, Math.floor((Date.now() - tickStart) / 1000));
        if (elapsed > 0) { timeStore[tickKey] = (timeStore[tickKey] || 0) + elapsed; persistTimes(); }
      }
      tickKey = null;
      tickStart = null;
    }
    setInterval(function () {
      if (tickKey && tickStart != null) {
        var now = Date.now();
        var elapsed = Math.max(0, Math.floor((now - tickStart) / 1000));
        if (elapsed > 0) { timeStore[tickKey] = (timeStore[tickKey] || 0) + elapsed; tickStart = now; persistTimes(); }
      }
    }, 15000);

    function applyTimerVisibility(visible) {
      if (!timerEl || !eyeOpen || !eyeClosed) return;
      if (visible) {
        timerEl.classList.remove('hidden');
        eyeOpen.style.display = '';
        eyeClosed.style.display = 'none';
        if (timerToggle) { timerToggle.title = 'Hide timer'; timerToggle.setAttribute('aria-label', 'Hide timer'); }
      } else {
        timerEl.classList.add('hidden');
        eyeOpen.style.display = 'none';
        eyeClosed.style.display = '';
        if (timerToggle) { timerToggle.title = 'Show timer'; timerToggle.setAttribute('aria-label', 'Show timer'); }
      }
    }
    function loadTimerVisibility() {
      var v = null;
      try { v = localStorage.getItem(timerVisKey); } catch (e) {}
      if (v === '0') return false;
      return true;
    }
    if (timerToggle) {
      timerToggle.addEventListener('click', function () {
        var nowHidden = !timerEl.classList.contains('hidden');
        applyTimerVisibility(!nowHidden);
        try { localStorage.setItem(timerVisKey, nowHidden ? '0' : '1'); } catch (e) {}
      });
    }
    applyTimerVisibility(loadTimerVisibility());

    function renderPassage(passage) {
      var paragraphs = passage.paragraphs && passage.paragraphs.length
        ? passage.paragraphs
        : (passage.body ? passage.body.split(/\n\s*\n/) : []);
      var html = '<h2>' + escHtml(passage.title || '') + '</h2><div class="passage-body">';
      paragraphs.forEach(function (p) {
        var safe = String(p).replace(/\[(\d+)\]/g, '<span class="slot-marker">[$1]</span>');
        html += '<p>' + safe + '</p>';
      });
      html += '</div>';
      passagePane.innerHTML = html;
    }

    function buildCwWidget(key, blankIdx, missingLen, currentValue) {
      var widthStyle = 'width:' + missingLen + 'ch;';
      return '<span class="cw-blank" data-blankwrap="' + blankIdx + '">'
        + '<input type="text" class="cw-input" '
        + 'name="answers[' + key + '][' + blankIdx + ']" '
        + 'maxlength="' + missingLen + '" '
        + 'data-len="' + missingLen + '" '
        + 'data-key="' + key + '" '
        + 'data-blank="' + blankIdx + '" '
        + 'value="' + escHtml(currentValue || '') + '" '
        + 'style="' + widthStyle + '" '
        + 'autocomplete="off" autocorrect="off" autocapitalize="off" '
        + 'spellcheck="false" inputmode="latin" '
        + 'aria-label="Missing letters, ' + missingLen + ' required">'
        + '</span>';
    }

    function cwVisiblePrefix(blank) {
      if (!blank) return '';
      if (typeof blank.visible === 'string') return blank.visible;
      var full = String(blank.full || '');
      var miss = String(blank.missing || '');
      if (!full || !miss) return '';
      var i = full.indexOf(miss);
      if (i < 0) return '';
      return full.slice(0, i);
    }

    function cwVisibleSuffix(blank) {
      if (!blank) return '';
      var full = String(blank.full || '');
      var miss = String(blank.missing || '');
      if (!full || !miss) return '';
      var i = full.indexOf(miss);
      if (i < 0) return '';
      return full.slice(i + miss.length);
    }

    function buildCwParagraph(q, key) {
      var tokens = q.paragraph.split(/(\{\d+\})/g);
      var out = '';
      var blanks = q.blanks || [];
      for (var t = 0; t < tokens.length; t++) {
        var tok = tokens[t];
        var m = tok.match(/^\{(\d+)\}$/);
        if (!m) { out += escHtml(tok); continue; }
        var idx = parseInt(m[1], 10) - 1;
        var b = blanks[idx] || { missing: '' };
        var missingLen = (b.missing || '').length;
        if (missingLen < 1) continue;

        var storeKey = 'answers[' + key + '][' + idx + ']';
        var val = answerStore[storeKey] || '';

        out += escHtml(cwVisiblePrefix(b));
        out += buildCwWidget(key, idx, missingLen, val);
        out += escHtml(cwVisibleSuffix(b));
      }
      return out;
    }

    function wireCwInputs() {
      var inputs = questionsPane.querySelectorAll('input.cw-input');
      inputs.forEach(function (inp) {
        var len = parseInt(inp.dataset.len, 10) || 0;
        var name = inp.name;

        function updateComplete() {
          if ((inp.value || '').length >= len) inp.classList.add('complete');
          else inp.classList.remove('complete');
        }
        updateComplete();

        function advanceIfComplete() {
          if ((inp.value || '').length >= len) {
            var all = Array.prototype.slice.call(questionsPane.querySelectorAll('input.cw-input'));
            var i = all.indexOf(inp);
            if (i >= 0 && i < all.length - 1) {
              var next = all[i + 1];
              next.focus();
              var v = next.value || '';
              try { next.setSelectionRange(v.length, v.length); } catch (e) {}
            }
          }
        }

        inp.addEventListener('input', function () {
          var cleaned = inp.value.replace(/[^A-Za-z]/g, '').slice(0, len);
          if (cleaned !== inp.value) {
            var caret = inp.selectionStart || cleaned.length;
            var removedBefore = inp.value.slice(0, caret).replace(/[A-Za-z]/g, '').length;
            inp.value = cleaned;
            var newCaret = Math.max(0, Math.min(cleaned.length, caret - removedBefore));
            try { inp.setSelectionRange(newCaret, newCaret); } catch (e) {}
          }
          answerStore[name] = inp.value;
          persistAnswers();
          updateComplete();
          if (inp.value.length === len) setTimeout(advanceIfComplete, 0);
          refreshNav();
        });
        inp.addEventListener('change', function () {
          answerStore[name] = inp.value;
          persistAnswers();
          updateComplete();
          refreshNav();
        });
      });
    }

    function bindSummaryLimit(key) {
      var counter = document.getElementById('sum-counter-' + key);
      var box = questionsPane.querySelector('.summary-options[data-key="' + key + '"]');
      if (!counter || !box) return;
      var limit = parseInt(box.dataset.limit, 10) || 3;
      var inputs = box.querySelectorAll('input[type=checkbox]');

      function syncStoreFromDom() {
        var storeName = 'answers[' + key + ']';
        var obj = {};
        inputs.forEach(function (inp) { if (inp.checked) obj[inp.value] = true; });
        if (Object.keys(obj).length) answerStore[storeName] = obj;
        else delete answerStore[storeName];
        persistAnswers();
      }

      function refresh() {
        var checked = 0;
        inputs.forEach(function (inp) { if (inp.checked) checked++; });
        counter.textContent = 'Selected ' + checked + ' / ' + limit;
        counter.classList.toggle('full', checked >= limit);
        inputs.forEach(function (inp) {
          var lbl = inp.closest('label');
          var atLimit = checked >= limit;
          if (atLimit && !inp.checked) { inp.disabled = true; lbl.classList.add('disabled'); }
          else { inp.disabled = false; lbl.classList.remove('disabled'); }
        });
      }

      inputs.forEach(function (inp) {
        inp.addEventListener('change', function () {
          var checked = 0;
          inputs.forEach(function (i) { if (i.checked) checked++; });
          if (checked > limit) inp.checked = false;
          refresh();
          syncStoreFromDom();
          refreshNav();
        });
      });

      refresh();
      inputs.forEach(function (inp) {
        if (answerStore['answers[' + key + ']'] && answerStore['answers[' + key + ']'][inp.value]) inp.checked = true;
      });
      refresh();
      syncStoreFromDom();
    }

    function renderQuestion(page) {
      var q = page.question;
      var key = page.key;
      var typeTag = q.questionType ? '<span class="q-type-tag">' + escHtml(q.questionType) + '</span>' : '';
      var flagActive = flagStore[key] ? ' active' : '';
      var flagLabel = flagStore[key] ? 'Flagged' : 'Flag';
      var flagHtml = '<button type="button" class="q-flag-btn' + flagActive + '" data-flagkey="' + escHtml(key) + '"><span class="flag-icon">⚑</span> <span class="flag-lbl">' + flagLabel + '</span></button>';

      var qOffset = 0;
      for (var i = 0; i < current; i++) {
        qOffset += (pages[i].blanksCount || 1);
      }
      var qNum = questionStart + qOffset;

      var html = '<div class="q-block"><div class="q-num">Question ' + qNum + ' of ' + questionCount + typeTag + flagHtml + '</div>';

      if (q.type === 'mcq') {
        html += '<p class="q-prompt">' + escHtml(q.prompt) + '</p><div class="q-options">';
        q.options.forEach(function (o) {
          var id = key + '_' + o.key;
          html += '<label for="' + escHtml(id) + '" data-optkey="' + escHtml(o.key) + '"><input type="radio" name="answers[' + escHtml(key) + ']" id="' + escHtml(id) + '" value="' + escHtml(o.key) + '"><span class="opt-key">' + escHtml(o.key) + '.</span><span>' + escHtml(o.text) + '</span></label>';
        });
        html += '</div>';
      } else if (q.type === 'insert_text') {
        html += '<p class="q-prompt">' + escHtml(q.prompt) + '</p>';
        html += '<div class="insert-sentence">' + escHtml(q.sentence) + '</div><div class="q-options">';
        q.options.forEach(function (o) {
          var id = key + '_' + o.key;
          html += '<label for="' + escHtml(id) + '" data-optkey="' + escHtml(o.key) + '"><input type="radio" name="answers[' + escHtml(key) + ']" id="' + escHtml(id) + '" value="' + escHtml(o.key) + '"><span>' + escHtml(o.text) + '</span></label>';
        });
        html += '</div>';
      } else if (q.type === 'summary') {
        var correctCount = (q.answerKey && q.answerKey.length) ? q.answerKey.length : 3;
        var limit = (typeof q.maxSelections === 'number' && q.maxSelections > 0) ? q.maxSelections : correctCount;
        html += '<p class="q-prompt">' + escHtml(q.prompt) + '</p>';
        html += '<div class="summary-counter" id="sum-counter-' + escHtml(key) + '" data-limit="' + limit + '">Selected 0 / ' + limit + '</div>';
        html += '<div class="summary-options" data-limit="' + limit + '" data-key="' + escHtml(key) + '">';
        q.options.forEach(function (o) {
          var id = key + '_' + o.key;
          html += '<label for="' + escHtml(id) + '" data-optkey="' + escHtml(o.key) + '"><input type="checkbox" name="answers[' + escHtml(key) + '][]" id="' + escHtml(id) + '" value="' + escHtml(o.key) + '"><span class="opt-key">' + escHtml(o.key) + '.</span><span>' + escHtml(o.text) + '</span></label>';
        });
        html += '</div>';
      } else if (q.type === 'complete_words') {
        var para = buildCwParagraph(q, key);
        html += '<p class="cw-hint" style="margin:0 0 10px">Fill in the missing letters of each blank. Each blank has one underline per missing letter.</p>';
        html += '<div class="cw-paragraph">' + para + '</div>';
        html += '<p class="cw-hint">Type the letters — the cursor moves to the next blank automatically when the current one is complete.</p>';
      }

      if (isPractice) {
        html += '<div id="ptr-fb-' + escHtml(key) + '"></div>';
        html += '<button type="button" class="q-check-btn" id="ptr-check-' + escHtml(key) + '">Check answer</button>';
      }

      html += '</div>';
      questionsPane.innerHTML = html;

      if (isPractice && checkedStore[key]) {
        var restored = checkedStore[key];
        if (restored && typeof restored === 'object') {
          renderPracticeFeedback(key, restored);
          markOptionFeedback(key, restored);
          markCwFeedback(key, restored);
        }
      }

      if (q.type === 'summary') bindSummaryLimit(key);
      if (q.type === 'complete_words') wireCwInputs();
      bindFlagButton(key);
      if (isPractice) bindCheckButton(key);
    }

    function bindFlagButton(key) {
      var btn = questionsPane.querySelector('.q-flag-btn[data-flagkey="' + key + '"]');
      if (!btn) return;
      btn.addEventListener('click', function () {
        if (flagStore[key]) delete flagStore[key];
        else flagStore[key] = true;
        persistFlags();
        var active = !!flagStore[key];
        btn.classList.toggle('active', active);
        var lbl = btn.querySelector('.flag-lbl');
        if (lbl) lbl.textContent = active ? 'Flagged' : 'Flag';
        refreshNav();
      });
    }

    function gatherAnswerFor(key) {
      var inputs = questionsPane.querySelectorAll('[name^="answers[' + key + ']"]');
      if (!inputs.length) return null;
      var first = inputs[0];
      if (first.type === 'checkbox') {
        var arr = [];
        inputs.forEach(function (i) { if (i.checked) arr.push(i.value); });
        return arr;
      }
      if (first.type === 'radio') {
        for (var i = 0; i < inputs.length; i++) if (inputs[i].checked) return inputs[i].value;
        return '';
      }
      var map = {};
      inputs.forEach(function (i) {
        var m = i.name.match(/\[(\d+)\]$/);
        if (m) map[m[1]] = i.value;
      });
      return map;
    }

    function bindCheckButton(key) {
      var btn = document.getElementById('ptr-check-' + key);
      if (!btn) return;
      btn.addEventListener('click', function () {
        captureAnswers();
        var answer = gatherAnswerFor(key);
        btn.disabled = true;
        btn.textContent = 'Checking…';
        var fd = new FormData();
        fd.append('action', 'ptr_check');
        fd.append('_nonce', window.PTR_AJAX.checkNonce);
        fd.append('attempt_id', attemptId);
        fd.append('practice_id', practiceId);
        fd.append('question_key', key);
        if (Array.isArray(answer)) answer.forEach(function (v) { fd.append('answer[]', v); });
        else if (answer && typeof answer === 'object') Object.keys(answer).forEach(function (i) { fd.append('answer[' + i + ']', answer[i]); });
        else if (answer != null) fd.append('answer', answer);
        fetch(window.PTR_AJAX.url, { method: 'POST', credentials: 'same-origin', body: fd })
          .then(function (r) { return r.json(); })
          .then(function (res) {
            btn.disabled = false; btn.textContent = 'Check answer';
            if (res && res.success) {
              checkedStore[key] = res.data; persistChecked();
              renderPracticeFeedback(key, res.data);
              markOptionFeedback(key, res.data);
              markCwFeedback(key, res.data);
            } else alert((res && res.data && res.data.message) ? res.data.message : 'Check failed.');
          })
          .catch(function () { btn.disabled = false; btn.textContent = 'Check answer'; alert('Network error while checking the answer.'); });
      });
    }

    function renderPracticeFeedback(key, data) {
      var box = document.getElementById('ptr-fb-' + key);
      if (!box) return;
      var cls = data.correct ? 'correct' : 'incorrect';
      var title = data.correct ? '✓ Correct' : '✗ Incorrect';
      var pts = ' (' + (data.points || 0) + '/' + (data.max || 1) + ' pts)';
      var html = '<div class="fb-box ' + cls + '"><div class="fb-title">' + title + pts + '</div>';
      var expected = data.expected;
      if (expected != null) {
        if (Array.isArray(expected)) html += '<div class="fb-expected"><strong>Correct answer:</strong> ' + escHtml(expected.join(', ')) + '</div>';
        else html += '<div class="fb-expected"><strong>Correct answer:</strong> ' + escHtml(String(expected)) + '</div>';
      }
      html += '</div>';
      box.innerHTML = html;
    }

    function markOptionFeedback(key, data) {
      if (data == null) return;
      var expected = data.expected;
      if (!Array.isArray(expected)) expected = [expected];
      var expectedSet = {};
      expected.forEach(function (v) { expectedSet[String(v)] = true; });
      var labels = questionsPane.querySelectorAll('.q-options label, .summary-options label');
      labels.forEach(function (lbl) {
        var optKey = lbl.dataset.optkey;
        if (optKey == null) return;
        if (expectedSet[String(optKey)]) lbl.classList.add('fb-correct');
        else if (lbl.querySelector('input').checked) lbl.classList.add('fb-wrong');
      });
    }

    function markCwFeedback(key, data) {
      if (data == null || !Array.isArray(data.expected)) return;
      var expectedArr = data.expected;
      questionsPane.querySelectorAll('.cw-answer').forEach(function (n) { n.remove(); });
      var wraps = questionsPane.querySelectorAll('.cw-blank');
      wraps.forEach(function (wrap) {
        var inp = wrap.querySelector('input.cw-input');
        if (!inp) return;
        var idx = parseInt(inp.dataset.blank, 10);
        if (isNaN(idx)) return;
        var expected = String(expectedArr[idx] || '');
        if (!expected) return;
        var got = (inp.value || '');
        var hit = expected !== '' && got.toLowerCase() === expected.toLowerCase();
        var lbl = document.createElement('span');
        lbl.className = 'cw-answer ' + (hit ? 'ok' : 'bad');
        if (hit) lbl.textContent = '✓ ' + expected;
        else lbl.innerHTML = '<span class="arr">✗ →</span>' + escHtml(expected);
        wrap.appendChild(lbl);
        inp.classList.toggle('fb-wrong', !hit);
        inp.style.paddingBottom = '2px';
      });
    }

    function maxSelectionsFor(q) {
      if (q.type === 'summary') {
        if (typeof q.maxSelections === 'number' && q.maxSelections > 0) return q.maxSelections;
        return Array.isArray(q.answerKey) ? q.answerKey.length : 0;
      }
      return 1;
    }

    function isAnswered(page) {
      var key = page.key;
      var q = page.question;
      if (q.type === 'complete_words') {
        var blanks = q.blanks || [];
        if (!blanks.length) return false;
        for (var i = 0; i < blanks.length; i++) {
          var need = (blanks[i].missing || '').length;
          var v = answerStore['answers[' + key + '][' + i + ']'];
          if (!v || String(v).length < need) return false;
        }
        return true;
      }
      if (q.type === 'summary') {
        var obj = answerStore['answers[' + key + ']'];
        if (!obj || typeof obj !== 'object') return false;
        var selected = 0;
        Object.keys(obj).forEach(function (k) { if (obj[k]) selected++; });
        var need = maxSelectionsFor(q);
        return need > 0 && selected >= need;
      }
      var v2 = answerStore['answers[' + key + ']'];
      return v2 != null && v2 !== '';
    }

    function buildNavBar() {
      var html = '';
      var qNum = questionStart;
      pages.forEach(function (pg, i) {
        var cls = 'nav-btn';
        if (isAnswered(pg)) cls += ' answered';
        if (i === current)  cls += ' current';
        if (flagStore[pg.key]) cls += ' flagged';
        html += '<button type="button" class="' + cls + '" data-idx="' + i + '" title="Question ' + qNum + '">' + qNum + '</button>';
        qNum += (pg.blanksCount || 1);
      });
      navBar.innerHTML = html;
      Array.prototype.forEach.call(navBar.querySelectorAll('.nav-btn'), function (btn) {
        btn.addEventListener('click', function () {
          var idx = parseInt(btn.dataset.idx, 10);
          if (isNaN(idx) || idx === current) return;
          captureAnswers();
          goTo(idx);
        });
      });
      syncBottomBarHeight();
    }

    function refreshNav() {
      if (!navBar) return;
      var btns = navBar.querySelectorAll('.nav-btn');
      btns.forEach(function (b, i) {
        var pg = pages[i];
        b.classList.toggle('answered', isAnswered(pg));
        b.classList.toggle('current', i === current);
        b.classList.toggle('flagged', !!flagStore[pg.key]);
      });
    }

    function updateNavControls() {
      prevBtn.disabled = current === 0;
      var isLastPage = (current === total - 1);

      if (isLastPage) {
        if (hasNextModule) {
          nextBtn.disabled = false;
          nextBtn.textContent = 'Next Module ▶';
          if (submitBtn && !isPractice) submitBtn.style.display = 'none';
        } else {
          nextBtn.disabled = true;
          nextBtn.textContent = 'Next ▶';
          if (submitBtn && !isPractice) submitBtn.style.display = '';
        }
      } else {
        nextBtn.disabled = false;
        nextBtn.textContent = 'Next ▶';
        if (submitBtn && !isPractice) submitBtn.style.display = 'none';
      }
    }

    function render() {
      if (total === 0) {
        questionsPane.innerHTML = '<p style="padding:40px;color:#b30000">This module has no questions.</p>';
        return;
      }
      var page = pages[current];
      var examMain = document.querySelector('.exam-main');

      if (page.question.type === 'complete_words') {
        if (examMain) examMain.classList.add('cw-full');
        passagePane.innerHTML = '';
      } else {
        if (examMain) examMain.classList.remove('cw-full');
        renderPassage(page.passage);
      }

      renderQuestion(page);
      pageInfo.textContent = (current + 1) + ' / ' + total;

      var qOffset = 0;
      for (var i = 0; i < current; i++) qOffset += (pages[i].blanksCount || 1);
      var qNum = questionStart + qOffset;
      if (navInfo) navInfo.textContent = 'Question ' + qNum + ' of ' + questionCount;

      restoreAnswersFor(page);
      refreshNav();
      updateNavControls();
      startTimerFor(page.key);
      syncBottomBarHeight();
    }

    function goTo(idx) {
      if (idx < 0 || idx >= total) return;
      stopTimer();
      current = idx;
      persistPageIndex();
      render();
    }

    function captureAnswers() {
      var inputs = form.querySelectorAll('input[name^="answers["]');
      inputs.forEach(function (el) {
        var name = el.name;
        if (el.type === 'checkbox') {
          if (!answerStore[name]) answerStore[name] = {};
          if (el.checked) answerStore[name][el.value] = true;
          else delete answerStore[name][el.value];
        } else if (el.type === 'radio') {
          if (el.checked) answerStore[name] = el.value;
        } else {
          answerStore[name] = el.value;
        }
      });
      persistAnswers();
    }

    function restoreAnswersFor(page) {
      var inputs = questionsPane.querySelectorAll('input');
      inputs.forEach(function (el) {
        var name = el.name;
        if (el.type === 'checkbox') {
          if (answerStore[name] && answerStore[name][el.value]) el.checked = true;
        } else if (el.type === 'radio') {
          if (answerStore[name] === el.value) el.checked = true;
        } else {
          if (answerStore[name] != null) el.value = answerStore[name];
        }
      });
    }

    form.addEventListener('change', function () { captureAnswers(); refreshNav(); });
    form.addEventListener('input', function (e) {
      if (e.target && e.target.classList && e.target.classList.contains('cw-input')) return;
      captureAnswers();
      refreshNav();
    });

    prevBtn.addEventListener('click', function () {
      if (current > 0) { captureAnswers(); goTo(current - 1); }
    });
    nextBtn.addEventListener('click', function () {
      if (current < total - 1) { captureAnswers(); goTo(current + 1); return; }
      if (hasNextModule) { advanceModule(false); }
    });

    if (prevModBtn) {
      prevModBtn.addEventListener('click', function () {
        if (!confirm('Go back to the previous module? The clock for that module resumes.')) return;
        captureAnswers();
        var url = new URL(location.href);
        url.searchParams.set('view', 'module');
        url.searchParams.set('module', String(moduleIndex - 1));
        location.href = url.toString();
      });
    }

    if (timerEl) {
      var s = parseInt(timerEl.dataset.seconds, 10);
      (function tick() {
        if (s <= 0) {
          timerEl.textContent = '00:00:00';
          timerEl.classList.add('warn');
          if (hasNextModule) advanceModule(true);
          else finish('timeout');
          return;
        }
        var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), sec = s % 60;
        timerEl.textContent = String(h).padStart(2,'0') + ':' + String(m).padStart(2,'0') + ':' + String(sec).padStart(2,'0');
        if (s < 300) timerEl.classList.add('warn');
        s--;
        setTimeout(tick, 1000);
      })();
    }

    function serializeAnswersForFD(fd) {
      Object.keys(answerStore).forEach(function (name) {
        var m = name.match(/^answers\[(.+?)\](?:\[(.+?)\])?$/);
        if (!m) return;
        var key = m[1], sub = m[2];
        var v = answerStore[name];
        if (typeof v === 'object') Object.keys(v).forEach(function (k) { fd.append('answers[' + key + '][]', k); });
        else if (sub != null) fd.append('answers[' + key + '][' + sub + ']', v);
        else fd.append('answers[' + key + ']', v);
      });
      Object.keys(timeStore).forEach(function (qk) {
        if (timeStore[qk] > 0) fd.append('times[' + qk + ']', String(timeStore[qk]));
      });
    }

    function flushResponses() {
      if (submitting) return;
      var fd = new FormData();
      fd.append('action', 'ptr_autosave');
      fd.append('_nonce', window.PTR_AJAX.autosaveNonce);
      fd.append('attempt_id', attemptId);
      fd.append('practice_id', practiceId);
      fd.append('module_index', String(moduleIndex));
      serializeAnswersForFD(fd);
      fetch(window.PTR_AJAX.url, { method: 'POST', credentials: 'same-origin', body: fd, keepalive: true });
    }
    setInterval(flushResponses, 20000);
    window.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'hidden') flushResponses();
    });

    function finish(reason) {
      if (!isPractice) return;
      if (submitting) return;
      submitting = true;
      window.removeEventListener('beforeunload', beforeUnloadHandler);
      if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = 'Submitting…'; }
      captureAnswers(); stopTimer();
      var fd = new FormData();
      fd.append('action', 'ptr_submit');
      fd.append('_nonce', form.querySelector('input[name="_nonce"]').value);
      fd.append('attempt_id', attemptId);
      fd.append('practice_id', practiceId);
      serializeAnswersForFD(fd);
      fetch(window.PTR_AJAX.url, { method: 'POST', credentials: 'same-origin', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res && res.success && res.data && res.data.report_url) { clearStorage(); window.location.href = res.data.report_url; }
          else {
            alert((res && res.data && res.data.message) ? res.data.message : 'Submission failed.');
            submitting = false; window.addEventListener('beforeunload', beforeUnloadHandler);
            if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = 'Submit Test'; }
          }
        })
        .catch(function () {
          alert('Network error while submitting.');
          submitting = false; window.addEventListener('beforeunload', beforeUnloadHandler);
          if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = 'Submit Test'; }
        });
    }

    function advanceModule(auto) {
      if (submitting) return;
      submitting = true;
      window.removeEventListener('beforeunload', beforeUnloadHandler);
      if (nextBtn) { nextBtn.disabled = true; nextBtn.textContent = 'Saving…'; }
      captureAnswers(); stopTimer();
      var fd = new FormData();
      fd.append('action', 'ptr_advance_module');
      fd.append('_nonce', window.PTR_AJAX.advanceNonce);
      fd.append('attempt_id', attemptId);
      fd.append('module_index', String(moduleIndex));
      serializeAnswersForFD(fd);
      fetch(window.PTR_AJAX.url, { method: 'POST', credentials: 'same-origin', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res && res.success && res.data) {
            if (res.data.next && res.data.redirect_url) {
              clearStorage();
              window.location.href = res.data.redirect_url;
            } else if (res.data.report_url) {
              clearStorage();
              window.location.href = res.data.report_url;
            } else {
              alert('Unexpected response from server.');
              submitting = false; window.addEventListener('beforeunload', beforeUnloadHandler);
              if (nextBtn) { nextBtn.disabled = false; nextBtn.textContent = 'Next ▶'; }
            }
          } else {
            alert((res && res.data && res.data.message) ? res.data.message : 'Could not save module.');
            submitting = false; window.addEventListener('beforeunload', beforeUnloadHandler);
            if (nextBtn) { nextBtn.disabled = false; nextBtn.textContent = 'Next ▶'; }
          }
        })
        .catch(function () {
          alert('Network error while saving module.');
          submitting = false; window.addEventListener('beforeunload', beforeUnloadHandler);
          if (nextBtn) { nextBtn.disabled = false; nextBtn.textContent = 'Next ▶'; }
        });
    }

    if (submitBtn) {
      submitBtn.addEventListener('click', function () {
        if (isPractice) {
          if (!confirm('Submit your test now? You will not be able to change your answers.')) return;
          finish('manual');
        } else if (isLastModule) {
          if (!confirm('Submit your test now? You will not be able to change your answers.')) return;
          advanceModule(false);
        }
      });
    }

    loadPageIndex();
    buildNavBar();
    render();

    window.PTR_RENDERED = true;
  })();
  </script>

<?php elseif ($view === 'report'):
    $attempt_id = (int)($_GET['attempt'] ?? 0);
    $attempt = ptr_get_attempt($attempt_id);
    if (!$attempt) {
        echo '<p style="padding:40px;font-family:Arial">Invalid attempt. <a href="' . esc_url(get_permalink($practice_id)) . '">Start over</a>.</p>';
        return;
    }
    $typeBreakdown = ptr_get_type_breakdown($attempt_id);
?>
  <div class="report-wrap">
    <div class="report-card">
      <h1 style="margin:0 0 6px;font-size:22px">TOEFL Reading Report</h1>
      <div class="report-score"><?php echo (int)$attempt['scaled']; ?> <small>/ 30</small></div>
      <div class="report-meta">
        Raw score: <strong><?php echo (int)$attempt['raw_correct']; ?> / <?php echo (int)$attempt['raw_total']; ?></strong><br>
        Submitted: <?php echo esc_html($attempt['submitted_at']); ?>
      </div>
      <div style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn" href="<?php echo esc_url(get_permalink($practice_id)); ?>">◀ Back to test home</a>
        <form method="post" action="<?php echo esc_url(add_query_arg('view', 'start', get_permalink($practice_id))); ?>" style="display:inline">
          <?php wp_nonce_field('ptr_start', '_nonce'); ?>
          <input type="hidden" name="ptr_start" value="1">
          <input type="hidden" name="mode" value="exam">
          <button type="submit" class="btn primary">Re-take Test ▶</button>
        </form>
      </div>
    </div>

    <div class="report-card">
      <h3 style="margin:0 0 12px;font-size:17px;color:#003a66">Performance by question type</h3>
      <div class="type-chart">
        <?php foreach ($typeBreakdown as $label => $tb):
          $pct = $tb['total'] > 0 ? round(100 * $tb['correct'] / $tb['total']) : 0;
          $cls = $pct >= 70 ? 'high' : ($pct >= 40 ? 'mid' : 'low');
        ?>
          <div class="type-bar">
            <h4><?php echo esc_html($label); ?></h4>
            <div class="bar-outer"><div class="bar-inner <?php echo $cls; ?>" style="width:<?php echo $pct; ?>%"></div></div>
            <small><?php echo (int)$tb['correct']; ?> / <?php echo (int)$tb['total']; ?> correct (<?php echo $pct; ?>%)</small>
            <div class="time-bar-outer"><div class="time-bar-inner" style="width:<?php echo min(100, round(100 * $tb['time'] / max(1, $attempt['raw_total'] * 60))); ?>%"></div></div>
            <small>Time: <?php echo ptr_format_mmss($tb['time']); ?></small>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="report-card">
      <h3 style="margin:0 0 8px;font-size:17px;color:#003a66">Your answers</h3>
      <p><a class="btn primary" href="<?php echo esc_url(add_query_arg(['view' => 'review', 'attempt' => $attempt_id], get_permalink($practice_id))); ?>">Review all answers</a></p>
    </div>
  </div>

<?php elseif ($view === 'review'):
    $attempt_id = (int)($_GET['attempt'] ?? 0);
    $attempt = ptr_get_attempt($attempt_id);
    if (!$attempt) {
        echo '<p style="padding:40px;font-family:Arial">Invalid attempt. <a href="' . esc_url(get_permalink($practice_id)) . '">Start over</a>.</p>';
        return;
    }
    $reviewForm = json_decode((string)get_field('reading_sections', $practice_id), true);
    $reviewNorm = is_array($reviewForm) ? ptr_normalize_form($reviewForm) : ['modules' => [], 'pages' => [], 'perModule' => [], 'perModuleQuestionStart' => [], 'perModuleQuestionCount' => []];
    $reviewPages = $reviewNorm['pages'];
    $reviewModuleStart = $reviewNorm['perModuleQuestionStart'];
    $reviewModuleCount = $reviewNorm['perModuleQuestionCount'];

    global $wpdb;
    $responses = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}practice_responses WHERE attempt_id = %d", $attempt_id
    ), ARRAY_A);
    $respMap = [];
    foreach ($responses as $r) $respMap[$r['question_key']] = $r;

    // Map each page to its displayed question number.
    $pageNumbers = [];
    $num = 1;
    foreach ($reviewPages as $pg) {
        $pageNumbers[$pg['key']] = $num;
        $num += ($pg['blanksCount'] ?? 1);
    }
?>
  <div class="report-wrap">
    <div class="report-card">
      <h1 style="margin:0 0 6px;font-size:22px">Review answers</h1>
      <div class="report-meta">
        Score: <strong><?php echo (int)$attempt['scaled']; ?> / 30</strong> ·
        Raw: <?php echo (int)$attempt['raw_correct']; ?> / <?php echo (int)$attempt['raw_total']; ?> ·
        Submitted: <?php echo esc_html($attempt['submitted_at']); ?>
      </div>
      <div style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn" href="<?php echo esc_url(get_permalink($practice_id)); ?>">◀ Back to test home</a>
        <form method="post" action="<?php echo esc_url(add_query_arg('view', 'start', get_permalink($practice_id))); ?>" style="display:inline">
          <?php wp_nonce_field('ptr_start', '_nonce'); ?>
          <input type="hidden" name="ptr_start" value="1">
          <input type="hidden" name="mode" value="exam">
          <button type="submit" class="btn primary">Re-take Test ▶</button>
        </form>
      </div>
    </div>

    <div class="review-filters">
      <button type="button" class="filter-btn active" data-filter="all">All</button>
      <button type="button" class="filter-btn" data-filter="correct">Correct</button>
      <button type="button" class="filter-btn" data-filter="incorrect">Incorrect</button>
    </div>

    <?php
    $lastModule = -1;
    foreach ($reviewPages as $idx => $pg):
      $q = $pg['question'];
      $key = $pg['key'];
      $resp = $respMap[$key] ?? null;
      $isCorrect = $resp ? (int)$resp['is_correct'] === 1 : false;
      $points = $resp ? (int)$resp['points_earned'] : 0;
      $maxPoints = (int)($q['points'] ?? 1);
      $points = min($points, $maxPoints);
      $timeSpent = $resp ? (int)$resp['time_spent'] : 0;
      $userAnswer = $resp ? json_decode($resp['answer'], true) : null;
      $qNum = $pageNumbers[$key] ?? ($idx + 1);
      $modIdx = (int)$pg['moduleIndex'];

      if ($modIdx !== $lastModule):
        $lastModule = $modIdx;
        $modTitle = $reviewNorm['modules'][$modIdx]['title'] ?? ('Module ' . ($modIdx + 1));
        echo '<div class="module-divider">' . esc_html($modTitle) . '</div>';
      endif;
    ?>
      <div class="review-item <?php echo $isCorrect ? 'correct' : 'incorrect'; ?>" data-result="<?php echo $isCorrect ? 'correct' : 'incorrect'; ?>">
        <div class="review-head">
          <span class="review-num">Question <?php echo (int)$qNum; ?></span>
          <span class="review-type"><?php echo esc_html($q['questionType'] ?? $q['type']); ?></span>
          <span class="review-time"><?php echo ptr_format_mmss($timeSpent); ?></span>
          <span class="review-badge <?php echo $isCorrect ? 'ok' : 'bad'; ?>"><?php echo $isCorrect ? 'Correct' : 'Incorrect'; ?></span>
          <span class="review-points"><?php echo (int)$points; ?> / <?php echo (int)$maxPoints; ?> pts</span>
        </div>

        <?php if ($q['type'] === 'mcq' || $q['type'] === 'insert_text'): ?>
          <p class="review-prompt"><?php echo esc_html($q['prompt'] ?? ''); ?></p>
          <?php if ($q['type'] === 'insert_text' && !empty($q['sentence'])): ?>
            <div class="insert-sentence" style="margin-bottom:10px"><?php echo esc_html($q['sentence']); ?></div>
          <?php endif; ?>
          <ul class="review-options">
            <?php foreach (($q['options'] ?? []) as $opt):
              $optKey = is_array($opt) ? ptr_review_text($opt['key'] ?? '') : ptr_review_text($opt);
              $optText = is_array($opt) ? ptr_review_text($opt['text'] ?? '') : '';
              $isUserPick = ((string)$userAnswer === (string)$optKey);
              $isCorrectAns = ((string)$optKey === (string)($q['answerKey'] ?? ''));
              $liClass = '';
              if ($isCorrectAns) $liClass .= ' correct-answer';
              if ($isUserPick) $liClass .= ' user-pick';
              if ($isUserPick && !$isCorrectAns) $liClass .= ' wrong-pick';
            ?>
              <li class="<?php echo trim($liClass); ?>">
                <span class="opt-key"><?php echo esc_html($optKey); ?>.</span>
                <span><?php echo esc_html($optText); ?></span>
                <?php if ($isCorrectAns): ?><span class="tick ok">✓ Correct</span><?php endif; ?>
                <?php if ($isUserPick && !$isCorrectAns): ?><span class="tick bad">✗ Your answer</span><?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>

        <?php elseif ($q['type'] === 'summary'): ?>
          <p class="review-prompt"><?php echo esc_html($q['prompt'] ?? ''); ?></p>
          <ul class="review-options">
            <?php foreach (($q['options'] ?? []) as $opt):
              $optKey = is_array($opt) ? ptr_review_text($opt['key'] ?? '') : ptr_review_text($opt);
              $optText = is_array($opt) ? ptr_review_text($opt['text'] ?? '') : '';
              $isUserPick = is_array($userAnswer) && in_array($optKey, array_map('strval', $userAnswer), true);
              $isCorrectAns = is_array($q['answerKey']) && in_array($optKey, array_map('strval', $q['answerKey']), true);
              $liClass = '';
              if ($isCorrectAns) $liClass .= ' correct-answer';
              if ($isUserPick) $liClass .= ' user-pick';
              if ($isUserPick && !$isCorrectAns) $liClass .= ' wrong-pick';
            ?>
              <li class="<?php echo trim($liClass); ?>">
                <span class="opt-key"><?php echo esc_html($optKey); ?>.</span>
                <span><?php echo esc_html($optText); ?></span>
                <?php if ($isCorrectAns): ?><span class="tick ok">✓ Correct</span><?php endif; ?>
                <?php if ($isUserPick && !$isCorrectAns): ?><span class="tick bad">✗ Your answer</span><?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>

        <?php elseif ($q['type'] === 'complete_words'):
          $blankResults = [];
          if (is_array($userAnswer)) {
            foreach ($q['blanks'] as $bi => $blank) {
              $expected = (string)($blank['missing'] ?? '');
              $given = (string)($userAnswer[$bi] ?? '');
              $blankResults[$bi] = [
                'expected' => $expected,
                'given'    => $given,
                'hit'      => ($expected !== '' && strcasecmp(trim($given), $expected) === 0),
              ];
            }
          } else {
            foreach ($q['blanks'] as $bi => $blank) {
              $blankResults[$bi] = ['expected' => (string)($blank['missing'] ?? ''), 'given' => '', 'hit' => false];
            }
          }
          $correctCount = 0;
          foreach ($blankResults as $br) if ($br['hit']) $correctCount++;
        ?>
          <p class="review-prompt" style="font-weight:400;color:#555;font-size:13px;margin-bottom:10px">
            Fill in the missing letters. You scored <?php echo (int)$correctCount; ?> / <?php echo count($q['blanks']); ?> blanks.
          </p>
          <div class="cw-review-para">
            <?php
            $segments = ptr_parse_cw_paragraph((string)($q['paragraph'] ?? ''), $q['blanks'] ?? []);
            foreach ($segments as $seg) {
                if ($seg['type'] === 'text') {
                    echo esc_html($seg['text']);
                } else {
                    $bi = (int)$seg['index'];
                    $blank = $seg['blank'];
                    list($prefix, $missing, $suffix) = ptr_cw_parts($blank);
                    $br = $blankResults[$bi] ?? ['given' => '', 'hit' => false, 'expected' => $missing];

                    echo esc_html($prefix);
                    echo '<span class="blank-pos">';
                    if ($br['given'] !== '') {
                        echo '<span class="' . ($br['hit'] ? 'ok' : 'bad') . '">' . esc_html($br['given']) . '</span>';
                    } else {
                        echo '<span style="color:#999">(' . esc_html($missing) . ')</span>';
                    }
                    echo '</span>';
                    echo esc_html($suffix);
                }
            }
            ?>
          </div>
          <div class="review-answer-block">
            <p><span class="lbl">Correct answers:</span>
              <?php
              $correctDisplays = [];
              foreach ($q['blanks'] as $bi => $blank) {
                  list($prefix, $missing, $suffix) = ptr_cw_parts($blank);
                  $correctDisplays[] = esc_html($prefix)
                      . '<span class="correct-val">' . esc_html($missing) . '</span>'
                      . esc_html($suffix);
              }
              echo implode(' · ', $correctDisplays);
              ?>
            </p>
          </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>

    <div class="report-card" style="text-align:center">
      <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
        <a class="btn" href="<?php echo esc_url(get_permalink($practice_id)); ?>">◀ Back to test home</a>
        <form method="post" action="<?php echo esc_url(add_query_arg('view', 'start', get_permalink($practice_id))); ?>" style="display:inline">
          <?php wp_nonce_field('ptr_start', '_nonce'); ?>
          <input type="hidden" name="ptr_start" value="1">
          <input type="hidden" name="mode" value="exam">
          <button type="submit" class="btn primary">Re-take Test ▶</button>
        </form>
      </div>
    </div>
  </div>

  <script>
  (function(){
    var filterBtns = document.querySelectorAll('.filter-btn');
    var items = document.querySelectorAll('.review-item');
    filterBtns.forEach(function(btn){
      btn.addEventListener('click', function(){
        filterBtns.forEach(function(b){ b.classList.remove('active'); });
        btn.classList.add('active');
        var filter = btn.dataset.filter;
        items.forEach(function(item){
          if (filter === 'all' || item.dataset.result === filter) {
            item.style.display = '';
          } else {
            item.style.display = 'none';
          }
        });
      });
    });
  })();
  </script>

<?php endif; ?>
</body>
</html>
<?php
}
