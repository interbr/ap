<?php
declare(strict_types=1);
/*
 * ncshare.php — shared Nextcloud public-share helper for the office
 * endpoints (officeopen.php, officethumb.php).
 *
 * The public share with edit rights IS the stored permission of an office
 * document. When a question is reopened (recalled), the share may have
 * expired or been removed — ncEnsurePublicShare() checks it and, if gone,
 * re-creates it (OCS Shares API, permissions 15 → 3 → 1 fallback, exactly
 * like createoffice.php) and writes the new link back into the sidecar
 * JSON. That is how a recalled document regains its permissions.
 */

function ncExtractShareToken(string $shareUrl): string {
    return preg_replace('~^.*/s/([A-Za-z0-9_-]+).*$~', '$1', $shareUrl) ?? '';
}

function ncShareIsAlive(string $ncBase, string $shareToken): bool {
    if ($shareToken === '') { return false; }
    $ch = curl_init($ncBase . '/s/' . rawurlencode($shareToken));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return $code === 200;
}

/**
 * Makes sure the document has a living public share; returns
 * ['ok', 'shareToken', 'fileName', 'meta'] with the (possibly updated) meta.
 */
function ncEnsurePublicShare(array $meta, string $sidecarFile, string $safeID): array {
    $cred = json_decode((string)@file_get_contents(NEXTCLOUD_CREDENTIALS), true);
    $fileName = (string)($meta['stored'] ?? '');
    $shareToken = ncExtractShareToken((string)($meta['nextcloudUrl'] ?? ''));
    if (!is_array($cred) || empty($cred['base']) || empty($cred['user'])
        || empty($cred['appPassword']) || $fileName === '') {
        return ['ok' => false, 'shareToken' => '', 'fileName' => $fileName, 'meta' => $meta];
    }
    $ncBase = rtrim((string)$cred['base'], '/');
    $ncAuth = $cred['user'] . ':' . $cred['appPassword'];

    $ok = ncShareIsAlive($ncBase, $shareToken);

    if (!$ok) {
        /* the share is gone — recall the permissions by re-creating it */
        $internalPath = '/' . trim((string)$cred['folder'], '/') . '/' . $safeID . '/' . $fileName;
        foreach ([15, 3, 1] as $perm) {
            $ch = curl_init($ncBase . '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_USERPWD => $ncAuth,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => ['OCS-APIRequest: true'],
                CURLOPT_POSTFIELDS => http_build_query([
                    'path' => $internalPath,
                    'shareType' => 3,
                    'permissions' => $perm,
                ]),
            ]);
            $out = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($code >= 200 && $code < 300) {
                $j = json_decode((string)$out, true);
                $d = $j['ocs']['data'] ?? null;
                if (is_array($d) && !empty($d['url'])) {
                    $shareToken = (string)($d['token'] ?? '');
                    $meta['nextcloudUrl'] = (string)$d['url'];
                    $meta['shareToken'] = $shareToken;
                    $meta['sharedAgainAt'] = gmdate('c');
                    @file_put_contents($sidecarFile, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                    @chmod($sidecarFile, 0664);
                    $ok = $shareToken !== '';
                    break;
                }
            }
        }
    }
    return ['ok' => $ok, 'shareToken' => $shareToken, 'fileName' => $fileName, 'meta' => $meta];
}
