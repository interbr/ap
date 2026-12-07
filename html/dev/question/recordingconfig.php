<?php
declare(strict_types=1);
/*
 * Shared configuration for the question recordings.
 * The recordings live outside the webroot so they can never be
 * fetched directly by URL; they are served only through
 * question/getrecording.php after a session check.
 */
define('RECORDINGS_DIR', '/var/www/data_hdfepp.io/recordings');
define('UPLOADS_DIR', '/var/www/data_hdfepp.io/uploads');
/* full-page website screenshots: puppeteer + Chrome for Testing */
define('SHOTTER_DIR', '/var/www/data_hdfepp.io/shotter');
define('NODE_BIN', '/usr/bin/node'); /* absolute: php-fpm's PATH is minimal */
define('FFMPEG_BIN', '/usr/bin/ffmpeg');
define('FFPROBE_BIN', '/usr/bin/ffprobe');
define('WHISPER_BIN', '/var/www/data_hdfepp.io/whisper.cpp/build/bin/whisper-cli');
define('WHISPER_MODEL', '/var/www/data_hdfepp.io/whisper.cpp/models/ggml-small.bin');
/* CLI php binary — the detached background worker is started with it
 * (php-fpm's PATH is minimal, so an absolute path is required) */
define('MEDIA_PHP_BIN', '/usr/bin/php');
define('TESSERACT_BIN', '/usr/bin/tesseract');
define('ABIWORD_BIN', '/usr/bin/abiword');
define('PDFTOPPM_BIN', '/usr/bin/pdftoppm');
define('PDFTOTEXT_BIN', '/usr/bin/pdftotext');
define('PDFINFO_BIN', '/usr/bin/pdfinfo');
define('ARGOS_PY', '/var/www/data_hdfepp.io/argo-venv/bin/python');
define('ARGOS_SCRIPT', '/var/www/data_hdfepp.io/argo-translate.py');
/* argostranslate resolves its model packages over the XDG dirs; they must
 * be writable/readable for www-data */
define('ARGOS_HOME', '/var/www/data_hdfepp.io');
define('ARGOS_DATA_DIR', '/var/www/data_hdfepp.io/argos-data');
define('ARGOS_CACHE_DIR', '/var/www/data_hdfepp.io/argos-cache');
define('ARGOS_CONFIG_DIR', '/var/www/data_hdfepp.io/argos-config');
define('NEXTCLOUD_FILES_URL', 'https://owncloud.nextdomaein.net.emptydomaein.com.fleo.at/apps/files/files');
/* WebDAV credentials for pushing documents to Nextcloud; kept outside the webroot */
define('NEXTCLOUD_CREDENTIALS', '/var/www/data_hdfepp.io/nextcloud-credentials.json');
