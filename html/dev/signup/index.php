<?php
declare(strict_types=1);

define('__ROOT__', dirname(__FILE__));
require_once(__ROOT__ . '/../../../php-dev/configuration.php');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
$db->set_charset('utf8mb4');

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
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
    error_log('Signup page DB read error: ' . $e->getMessage());
    // keep arrays empty so page still renders
}

$zones = [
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

$db->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?php echo h($GLOBALS['sitetitle'] ?? ''); ?></title>
    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
    <meta name="description" content="Platform for people to write to and get questions answered by other people.">
    <link rel="stylesheet" href="../css/styles.css">
    <link rel="icon" href="../favicon.ico" type="image/x-icon">
    <script src="../js/jquery-1.10.1.min.js" defer></script>
    <script src="../js/jquery.validate.min.js" defer></script>
    <script src="../js/jquery.blockUI.js" defer></script>
    <script src="../js/custom.js" defer></script>
</head>
<body>
    <span class="aptitle"><a href="../"><?php echo h($GLOBALS['titleslogan'] ?? ''); ?></a></span><br /><br />
    <div class="page">
        <div class="textdiv"><?php echo h($GLOBALS['bodyslogan'] ?? ''); ?></div>

        <div id="signupFormDiv">
            <form id="signup" name="signup" class="signup" method="post" novalidate>
                <div class="textdiv">Why do you want to answer anonymous questions on a regular basis:</div>
                <textarea name="whyAgent" cols="50" rows="8" maxlength="2000">Hey, it's me!</textarea>
                <br />

                <div class="textdiv">Which Continent are you from:</div>
                <div class="textdiv">
                    <ul>
                        <?php foreach ($getContinents as $c):
                            $continent = (string)($c['continent'] ?? '');
                            $id = 'continent-' . preg_replace('/[^a-z0-9_-]+/i', '-', $continent);
                        ?>
                            <li>
                                <div>
                                    <input type="radio" name="agentContinent" value="<?php echo h($continent); ?>" id="<?php echo h($id); ?>" required />
                                    <label for="<?php echo h($id); ?>"><?php echo h($continent); ?></label>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>

                <div class="textdiv">What time is it where you are (Timezone):</div>
                <div class="textdiv">
                    <select name="agenttimezone" class="timezoner" size="1" required>
                        <option value=""><?php echo h('Please choose'); ?></option>
                        <?php
                        foreach ($zones as $zone => $label) {
                            try {
                                $dt = new DateTimeImmutable('now', new DateTimeZone($zone));
                                $time = $dt->format('H:i:s');
                            } catch (Exception $e) {
                                $time = '';
                            }
                            $display = trim($time . ' ' . $label);
                            echo '<option value="' . h($zone) . '">' . h($display) . '</option>';
                        }
                        ?>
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
                                <td width="50px"><center><label for="22-0">22-24</label></center></td>
                            </tr>
                            <tr>
                                <?php
                                $slots = ['0-6','6-10','10-12','12-15','15-18','18-20','20-22','22-24'];
                                foreach ($slots as $slot):
                                ?>
                                    <td>
                                        <center>
                                            <input type="checkbox" name="agenttime[]" value="<?php echo h($slot); ?>" id="<?php echo h($slot); ?>" class="boxchecked" checked="checked" />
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
                        <input type="hidden" name="agenttimeWeekly" id="agenttimeWeekly" value="" />
                    </div>
                </div>

                <div class="textdiv">Category you are good in:</div>
                <div class="textdiv">
                    <ul>
                        <?php foreach ($getCategories as $cat):
                            $category = (string)($cat['category'] ?? '');
                            $id = 'awc-' . preg_replace('/[^a-z0-9_-]+/i', '-', $category);
                        ?>
                            <li>
                                <div>
                                    <input type="radio" name="agentWantedCategories" value="<?php echo h($category); ?>" id="<?php echo h($id); ?>" required />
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
                            $id = 'anc-' . preg_replace('/[^a-z0-9_-]+/i', '-', $category);
                        ?>
                            <li>
                                <div>
                                    <input type="radio" name="agentUnwantedCategories" value="<?php echo h($category); ?>" id="<?php echo h($id); ?>" required />
                                    <label for="<?php echo h($id); ?>"><?php echo h($category); ?></label>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>

                <div class="textdiv">The email to send questions to (Your email):
                    <input name="agentaddress" type="email" id="agentaddress" required />
                </div>

                <div class="textdiv"><input id="submit" type="submit" name="submit" value="Signup" /></div>
            </form>
        </div>

        <div id="signupResult" aria-live="polite"></div>
    </div>

<script src="../js/weekstripe.js" defer></script>
<script type="text/javascript">
document.addEventListener('DOMContentLoaded', function () {
    $('#signup').on('submit', function (e) {
        e.preventDefault();
        $(this).validate();
        $.blockUI({ message: '<br />sending ...<br /><br />' });
        var dataString = $(this).serialize();
        $.ajax({
            cache: false,
            type: 'POST',
            url: 'agentSignupToDatabase.php',
            data: dataString,
            success: function (data) {
                $.unblockUI();
                $('#signupFormDiv').slideUp(1000);
                $('#signupResult').html(data);
            },
            error: function () {
                $.unblockUI();
                $('#signupResult').html('<div class="error">An error occurred. Please try again later.</div>');
            }
        });
    });
});
</script>
</body>
</html>
