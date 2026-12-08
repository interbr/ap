<?php
declare(strict_types=1);
/*
 * medialib.php — the shared speech-media pipeline, used by
 *   saverecording.php  (recordings, processed synchronously) and
 *   uploadmediabg.php  (uploaded audio/video, processed in the background):
 *
 *   mediaConvWav        16 kHz mono wav — the whisper working copy
 *   mediaDetectPauses   speech-pause list (ffmpeg silencedetect)
 *   mediaMakeShortened  the version without speech pauses
 *                         audio: silenceremove cuts the silences directly
 *                         video: keep-list -> trim/concat per kept segment
 *                                (re-stamped from zero, so picture and sound
 *                                stay in sync with MediaRecorder's variable
 *                                frame pacing)
 *   mediaTranscribe     one whisper.cpp pass: original language + English
 *                        translation, folded into aligned segments
 *                        {from,to,text,textEn} in the wav's own timeline
 */

/** 16 kHz mono wav conversion. */
function mediaConvWav(string $from, string $to): bool
{
    $cmd = [FFMPEG_BIN, '-y', '-i', $from, '-ar', '16000', '-ac', '1', '-vn', $to];
    exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $out, $code);
    return $code === 0 && is_file($to);
}

/** Media longer than this is processed in parts of at most this length:
 * every part is cut and transcribed on its own, the shortened parts are
 * transcoded and glued into one file, the transcripts are merged back
 * onto one continuous timeline. */
const MEDIA_CHUNK_SECONDS = 180.0;

/** The list of speech pauses: every silence longer than 0.4 s below -40 dB.
 * Returns [$pauses, $duration] — pauses as ['start'=>s,'end'=>s]. */
function mediaDetectPauses(string $wavPath): array
{
    $probeCmd = [FFPROBE_BIN, '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $wavPath];
    $duration = (float)trim(shell_exec(implode(' ', array_map('escapeshellarg', $probeCmd)) . ' 2>/dev/null') ?? '');
    $pauses = [];
    $sdCmd = [FFMPEG_BIN, '-i', $wavPath, '-af', 'silencedetect=noise=-40dB:d=0.4', '-f', 'null', '-'];
    exec(implode(' ', array_map('escapeshellarg', $sdCmd)) . ' 2>&1', $sdOut, $sdCode);
    $silStart = null;
    foreach ($sdOut as $line) {
        if (preg_match('/silence_start:\s*([0-9.]+)/', $line, $m)) {
            $silStart = (float)$m[1];
        } elseif (preg_match('/silence_end:\s*([0-9.]+)/', $line, $m) && $silStart !== null) {
            $pauses[] = ['start' => $silStart, 'end' => (float)$m[1]];
            $silStart = null;
        }
    }
    if ($silStart !== null && $duration > 0) { /* pause runs to the end of the file */
        $pauses[] = ['start' => $silStart, 'end' => $duration];
    }
    return [$pauses, $duration > 0 ? $duration : null];
}

/** The audio codec + options for the container the shortened file's
 * extension names (uploads keep their extension; libopus would be
 * rejected by e.g. a wav container). */
function mediaAudioCodecFor(string $ext): array
{
    switch (strtolower($ext)) {
        case 'wav': return ['pcm_s16le', []];
        case 'mp3': return ['libmp3lame', ['-b:a', '128k']];
        case 'm4a': case 'mp4': return ['aac', ['-b:a', '128k']];
        case 'flac': return ['flac', []];
        default: return ['libopus', ['-b:a', '64k']]; /* webm/ogg/oga/opus/weba */
    }
}

/** The video codec + options for the container the shortened file's
 * extension names (webm/mkv take vp8+opus, mp4/mov/avi take h264+aac).
 * Returns a FLAT list of argument pairs for easy array_merge(). */
function mediaVideoCodecFor(string $ext): array
{
    switch (strtolower($ext)) {
        case 'mp4': case 'mov':
            return ['-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-c:a', 'aac', '-b:a', '128k'];
        case 'avi':
            return ['-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-c:a', 'libmp3lame', '-b:a', '128k'];
        default: /* webm, mkv */
            return ['-c:v', 'libvpx', '-b:v', '1.5M', '-crf', '12', '-deadline', 'realtime', '-cpu-used', '5', '-threads', '4',
                    '-c:a', 'libopus', '-b:a', '64k'];
    }
}

/** The keep-list of a pause list: the speech that survives, as
 * [[start, end], …] in seconds. A little of every pause (0.1 s) stays in,
 * so cuts do not sound abrupt. */
function mediaKeepFromPauses(array $pauses, ?float $duration): array
{
    if ($duration === null || $duration <= 0 || count($pauses) === 0) { return []; }
    $pad = 0.1;
    $cuts = [];
    foreach ($pauses as $p) {
        $cs = $p['start'] + $pad;
        $ce = $p['end'] - $pad;
        if ($ce > $cs) { $cuts[] = [$cs, $ce]; }
    }
    $keep = [];
    $pos = 0.0;
    foreach ($cuts as $c) {
        if ($c[0] > $pos + 0.05) { $keep[] = [$pos, $c[0]]; }
        $pos = max($pos, $c[1]);
    }
    if ($duration > $pos + 0.05) { $keep[] = [$pos, $duration]; }
    return $keep;
}

/** Builds $shortenedPath without speech pauses. Returns null on success or
 * a warning string when no shortened version was made (the caller then
 * keeps only the original). The unfinished target file is removed. */
function mediaMakeShortened(string $originalPath, string $shortenedPath, string $kind, array $pauses, ?float $mediaDuration): ?string
{
    $make = false;
    $cmd = [];
    $extOut = strtolower(pathinfo($shortenedPath, PATHINFO_EXTENSION));
    if ($kind === 'audio') {
        $filter = 'silenceremove=start_periods=1:start_threshold=-40dB:start_silence=0.1'
                . ':stop_periods=-1:stop_duration=0.4:stop_threshold=-40dB';
        [$acodec, $aopts] = mediaAudioCodecFor($extOut);
        $cmd = array_merge(
            [FFMPEG_BIN, '-y', '-i', $originalPath, '-af', $filter, '-c:a', $acodec],
            $aopts,
            [$shortenedPath]
        );
        $make = true;
    } elseif ($mediaDuration !== null && $mediaDuration > 0 && count($pauses) > 0) {
        $keep = mediaKeepFromPauses($pauses, $mediaDuration);

        if (count($keep) > 0) {
            /* trim + concat per kept segment: every segment is re-stamped from
             * zero and concatenated. Unlike select/setpts=N/FRAME_RATE this
             * keeps the natural (variable!) frame pacing of MediaRecorder
             * recordings, so picture and sound stay in sync. */
            if (count($keep) > 200) { $keep = array_slice($keep, 0, 200); }
            $filters = [];
            $concatV = '';
            $concatA = '';
            foreach ($keep as $i => $k) {
                $filters[] = sprintf('[0:v]trim=start=%.3f:end=%.3f,setpts=PTS-STARTPTS[v%d]', $k[0], $k[1], $i);
                $filters[] = sprintf('[0:a]atrim=start=%.3f:end=%.3f,asetpts=PTS-STARTPTS[a%d]', $k[0], $k[1], $i);
                $concatV .= sprintf('[v%d]', $i);
                $concatA .= sprintf('[a%d]', $i);
            }
            $filters[] = $concatV . sprintf('concat=n=%d:v=1:a=0[vc]', count($keep));
            $filters[] = $concatA . sprintf('concat=n=%d:v=0:a=1[ac]', count($keep));
            $cmd = array_merge(
                [FFMPEG_BIN, '-y', '-i', $originalPath, '-filter_complex', implode(';', $filters),
                 '-map', '[vc]', '-map', '[ac]', '-fps_mode:v', 'vfr'],
                mediaVideoCodecFor($extOut),
                [$shortenedPath]
            );
            $make = true;
        }
    }

    if (!$make) {
        @unlink($shortenedPath);
        return $kind === 'video' && count($pauses) === 0
            ? 'no speech pauses found; the video was kept in its original fashion'
            : 'no speech pauses found; the original was kept';
    }
    exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $ffmpegOutput, $ffmpegCode);
    if ($ffmpegCode !== 0 || !is_file($shortenedPath) || filesize($shortenedPath) === 0) {
        error_log('medialib: ffmpeg shortened failed (' . $ffmpegCode . '): '
            . implode(' | ', array_slice($ffmpegOutput, -3)));
        if (is_file($shortenedPath)) { unlink($shortenedPath); }
        return 'the shortened version could not be created; the original was kept';
    }
    chmod($shortenedPath, 0664);
    return null;
}

/** One whisper pass over a wav (original language + English translation,
 * the translation with per-token offsets placed under the original
 * segments' windows). Returns [language, segments] — segments in the wav's
 * own timeline, folded into {from,to,text,textEn} — or [null, null]. */
function mediaTranscribe(string $wavPath, string $origPrefix, string $enPrefix, ?string &$warn): array
{
    $cmdT = [WHISPER_BIN, '-m', WHISPER_MODEL, '-f', $wavPath, '-l', 'auto', '-np', '-oj', '-of', $origPrefix];
    exec(implode(' ', array_map('escapeshellarg', $cmdT)) . ' 2>&1', $wOut, $wCode);
    $origJson = $origPrefix . '.json';
    if ($wCode !== 0 || !is_file($origJson)) {
        error_log('medialib: whisper failed (' . $wCode . '): ' . implode(' | ', array_slice($wOut, -3)));
        $warn = 'the whisper transcript could not be created';
        return [null, null];
    }
    $origData = json_decode((string)file_get_contents($origJson), true);
    $language = isset($origData['result']['language']) ? (string)$origData['result']['language'] : null;
    $origSegs = [];
    foreach (($origData['transcription'] ?? []) as $seg) {
        $origSegs[] = [
            'from' => (int)($seg['offsets']['from'] ?? 0),
            'to' => (int)($seg['offsets']['to'] ?? 0),
            'text' => trim((string)($seg['text'] ?? '')),
        ];
    }

    /* English translation; skipped when the recording is English anyway.
     * The full JSON (-ojf) carries a token stream with per-token
     * millisecond offsets, so the English words can be placed under the
     * exact time windows of the original-language segments. */
    $enTexts = null;
    if ($language === 'en') {
        $enTexts = array_map(static fn(array $s): string => $s['text'], $origSegs);
    } else {
        $cmdE = [WHISPER_BIN, '-m', WHISPER_MODEL, '-f', $wavPath, '-l', 'auto', '-tr', '-np', '-ojf', '-of', $enPrefix];
        exec(implode(' ', array_map('escapeshellarg', $cmdE)) . ' 2>&1', $eOut, $eCode);
        $enJson = $enPrefix . '.json';
        if ($eCode === 0 && is_file($enJson)) {
            $enData = json_decode((string)file_get_contents($enJson), true);
            /* Flat, time-ordered token stream without special markers. */
            $enTokens = [];
            foreach (($enData['transcription'] ?? []) as $seg) {
                foreach (($seg['tokens'] ?? []) as $tok) {
                    $tokText = (string)($tok['text'] ?? '');
                    if ($tokText === '' || $tokText[0] === '[') {
                        continue; /* [_BEG_], timestamp and other special tokens */
                    }
                    $enTokens[] = [
                        'from' => (int)($tok['offsets']['from'] ?? 0),
                        'text' => $tokText,
                    ];
                }
            }
            /* Walk the tokens through the original segments' windows. */
            $enTexts = array_fill(0, count($origSegs), '');
            $tokenCount = count($enTokens);
            $ti = 0;
            foreach ($origSegs as $i => $seg) {
                while ($ti < $tokenCount && $enTokens[$ti]['from'] < $seg['to']) {
                    $enTexts[$i] .= $enTokens[$ti]['text'];
                    $ti++;
                }
            }
            while ($ti < $tokenCount) { /* trailing tokens belong to the last portion */
                $enTexts[count($origSegs) - 1] .= $enTokens[$ti]['text'];
                $ti++;
            }
        }
    }

    /* Fold both languages into one aligned list of portions. */
    $segments = [];
    foreach ($origSegs as $i => $seg) {
        $segments[] = [
            'from' => $seg['from'],
            'to' => $seg['to'],
            'text' => $seg['text'],
            'textEn' => ($enTexts !== null && isset($enTexts[$i])) ? trim($enTexts[$i]) : '',
        ];
    }
    return [$language, $segments];
}

/** ---------------------------------------------------------------------
 * Chunked processing of long media (longer than MEDIA_CHUNK_SECONDS).
 *
 * The media is processed in parts of at most 3 minutes:
 *   - every part is cut on its own (keep-list ∩ part) and transcoded,
 *   - the transcoded parts are glued into ONE shortened file,
 *   - every part is transcribed on its own (original language + English),
 *     both timelines are merged back onto one continuous timeline:
 *       original   — the part's start offset in the whole media,
 *       shortened  — the accumulated duration of the shortened parts.
 *
 * Returns ['shortened' => basename|null, 'pauses' => […whole media…],
 *          'language' => ?string, 'segments' => […shortened timeline…],
 *          'segmentsOriginal' => […original timeline…],
 *          'warning' => ?string]. The original file is never touched.
 */
function mediaProcessLong(string $origPath, string $workDir, string $base, string $kind,
                          string $ext, ?callable $progress = null): array
{
    $result = ['shortened' => null, 'pauses' => [], 'language' => null,
               'segments' => [], 'segmentsOriginal' => [], 'warning' => null];
    $warns = [];

    /* the whole-media wav: pause detection + the original-timeline parts */
    $wavPath = $workDir . '/' . $base . '-16k.wav';
    if (!mediaConvWav($origPath, $wavPath)) {
        $result['warning'] = 'the file could not be prepared for processing; the original was kept';
        return $result;
    }
    [$pauses, $duration] = mediaDetectPauses($wavPath);
    if ($duration === null || $duration <= 0) {
        $result['warning'] = 'the duration of the media could not be determined; the original was kept';
        return $result;
    }
    $result['pauses'] = $pauses;

    /* equal parts — every one at most MEDIA_CHUNK_SECONDS long */
    $n = (int)max(1, (int)ceil($duration / MEDIA_CHUNK_SECONDS));
    $chunkLen = $duration / $n;
    $report = static function (int $i, float $frac, string $stage) use ($n, $progress): void {
        if ($progress !== null) {
            $progress(10 + (int)(80.0 * min(1.0, ($i + $frac) / $n)), $stage);
        }
    };

    /* scratch dir: all part files and whisper runs live here and vanish
     * at the end — only the glued shortened file moves to $workDir */
    $tmp = sys_get_temp_dir() . '/hdfepp-media-' . $base;
    if (!is_dir($tmp) && !@mkdir($tmp, 0775, true) && !is_dir($tmp)) {
        $result['warning'] = 'the working directory for the parts could not be created; the original was kept';
        return $result;
    }

    $extOut = strtolower(pathinfo($base . '.' . $ext, PATHINFO_EXTENSION));
    $keep = mediaKeepFromPauses($pauses, $duration);
    $shortParts = [];
    $shortAcc = 0.0;   /* accumulated duration of the shortened parts (s) */
    $language = null;

    for ($i = 0; $i < $n; $i++) {
        $cs = $i * $chunkLen;
        $len = min($duration, ($i + 1) * $chunkLen) - $cs;
        $partNo = $i + 1;

        /* --- the part of the ORIGINAL wav: fast seek inside the big wav --- */
        $partWav = sprintf('%s/part%02d-16k.wav', $tmp, $i);
        $cutCmd = [FFMPEG_BIN, '-y', '-ss', number_format($cs, 3, '.', ''),
                   '-t', number_format($len, 3, '.', ''), '-i', $wavPath,
                   '-ar', '16000', '-ac', '1', '-vn', $partWav];
        exec(implode(' ', array_map('escapeshellarg', $cutCmd)) . ' 2>&1', $o, $code);
        if ($code === 0 && is_file($partWav)) {
            $report($i, 0.15, 'transcribing (original timeline), part ' . $partNo . '/' . $n);
            [$langI, $segsO] = mediaTranscribe(
                $partWav, $tmp . '/part' . $i . '-wh-full-orig', $tmp . '/part' . $i . '-wh-full-en', $wWarn
            );
            if ($wWarn !== null) { $warns[] = 'part ' . $partNo . ': ' . $wWarn; }
            foreach ($segsO as $s) {
                $s['from'] += (int)round($cs * 1000);
                $s['to'] += (int)round($cs * 1000);
                $result['segmentsOriginal'][] = $s;
            }
            if ($language === null && $langI !== null) { $language = $langI; }
        } else {
            $warns[] = 'part ' . $partNo . ' could not be prepared for whisper (original timeline)';
        }

        /* --- the shortened part: the part's keep segments, cut from the
         * original with a fast input seek, re-stamped from zero and
         * concatenated — the same trim/concat per kept segment the
         * single-pass version uses, transcoded with the target codecs --- */
        $keepI = [];
        foreach ($keep as $k) {
            $ks = max($k[0], $cs);
            $ke = min($k[1], $cs + $len);
            if ($ke - $ks > 0.05) { $keepI[] = [$ks - $cs, $ke - $cs]; }
        }
        if (count($keepI) === 0) { continue; } /* this part is pause only */

        $partShort = sprintf('%s/part%02d-short.%s', $tmp, $i, $extOut);
        [$acodec, $aopts] = mediaAudioCodecFor($extOut);
        $filters = [];
        $concatV = '';
        $concatA = '';
        foreach ($keepI as $j => $k) {
            if ($kind === 'video') {
                $filters[] = sprintf('[0:v]trim=start=%.3f:end=%.3f,setpts=PTS-STARTPTS[v%d]', $k[0], $k[1], $j);
                $filters[] = sprintf('[0:a]atrim=start=%.3f:end=%.3f,asetpts=PTS-STARTPTS[a%d]', $k[0], $k[1], $j);
                $concatV .= sprintf('[v%d]', $j);
                $concatA .= sprintf('[a%d]', $j);
            } else {
                $filters[] = sprintf('[0:a]atrim=start=%.3f:end=%.3f,asetpts=PTS-STARTPTS[a%d]', $k[0], $k[1], $j);
                $concatA .= sprintf('[a%d]', $j);
            }
        }
        if ($kind === 'video') {
            $filters[] = $concatV . sprintf('concat=n=%d:v=1:a=0[vc]', count($keepI));
        }
        $filters[] = $concatA . sprintf('concat=n=%d:v=0:a=1[ac]', count($keepI));
        $cmd = array_merge(
            [FFMPEG_BIN, '-y', '-ss', number_format($cs, 3, '.', ''),
             '-t', number_format($len, 3, '.', ''), '-i', $origPath,
             '-filter_complex', implode(';', $filters)],
            $kind === 'video' ? ['-map', '[vc]', '-map', '[ac]', '-fps_mode:v', 'vfr'] : ['-map', '[ac]'],
            $kind === 'video' ? mediaVideoCodecFor($extOut)
                              : array_merge(['-c:a', $acodec], $aopts),
            [$partShort]
        );
        exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $fo, $fcode);
        if ($fcode !== 0 || !is_file($partShort) || filesize($partShort) === 0) {
            error_log('medialib: chunk ' . $i . ' shortened failed (' . $fcode . '): '
                . implode(' | ', array_slice($fo, -3)));
            $warns[] = 'part ' . $partNo . ' could not be cut';
            continue;
        }
        $sd = (float)trim(shell_exec(implode(' ', array_map('escapeshellarg',
                [FFPROBE_BIN, '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $partShort]))
                . ' 2>/dev/null') ?? '');

        /* --- transcribe the shortened part, offset onto the global
         * shortened timeline --- */
        $partShortWav = sprintf('%s/part%02d-short-16k.wav', $tmp, $i);
        if (mediaConvWav($partShort, $partShortWav)) {
            $report($i, 0.5, 'transcribing (shortened timeline), part ' . $partNo . '/' . $n);
            [$langS, $segsS] = mediaTranscribe(
                $partShortWav, $tmp . '/part' . $i . '-wh-orig', $tmp . '/part' . $i . '-wh-en', $wWarn
            );
            if ($wWarn !== null) { $warns[] = 'part ' . $partNo . ' (shortened): ' . $wWarn; }
            foreach ($segsS as $s) {
                $s['from'] += (int)round($shortAcc * 1000);
                $s['to'] += (int)round($shortAcc * 1000);
                $result['segments'][] = $s;
            }
            if ($language === null && $langS !== null) { $language = $langS; }
        } else {
            $warns[] = 'part ' . $partNo . ' could not be prepared for whisper (shortened timeline)';
        }

        $shortParts[] = $partShort;
        $shortAcc += $sd > 0 ? $sd : 0.0;
    }

    /* --- glue the transcoded parts into one file --- */
    if (count($shortParts) === 1) {
        $dest = $workDir . '/' . $base . '-shortened.' . $extOut;
        if (@rename($shortParts[0], $dest)) { $result['shortened'] = basename($dest); }
    } elseif (count($shortParts) > 1) {
        $dest = $workDir . '/' . $base . '-shortened.' . $extOut;
        $listFile = $tmp . '/concat.txt';
        $lines = '';
        foreach ($shortParts as $p) { $lines .= "file '" . $p . "'\n"; }
        file_put_contents($listFile, $lines);
        $ccCmd = [FFMPEG_BIN, '-y', '-f', 'concat', '-safe', '0', '-i', $listFile, '-c', 'copy', $dest];
        exec(implode(' ', array_map('escapeshellarg', $ccCmd)) . ' 2>&1', $co, $ccode);
        if ($ccode === 0 && is_file($dest) && filesize($dest) > 0) {
            $result['shortened'] = basename($dest);
        } else {
            error_log('medialib: concat of ' . count($shortParts) . ' parts failed (' . $ccode . '): '
                . implode(' | ', array_slice($co, -3)));
            $warns[] = 'the shortened parts could not be glued; the original was kept';
        }
    }
    if ($result['shortened'] !== null) { @chmod($workDir . '/' . $result['shortened'], 0664); }

    $result['language'] = $language;
    $result['warning'] = count($warns) ? implode('; ', $warns) : null;

    /* the scratch dir vanishes — parts and whisper runs are done */
    foreach (['part*-16k.wav', 'part*-short.*', 'part*-wh*.json', 'concat.txt'] as $glob) {
        foreach (glob($tmp . '/' . $glob) ?: [] as $f) { @unlink($f); }
    }
    @rmdir($tmp);
    return $result;
}
