<?php
declare(strict_types=1);
/*
 * questionassentin-common.php — shared gathering and rendering of the
 * questionassentin attachment list ("the reader list").
 *
 * Used by questionassentin-reader.php (the recall basis for the question
 * form) and by verifiedquestion.php (the attachment list under the
 * verified question). The complex lives OUTSIDE the webroot in
 * /var/www/data_hdfepp.io/:
 *   uploads/<questionID>/*.json   attachment sidecars (processupload/createoffice)
 *   recordings/<questionID>/*     original + shortened recordings + whisper
 */

if (!defined('QA_DATA_DIR')) {
    define('QA_DATA_DIR', '/var/www/data_hdfepp.io');
}

/* ---------- "question is sent" marker ----------
 * Once the question process has given the question to verify
 * (verific_sent, verify/createactivation.php) or sent it to the agents
 * (sent, sendquestion.php), a marker file lands in the question's upload
 * folder. The upload form and the upload endpoints scan for it: uploads
 * (files, paste, recordings, new office documents) are no longer allowed
 * for a question that left the writing process. */
function qaSentMarkerFile(string $safeID): string {
    return QA_DATA_DIR . '/uploads/' . $safeID . '/questionissentin.txt';
}
function qaUploadBlocked(string $safeID): bool {
    return $safeID !== '' && is_file(qaSentMarkerFile($safeID));
}
function qaWriteSentMarker(string $safeID): void {
    if ($safeID === '') { return; }
    $dir = QA_DATA_DIR . '/uploads/' . $safeID;
    if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
    @file_put_contents(qaSentMarkerFile($safeID), 'question sent ' . gmdate('c') . "\n");
}

/* ---------- media extras ----------
 * Client-side media preferences of the question bearer, stored next to the
 * attachment sidecars and read back by questionassentin-reader.php:
 *   uploads/<questionID>/mediaextras.json  e.g. {"volume":0.8} */
function qaMediaExtrasFile(string $safeID): string {
    return QA_DATA_DIR . '/uploads/' . $safeID . '/mediaextras.json';
}
function qaReadMediaExtras(string $safeID): array {
    if ($safeID === '' || !is_file(qaMediaExtrasFile($safeID))) { return []; }
    $d = json_decode((string)file_get_contents(qaMediaExtrasFile($safeID)), true);
    return is_array($d) ? $d : [];
}
function qaWriteMediaExtras(string $safeID, array $extras): bool {
    if ($safeID === '') { return false; }
    $dir = QA_DATA_DIR . '/uploads/' . $safeID;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) { return false; }
    return @file_put_contents(
        qaMediaExtrasFile($safeID),
        json_encode($extras, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
    ) !== false;
}

/** Fold a whisper-orig (+ whisper-en token stream) pair into the segment
 * shape the transcript area consumes: {language, segments:[{from,to,text,textEn}]}.
 * $origKey/$enKey select the timeline: the plain names are the SHORTENED
 * recording's transcript, whisper-full-* the ORIGINAL recording's own one. */
function qaFoldTranscript(array $g, string $recDir, string $origKey = 'whisper-orig', string $enKey = 'whisper-en'): ?array {
    if (!isset($g[$origKey])) { return null; }
    $origData = json_decode((string)file_get_contents($recDir . '/' . $g[$origKey]), true);
    if (!is_array($origData)) { return null; }
    $origSegs = [];
    foreach (($origData['transcription'] ?? []) as $seg) {
        $origSegs[] = [
            'from' => (int)($seg['offsets']['from'] ?? 0),
            'to' => (int)($seg['offsets']['to'] ?? 0),
            'text' => trim((string)($seg['text'] ?? '')),
        ];
    }
    $enTexts = null;
    if (isset($g[$enKey])) {
        /* whisper-en was written with -ojf: a flat token stream */
        $enData = json_decode((string)file_get_contents($recDir . '/' . $g[$enKey]), true);
        $enTokens = [];
        foreach ((is_array($enData) ? ($enData['transcription'] ?? []) : []) as $seg) {
            foreach (($seg['tokens'] ?? []) as $tok) {
                $tokText = (string)($tok['text'] ?? '');
                if ($tokText === '' || $tokText[0] === '[') { continue; }
                $enTokens[] = [
                    'from' => (int)($tok['offsets']['from'] ?? 0),
                    'text' => $tokText,
                ];
            }
        }
        $enTexts = array_fill(0, count($origSegs), '');
        $ti = 0;
        $tokenCount = count($enTokens);
        foreach ($origSegs as $i => $seg) {
            while ($ti < $tokenCount && $enTokens[$ti]['from'] < $seg['to']) {
                $enTexts[$i] .= $enTokens[$ti]['text'];
                $ti++;
            }
        }
        while ($ti < $tokenCount) {
            $enTexts[max(0, count($origSegs) - 1)] .= $enTokens[$ti]['text'];
            $ti++;
        }
    } elseif (strtolower((string)($origData['result']['language'] ?? '')) === 'en') {
        $enTexts = array_map(static fn(array $s): string => $s['text'], $origSegs);
    }
    $segments = [];
    foreach ($origSegs as $i => $seg) {
        $segments[] = [
            'from' => $seg['from'],
            'to' => $seg['to'],
            'text' => $seg['text'],
            'textEn' => ($enTexts !== null && isset($enTexts[$i])) ? trim($enTexts[$i]) : '',
        ];
    }
    return [
        'language' => $origData['result']['language'] ?? null,
        'segments' => $segments,
    ];
}

/**
 * Gathers the whole complex of a question: attachments (form shape, OCR
 * page overlays with jpgFile stripped) and recordings (versions + folded
 * transcripts). Returns ['items' => [...]].
 */
function qaGatherItems(string $safeID): array {
    $items = [];

    /* ---------- attachments ----------
     * Only the TOP level is scanned: a trash/ subdirectory (moved-to-trash
     * items, attachmentdelete.php) is never part of the assentin format. */
    $attDir = QA_DATA_DIR . '/uploads/' . $safeID;
    if (is_dir($attDir)) {
        $files = glob($attDir . '/*.json') ?: [];
        sort($files);
        foreach ($files as $metaFile) {
            if (basename($metaFile) === 'mediaextras.json') { continue; }
            /* whisper output next to the uploads is a transcript, not a sidecar */
            if (preg_match('/-whisper-(full-)?(orig|en)\.json$/i', basename($metaFile))) { continue; }
            $meta = json_decode((string)file_get_contents($metaFile), true);
            if (!is_array($meta)) { continue; }
            $stored = basename((string)($meta['stored'] ?? ''));
            if ($stored === '' || !is_file($attDir . '/' . $stored)) { continue; }

            /* office/cloud documents: the token is what re-opens them in
             * Collabora and what the live thumbnail polls */
            if (($meta['kind'] ?? '') === 'cloud') {
                $items[] = [
                    'type' => 'attachment',
                    'name' => (string)($meta['name'] ?? $stored),
                    'mime' => (string)($meta['mime'] ?? ''),
                    'kind' => 'cloud',
                    'src' => null,
                    'size' => isset($meta['size']) ? (int)$meta['size'] : null,
                    'officeToken' => (string)($meta['token'] ?? ''),
                    'thumb' => !empty($meta['thumb']) ? 'serveupload.php?p=' . rawurlencode(basename((string)$meta['thumb'])) : null,
                    'superfile' => false,
                    'nextcloud' => $meta['nextcloudUrl'] ?? null,
                ];
                continue;
            }

            $kind = ($meta['kind'] ?? '') === 'pdf' || ($meta['kind'] ?? '') === 'document' ? 'document' : (string)($meta['kind'] ?? 'other');
            /* audio/video: the background worker's shortened version and
             * both whisper timelines ride along, so the frontend can show
             * the player versions and the transcription viewer right from
             * a recalled question. */
            $isMediaKind = $kind === 'audio' || $kind === 'video';
            $items[] = [
                'type' => 'attachment',
                'name' => (string)($meta['name'] ?? $stored),
                'mime' => (string)($meta['ext'] ?? ''),
                'kind' => $kind,
                'src' => 'serveupload.php?p=' . rawurlencode($stored),
                'size' => isset($meta['size']) ? (int)$meta['size'] : null,
                'versions' => $isMediaKind ? [
                    'original' => 'serveupload.php?p=' . rawurlencode($stored),
                    'shortened' => !empty($meta['shortened'])
                        ? 'serveupload.php?p=' . rawurlencode(basename((string)$meta['shortened']))
                        : null,
                ] : null,
                'transcript' => !empty($meta['transcript'])
                    ? ['language' => (string)($meta['language'] ?? '?'), 'segments' => $meta['transcript']]
                    : null,
                'transcriptOriginal' => !empty($meta['transcriptOriginal'])
                    ? ['language' => (string)($meta['language'] ?? '?'), 'segments' => $meta['transcriptOriginal']]
                    : null,
                'mediaBg' => $meta['mediaBg'] ?? null,
                /* the pending notes ride along too — a failed background
                 * processing ("the background media processing failed")
                 * must survive the recall so the Retry button has its text */
                'pending' => isset($meta['pending']) && is_array($meta['pending'])
                    ? array_values(array_map('strval', $meta['pending'])) : [],
                /* {percent, stage, startedAt} while the background worker
                 * runs — the frontend shows the bar on a recalled question
                 * before the first uploadstatus poll arrives */
                'mediaProgress' => isset($meta['mediaProgress']) && is_array($meta['mediaProgress'])
                    ? $meta['mediaProgress'] : null,
                'pages' => !empty($meta['pages'])
                    ? array_map(static function (array $p): array {
                        /* the same relative page URLs the processupload
                         * response delivers (served via serveupload.php) —
                         * the frontend builds "serveupload.php?p=" + url */
                        $token = basename(dirname((string)($p['jpgFile'] ?? '')));
                        $p['urls'] = [];
                        foreach (['jpg', 'ocrJpg'] as $f) {
                            if (!empty($p[$f])) {
                                $p['urls'][$f] = $token !== '' ? 'pages/' . $token . '/' . $p[$f] : $p[$f];
                            }
                        }
                        unset($p['jpgFile']);
                        return $p;
                    }, $meta['pages'])
                    : null,
                'thumb' => !empty($meta['thumb']) ? 'serveupload.php?p=' . rawurlencode(basename((string)$meta['thumb'])) : null,
                'superfile' => !empty($meta['superfile']),
                'nextcloud' => $meta['nextcloudUrl'] ?? ($meta['nextcloud'] ?? null),
                'docLangs' => isset($meta['docLangs']) && is_array($meta['docLangs']) ? array_values($meta['docLangs']) : [],
            ];
        }
    }

    /* ---------- recordings ---------- (top level only — trash/ excluded) */
    $recDir = QA_DATA_DIR . '/recordings/' . $safeID;
    if (is_dir($recDir)) {
        $groups = [];
        foreach (scandir($recDir) ?: [] as $f) {
            if ($f === '.' || $f === '..' || $f === 'trash') { continue; }
            if (is_dir($recDir . '/' . $f)) { continue; }
            if (preg_match('/^(.+)-(original|shortened)\.(webm|wav|mp3|ogg|m4a|flac|opus|weba|mp4|webm|mov|mkv)$/i', $f, $m)) {
                $groups[$m[1]][$m[2]] = $f;
            } elseif (preg_match('/^(.+)-whisper-(orig|en)\.json$/i', $f, $m)) {
                $groups[$m[1]]['whisper-' . strtolower($m[2])] = $f;
            } elseif (preg_match('/^(.+)-whisper-full-(orig|en)\.json$/i', $f, $m)) {
                $groups[$m[1]]['whisper-full-' . strtolower($m[2])] = $f;
            } elseif (preg_match('/^(.+)-poster\.jpg$/i', $f, $m)) {
                $groups[$m[1]]['poster'] = $f;
            }
        }
        ksort($groups);
        foreach ($groups as $token => $g) {
            /* a group without any media (only meta files) is no attachment */
            if (!isset($g['original']) && !isset($g['shortened'])) { continue; }
            $items[] = [
                'type' => 'recording',
                'name' => $token,
                'kind' => preg_match('/-[av]-[0-9a-f]+$/', $token)
                    ? (substr($token, -10, 1) === 'a' ? 'audio' : 'video')
                    : 'audio',
                'src' => isset($g['original']) ? 'getrecording.php?f=' . rawurlencode($g['original']) : null,
                'versions' => [
                    'original' => isset($g['original']) ? 'getrecording.php?f=' . rawurlencode($g['original']) : null,
                    'shortened' => isset($g['shortened']) ? 'getrecording.php?f=' . rawurlencode($g['shortened']) : null,
                ],
                /* the poster frame for the grid cell (video recordings) */
                'thumb' => isset($g['poster']) ? 'getrecording.php?f=' . rawurlencode($g['poster']) : null,
                'transcript' => qaFoldTranscript($g, $recDir),
                /* the original recording's own transcript (original
                 * timeline); null when the recording has no shortened
                 * version (one timeline) or the run has not happened yet */
                'transcriptOriginal' => qaFoldTranscript($g, $recDir, 'whisper-full-orig', 'whisper-full-en'),
            ];
        }
    }
    return ['items' => $items];
}

/** The reader list as HTML (the .qaReader* styles in styles.css). */
function qaRenderItemsHtml(array $items): string {
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $out = '<div class="qaReaderSection"><div class="qaReaderLabel">Attachments and recordings ('
        . count($items) . '):</div>';
    if (!$items) {
        return $out . '<div class="qaReaderEmpty"><i>none yet</i></div></div>';
    }
    $out .= '<ul class="qaReaderList">';
    foreach ($items as $it) {
        $out .= '<li><span class="qaReaderKind">' . $h((string)($it['type'] ?? '?'))
            . '/' . $h((string)($it['kind'] ?? '?')) . '</span> ';
        if (!empty($it['src'])) {
            $out .= '<a href="' . $h((string)$it['src']) . '" target="_blank" rel="noopener">' . $h((string)($it['name'] ?? '?')) . '</a>';
        } elseif (!empty($it['officeToken'])) {
            $out .= $h((string)($it['name'] ?? '?')) . ' <i>(Collabora document)</i>';
        } else {
            $out .= $h((string)($it['name'] ?? '?'));
        }
        if (!empty($it['size'])) { $out .= ' · ' . (int)$it['size'] . ' bytes'; }
        if (!empty($it['versions']['shortened'])) { $out .= ' · <a href="' . $h((string)$it['versions']['shortened']) . '" target="_blank" rel="noopener">shortened</a>'; }
        $t = $it['transcript'] ?? null;
        if (is_array($t) && isset($t['segments'])) {
            $out .= ' · transcript (' . $h((string)($t['language'] ?? '?')) . '): ' . count($t['segments']) . ' segments';
        }
        $out .= '</li>';
    }
    return $out . '</ul></div>';
}
