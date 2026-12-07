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
        $pad = 0.1; /* a little of every pause stays in, so cuts do not sound abrupt */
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
        if ($mediaDuration > $pos + 0.05) { $keep[] = [$pos, $mediaDuration]; }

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
