<?php
declare(strict_types=1);
/*
 * ocrlang.php — the OCR language helpers shared by processupload.php and
 * reocr.php:
 *
 *   ocrLanguageNames      curated map code -> English name (the dropdown)
 *   ocrInstalledLanguages codes with traineddata (system dir + our own)
 *   ocrEnsureLanguage     downloads tessdata_fast on demand into
 *                         TESSDATA_DIR (tesseract reads it via
 *                         TESSDATA_PREFIX, so "all tesseract languages"
 *                         become available without touching the system)
 *   ocrUseLanguage        points TESSDATA_PREFIX at our dir
 *   ocrDetectLanguage     lightweight deu/eng heuristic over the PDF text;
 *                         returns null when the text does not clearly
 *                         belong to one of the two (the UI then asks)
 */

/* our own traineddata store, outside the webroot, www-data writable */
define('TESSDATA_DIR', '/var/www/data_hdfepp.io/tessdata');
define('TESSDATA_URL', 'https://github.com/tesseract-ocr/tessdata_fast/raw/main');

/** Curated main/relevant languages for the dropdown (tessdata_fast codes).
 * Every entry has BOTH a tessdata_fast recognition model and an installed
 * argos ->en translation pair — recognition and translation combined. */
function ocrLanguageNames(): array
{
    return [
        'deu' => 'German', 'eng' => 'English', 'fra' => 'French', 'spa' => 'Spanish',
        'ita' => 'Italian', 'por' => 'Portuguese', 'nld' => 'Dutch', 'rus' => 'Russian',
        'pol' => 'Polish', 'ukr' => 'Ukrainian', 'tur' => 'Turkish', 'ces' => 'Czech',
        'swe' => 'Swedish', 'dan' => 'Danish', 'nor' => 'Norwegian', 'fin' => 'Finnish',
        'ell' => 'Greek', 'hun' => 'Hungarian', 'ron' => 'Romanian', 'ara' => 'Arabic',
        'heb' => 'Hebrew', 'chi_sim' => 'Chinese (simplified)', 'jpn' => 'Japanese',
        'kor' => 'Korean', 'hin' => 'Hindi',
        /* the second wave: each with an installed, TESTED argos ->en pair
         * (az, bn, eo, ms, sw, tl install but this argostranslate/stanza
         * build cannot load them — "Unsupported language" — so they stay
         * out of the list until the library is upgraded) */
        'bul' => 'Bulgarian', 'est' => 'Estonian', 'slk' => 'Slovak', 'slv' => 'Slovenian',
        'lav' => 'Latvian', 'lit' => 'Lithuanian', 'vie' => 'Vietnamese', 'ind' => 'Indonesian',
        'cat' => 'Catalan', 'eus' => 'Basque', 'fas' => 'Persian', 'gle' => 'Irish',
        'glg' => 'Galician', 'kir' => 'Kyrgyz', 'sqi' => 'Albanian',
        'tha' => 'Thai', 'urd' => 'Urdu', 'chi_tra' => 'Chinese (traditional)',
    ];
}

function ocrSystemTessdataDir(): string
{
    foreach (['/usr/share/tesseract-ocr/5/tessdata', '/usr/share/tesseract-ocr/4.00/tessdata', '/usr/share/tessdata'] as $d) {
        if (is_dir($d)) { return $d; }
    }
    return '';
}

/** The argostranslate code for an OCR language code (chi_sim -> zh,
 * nor -> nb, deu -> de …), or null when there is no translation pair. */
function ocrToArgosCode(string $ocrCode): ?string
{
    $map = [
        'deu' => 'de', 'fra' => 'fr', 'spa' => 'es', 'ita' => 'it', 'por' => 'pt',
        'nld' => 'nl', 'rus' => 'ru', 'pol' => 'pl', 'ukr' => 'uk', 'tur' => 'tr',
        'ces' => 'cs', 'swe' => 'sv', 'dan' => 'da', 'nor' => 'nb', 'fin' => 'fi',
        'ell' => 'el', 'hun' => 'hu', 'ron' => 'ro', 'ara' => 'ar', 'heb' => 'he',
        'chi_sim' => 'zh', 'jpn' => 'ja', 'kor' => 'ko', 'hin' => 'hi', 'eng' => 'en',
        /* the second wave */
        'bul' => 'bg', 'est' => 'et', 'slk' => 'sk', 'slv' => 'sl', 'lav' => 'lv',
        'lit' => 'lt', 'vie' => 'vi', 'ind' => 'id', 'cat' => 'ca', 'eus' => 'eu',
        'fas' => 'fa', 'gle' => 'ga', 'glg' => 'gl', 'kir' => 'ky', 'sqi' => 'sq',
        'tha' => 'th', 'urd' => 'ur', 'chi_tra' => 'zt',
    ];
    return $map[strtolower($ocrCode)] ?? null;
}

/** Runs one argostranslate batch: from-language + lines -> English lines
 * ("" per line when the from->en pair is not installed). */
function argosTranslateBatch(string $fromCode, array $lines): array
{
    if ($lines === [] || !is_file(ARGOS_PY)) { return array_fill(0, count($lines), ''); }
    $batchIn = tempnam(sys_get_temp_dir(), 'argo');
    file_put_contents($batchIn, json_encode(
        ['lines' => array_values($lines), 'from' => $fromCode],
        JSON_UNESCAPED_UNICODE
    ));
    $translated = json_decode((string)shell_exec(
        'HOME=' . escapeshellarg(ARGOS_HOME)
        . ' XDG_DATA_HOME=' . escapeshellarg(ARGOS_DATA_DIR)
        . ' XDG_CACHE_HOME=' . escapeshellarg(ARGOS_CACHE_DIR)
        . ' XDG_CONFIG_HOME=' . escapeshellarg(ARGOS_CONFIG_DIR)
        . ' ' . escapeshellarg(ARGOS_PY) . ' ' . escapeshellarg(ARGOS_SCRIPT)
        . ' < ' . escapeshellarg($batchIn) . ' 2>> /var/www/data_hdfepp.io/argos-error.log'
    ), true);
    unlink($batchIn);
    if (!is_array($translated) || count($translated) !== count($lines)) {
        return array_fill(0, count($lines), '');
    }
    return array_map(static fn($s): string => trim((string)$s), $translated);
}

/** Codes that can be used for OCR right now (system dir + our downloads). */
function ocrInstalledLanguages(): array
{
    $codes = [];
    $sys = ocrSystemTessdataDir();
    foreach ([$sys, TESSDATA_DIR] as $d) {
        if ($d === '' || !is_dir($d)) { continue; }
        foreach (glob($d . '/*.traineddata') ?: [] as $f) {
            $codes[basename($f, '.traineddata')] = true;
        }
    }
    unset($codes['osd']); /* orientation detection, not a language */
    ksort($codes);
    return array_keys($codes);
}

/** Makes sure the language's traineddata is available in TESSDATA_DIR
 * (downloaded from tessdata_fast on first use). Returns true when the
 * language can be used afterwards. */
function ocrEnsureLanguage(string $code): bool
{
    if (!preg_match('/^[a-z]{3}(_[a-z0-9_]+)?$/', $code)) { return false; }
    if (!is_dir(TESSDATA_DIR) && !mkdir(TESSDATA_DIR, 0775, true) && !is_dir(TESSDATA_DIR)) {
        error_log('ocrlang: cannot create ' . TESSDATA_DIR);
        return false;
    }
    @chmod(TESSDATA_DIR, 0775);
    $target = TESSDATA_DIR . '/' . $code . '.traineddata';
    if (is_file($target) && filesize($target) > 100000) { return true; }

    /* the system's own languages are picked up by link/copy — osd (the
     * orientation detector) is always needed beside the language */
    $sys = ocrSystemTessdataDir();
    foreach (array_unique(array_merge([$code], ['osd'])) as $need) {
        $dst = TESSDATA_DIR . '/' . $need . '.traineddata';
        if (is_file($dst) && filesize($dst) > 100000) { continue; }
        if ($sys !== '' && is_file($sys . '/' . $need . '.traineddata')) {
            @copy($sys . '/' . $need . '.traineddata', $dst);
            @chmod($dst, 0664);
            if ($need === $code && is_file($dst) && filesize($dst) > 100000) { return true; }
        }
    }
    if (is_file($target) && filesize($target) > 100000) { return true; }

    /* download on demand (tessdata_fast: small, good quality) */
    $tmp = $target . '.part';
    $cmd = ['curl', '-s', '-L', '--max-time', '120', '-o', $tmp, TESSDATA_URL . '/' . $code . '.traineddata'];
    exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $out, $codeRet);
    if ($codeRet !== 0 || !is_file($tmp) || filesize($tmp) < 100000) {
        @unlink($tmp);
        error_log('ocrlang: download failed for ' . $code . ' (' . $codeRet . ')');
        return false;
    }
    rename($tmp, $target);
    chmod($target, 0664);
    return true;
}

/** Points tesseract at OUR traineddata store (system files were linked in
 * by ocrEnsureLanguage) so downloaded languages are found. The configs
 * (tsv, alto, …) stay where the system keeps them — a symlink makes them
 * visible inside our store (TESSDATA_PREFIX relocates them, too). */
function ocrUseLanguage(): void
{
    if (!is_dir(TESSDATA_DIR)) { return; }
    $sys = ocrSystemTessdataDir();
    if ($sys !== '' && is_dir($sys . '/configs') && !is_dir(TESSDATA_DIR . '/configs')) {
        @symlink($sys . '/configs', TESSDATA_DIR . '/configs');
    }
    putenv('TESSDATA_PREFIX=' . TESSDATA_DIR);
}

/** Lightweight language detection over the document text. The OCR-able
 * base set is deu+eng; anything else cannot be told apart reliably here —
 * the UI asks the user instead of guessing. Returns [code|null, name|null,
 * confident(bool)]. */
function ocrDetectLanguage(array $texts): array
{
    $text = mb_strtolower(preg_replace('/\s+/', ' ', implode(' ', $texts)) ?? '');
    if (mb_strlen($text) < 40) { return [null, null, false]; }
    $deWords = [' der ', ' die ', ' das ', ' und ', ' nicht ', ' ist ', ' mit ', ' für ',
        ' auf ', ' ein ', ' eine ', ' sich ', ' auch ', ' wird ', ' aber ', ' oder ',
        ' haben ', ' kann ', ' muss ', ' von ', ' zu ', ' im ', ' den '];
    $enWords = [' the ', ' and ', ' of ', ' to ', ' in ', ' is ', ' that ', ' for ',
        ' it ', ' with ', ' as ', ' was ', ' on ', ' are ', ' this ', ' be ',
        ' have ', ' from ', ' not ', ' you ', ' are ', ' will ', ' their '];
    $padded = ' ' . $text . ' ';
    $deScore = 0.0;
    $enScore = 0.0;
    foreach ($deWords as $w) { $deScore += substr_count($padded, $w); }
    foreach ($enWords as $w) { $enScore += substr_count($padded, $w); }
    /* German special characters are a strong signal */
    $deScore += 2.0 * preg_match_all('/[äöüß]/u', $text);

    $best = $deScore >= $enScore ? 'de' : 'en';
    $other = $best === 'de' ? 'en' : 'de';
    $bestScore = max($deScore, $enScore);
    $otherScore = min($deScore, $enScore);
    if ($bestScore < 3) { return [null, null, false]; }          /* too little signal */
    if ($otherScore > 0 && $bestScore / $otherScore < 1.5) { return [null, null, false]; }
    $names = ['de' => 'German', 'en' => 'English'];
    /* map to the tesseract codes the OCR uses */
    return [$best === 'de' ? 'deu' : 'eng', $names[$best], true];
}
