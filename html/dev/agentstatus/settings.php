<?php
declare(strict_types=1);

define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('DB connection error: ' . $e->getMessage());
    http_response_code(500);
    echo '<div class="textdiv">Server error. Please try again later.</div>';
    exit;
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function slug(string $s): string {
    return preg_replace('/[^a-z0-9_-]+/i', '-', $s);
}

$timezones = [
    'Pacific/Wake'      => '(GMT-12:00)',
    'Pacific/Apia'      => '(GMT-11:00)',
    'Pacific/Honolulu'  => '(GMT-10:00)',
    'America/Anchorage' => '(GMT-09:00)',
    'America/Los_Angeles'=> '(GMT-08:00)',
    'America/Chihuahua' => '(GMT-07:00)',
    'America/Chicago'   => '(GMT-06:00)',
    'America/Bogota'    => '(GMT-05:00)',
    'America/Caracas'   => '(GMT-04:00)',
    'America/Sao_Paulo' => '(GMT-03:00)',
    'America/Noronha'   => '(GMT-02:00)',
    'Atlantic/Azores'   => '(GMT-01:00)',
    'Europe/London'     => '(GMT)',
    'Europe/Berlin'     => '(GMT+01:00)',
    'Europe/Istanbul'   => '(GMT+02:00)',
    'Europe/Moscow'     => '(GMT+03:00)',
    'Asia/Tbilisi'      => '(GMT+04:00)',
    'Asia/Karachi'      => '(GMT+05:00)',
    'Asia/Novosibirsk'  => '(GMT+06:00)',
    'Asia/Bangkok'      => '(GMT+07:00)',
    'Asia/Hong_Kong'    => '(GMT+08:00)',
    'Asia/Seoul'        => '(GMT+09:00)',
    'Australia/Sydney'  => '(GMT+10:00)',
    'Asia/Magadan'      => '(GMT+11:00)',
];

$emailRaw    = $_GET['email'] ?? '';
$pcodeRaw    = $_GET['pcode'] ?? '';
$settingsRaw = $_GET['settings'] ?? '';

if (!filter_var($emailRaw, FILTER_VALIDATE_EMAIL) ||
    !is_string($pcodeRaw) || strlen($pcodeRaw) !== 32 ||
    $settingsRaw !== '1') {
    http_response_code(400);
    echo '<div class="textdiv">Invalid request. Please recheck the link.</div>';
    $db->close();
    exit;
}

$email = mb_strtolower(trim($emailRaw));
$pcode  = $pcodeRaw;

// fetch agent
try {
    $selectSql = 'SELECT continent, wanted, unwanted, agenttzone, agenttime, agenttimehist FROM agents WHERE email = ? AND pcode = ? LIMIT 1';
    $stmt = $db->prepare($selectSql);
    $stmt->bind_param('ss', $email, $pcode);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    $stmt->close();

    if (!$row) {
        echo '<div class="textdiv">Account not found. Please recheck the link or contact support.</div>';
        $db->close();
        exit;
    }

    $getContinent = (string)($row['continent'] ?? '');
    $getWanted = (string)($row['wanted'] ?? '');
    $getUnwanted = (string)($row['unwanted'] ?? '');
    $getAgenttzone = (string)($row['agenttzone'] ?? '');
    $getAgenttime = (string)($row['agenttime'] ?? '');
    $getAgenttimehist = (string)($row['agenttimehist'] ?? '');
} catch (Throwable $e) {
    error_log('settings fetch error: ' . $e->getMessage());
    echo '<div class="textdiv">An error occurred. Please try again later.</div>';
    $db->close();
    exit;
}

// load categories and continents
$getCategories = [];
$getContinents = [];
try {
    $res = $db->query("SELECT `category` FROM `question_categories` WHERE `status` = '1'");
    $getCategories = $res->fetch_all(MYSQLI_ASSOC) ?: [];
    $res->free();

    $res = $db->query("SELECT `continent` FROM `agents_continents`");
    $getContinents = $res->fetch_all(MYSQLI_ASSOC) ?: [];
    $res->free();
} catch (Throwable $e) {
    // proceed with empty lists
}

$db->close();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title><?php echo h($GLOBALS['sitetitle'] ?? ''); ?></title>
    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
    <link rel="stylesheet" href="../css/styles.css">
    <script src="../js/jquery-1.10.1.min.js" defer></script>
    <script src="../js/jquery.validate.min.js" defer></script>
    <script src="../js/jquery.blockUI.js" defer></script>
    <script src="../js/custom.js" defer></script>
    <script src="../js/weekstripe.js" defer></script>
</head>
<body>
<span class="aptitle"><a href="../"><?php echo h($GLOBALS['titleslogan'] ?? ''); ?></a></span><br /><br />
<div class="page">
    <div class="textdiv"><?php echo h($GLOBALS['bodyslogan'] ?? ''); ?></div>
    <div id="changeFormDiv">
        <form id="change" name="change" class="change" method="post" novalidate>
            <div class="textdiv">Which Continent are you from:</div>
            <div class="textdiv">
                <ul>
                <?php foreach ($getContinents as $c):
                    $continent = (string)($c['continent'] ?? '');
                    $id = 'continent-' . slug($continent);
                ?>
                    <li>
                        <div>
                            <input type="radio" name="agentContinent" value="<?php echo h($continent); ?>" id="<?php echo h($id); ?>" <?php echo $getContinent === $continent ? 'checked' : ''; ?> required />
                            <label for="<?php echo h($id); ?>"><?php echo h($continent); ?></label>
                        </div>
                    </li>
                <?php endforeach; ?>
                </ul>
            </div>

            <div class="textdiv">What time is it where you are (Timezone):</div>
            <div class="textdiv">
                <select name="agenttimezone" class="timezoner" size="1" required>
                    <?php foreach ($timezones as $zone => $label):
                        try {
                            $dt = new DateTimeImmutable('now', new DateTimeZone($zone));
                            $time = $dt->format('H:i:s');
                        } catch (Exception $e) {
                            $time = '';
                        }
                        $display = trim($time . ' ' . $label);
                    ?>
                        <option value="<?php echo h($zone); ?>" <?php echo $getAgenttzone === $zone ? 'selected' : ''; ?>><?php echo h($display); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="textdiv">When do you want to receive questions (in your local time):</div>
            <div class="textdiv">
                <center>
                    <table role="presentation">
                        <tr>
                            <td width="50px"><center><label for="0-6">0-6</label></center></td>
                            <td width="50px"><center><label for="6-10">6-10</label></center></td>
                            <td width="50px"><center><label for="10-12">10-12</label></center></td>
                            <td width="50px"><center><label for="12-15">12-15</label></center></td>
                            <td width="50px"><center><label for="15-18">15-18</label></center></td>
                            <td width="50px"><center><label for="18-20">18-20</label></center></td>
                            <td width="50px"><center><label for="20-22">20-22</label></center></td>
                            <td width="50px"><center><label for="22-24">22-24</label></center></td>
                        </tr>
                        <tr>
                        <?php
                        $slots = ['0-6','6-10','10-12','12-15','15-18','18-20','20-22','22-24'];
                        foreach ($slots as $slot):
                        ?>
                            <td>
                                <center>
                                    <input type="checkbox" name="agenttime[]" value="<?php echo h($slot); ?>" id="<?php echo h($slot); ?>" class="boxchecked" <?php echo (strpos($getAgenttime, $slot) !== false) ? 'checked' : ''; ?> />
                                </center>
                            </td>
                        <?php endforeach; ?>
                        </tr>
                    </table>
                </center>
            </div>

            <div class="textdiv" id="weekStripeWrap">
                <div class="ws-wrap">
                    <div id="weekStripe" class="ws-stripe" aria-label="7-day availability stripe, Monday on the left"></div>
                    <div id="wsOverlayHost" class="ws-ovl-host"></div>
                    <input type="hidden" name="agenttimeWeekly" id="agenttimeWeekly" value="<?php echo h((ltrim($getAgenttime) !== '' && $getAgenttime[0] === '{') ? $getAgenttime : ''); ?>" />
                    <input type="hidden" name="agenttimeHistory" id="agenttimeHistory" value="" />
                </div>
            </div>
            <script type="application/json" id="weekHistorySeed"><?php
                $histSeed = ($getAgenttimehist !== '') ? $getAgenttimehist : '{"history":[],"memory":[]}';
                echo str_replace('</', '<\/', $histSeed);
            ?></script>

            <div class="textdiv">Category you are good in:</div>
            <div class="textdiv">
                <ul>
                <?php foreach ($getCategories as $cat):
                    $category = (string)($cat['category'] ?? '');
                    $id = 'awc-' . slug($category);
                ?>
                    <li>
                        <div>
                            <input type="radio" name="agentWantedCategories" value="<?php echo h($category); ?>" id="<?php echo h($id); ?>" <?php echo $getWanted === $category ? 'checked' : ''; ?> required />
                            <label for="<?php echo h($id); ?>"><?php echo h($category); ?></label>
                        </div>
                    </li>
                <?php endforeach; ?>
                </ul>
            </div>

            <div class="textdiv">Category you don't want to answer:</div>
            <div class="textdiv">
                <ul>
                <?php foreach ($getCategories as $cat):
                    $category = (string)($cat['category'] ?? '');
                    $id = 'anc-' . slug($category);
                ?>
                    <li>
                        <div>
                            <input type="radio" name="agentUnwantedCategories" value="<?php echo h($category); ?>" id="<?php echo h($id); ?>" <?php echo $getUnwanted === $category ? 'checked' : ''; ?> required />
                            <label for="<?php echo h($id); ?>"><?php echo h($category); ?></label>
                        </div>
                    </li>
                <?php endforeach; ?>
                </ul>
            </div>

            <input type="hidden" name="originalmail" value="<?php echo h($email); ?>" />
            <input type="hidden" name="pcode" value="<?php echo h($pcode); ?>" />
            <div class="textdiv">The email to send questions to (Your email): <input name="agentaddress" type="email" id="agentaddress" value="<?php echo h($email); ?>" required /></div>
            <div class="textdiv"><input id="submit" type="submit" name="submit" value="Change" /></div>
        </form>
    </div>
    <div id="changeResult" aria-live="polite"></div>
</div>

<script type="text/javascript">
document.addEventListener('DOMContentLoaded', function () {
    $('#change').on('submit', function (e) {
        e.preventDefault();
        $(this).validate();
        $.blockUI({ message: '<br />sending ...<br /><br />' });
        var dataString = $(this).serialize();
        $.ajax({
            cache: false,
            type: 'POST',
            url: 'agentChangeToDatabase.php',
            data: dataString,
            success: function (data) {
                $.unblockUI();
                $('#changeFormDiv').slideUp(1000);
                $('#changeResult').html(data);
                // "Previous settings" feeds from the saved entries the
                // server built and stored with this very save
                var mSeed = data.match(/<script[^>]*id="weekHistorySeed"[^>]*>([\s\S]*?)<\/script>/);
                if (mSeed && window.weekFeedSaved) window.weekFeedSaved(mSeed[1]);
            },
            error: function () {
                $.unblockUI();
                $('#changeResult').html('<div class="textdiv">An error occurred. Please try again later.</div>');
            }
        });
    });
});
</script>
</body>
</html>
