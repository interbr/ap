<?php
declare(strict_types=1);

define('__ROOT__', dirname(dirname(__FILE__)));
require_once(__ROOT__ . '/../php/configuration.php');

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
    <link rel="stylesheet" href="/css/styles.css">
    <link rel="icon" href="/favicon.ico" type="image/x-icon">
    <script src="/js/jquery-1.10.1.min.js" defer></script>
    <script src="/js/jquery.validate.min.js" defer></script>
    <script src="/js/jquery.blockUI.js" defer></script>
    <script src="/js/custom.js" defer></script>
</head>
<body>
    <span class="aptitle"><a href="/"><?php echo h($GLOBALS['titleslogan'] ?? ''); ?></a></span><br /><br />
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
                        <input type="hidden" name="agenttimeHistory" id="agenttimeHistory" value="" />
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

<script type="text/javascript">
/* ===== 7-day ahead availability stripe ===== */
document.addEventListener('DOMContentLoaded', function () {
    var SLOTS = ['0-6','6-10','10-12','12-15','15-18','18-20','20-22','22-24'];
    var DAYS  = ['mon','tue','wed','thu','fri','sat','sun'];
    var DAYLABEL = { mon:'Mo', tue:'Tu', wed:'We', thu:'Th', fri:'Fr', sat:'Sa', sun:'Su' };

    var stripe = document.getElementById('weekStripe');
    var host   = document.getElementById('wsOverlayHost');
    var jsonIn = document.getElementById('agenttimeWeekly');
    var tzSelect = document.querySelector('select[name="agenttimezone"]');

    // state[day][slot] = boolean; initialised from the traditional checkboxes
    // (everyday-same). loadFromAgenttime() can also read a stored weekly JSON
    // or a legacy slot list — ready for the agent settings page.
    var state = {};
    function loadFromAgenttime(text) {
        DAYS.forEach(function (d) {
            state[d] = {};
            SLOTS.forEach(function (s) { state[d][s] = false; });
        });
        if (!text) return false;
        text = String(text).trim();
        if (text.charAt(0) === '{') {
            try {
                var obj = JSON.parse(text);
                if (obj && obj.weekly === 1 && obj.days) {
                    DAYS.forEach(function (d) {
                        (obj.days[d] || []).forEach(function (s) {
                            if (SLOTS.indexOf(s) !== -1) state[d][s] = true;
                        });
                    });
                    return true;
                }
            } catch (e) { /* fall through to legacy */ }
        }
        if (text === 'never') return true;
        text.split(',').forEach(function (s) {
            if (SLOTS.indexOf(s) !== -1) DAYS.forEach(function (d) { state[d][s] = true; });
        });
        return true;
    }

    function slotBoxes() { return document.querySelectorAll('input[name="agenttime[]"]'); }

    // initial: mirror the traditional checkboxes (checked -> every day on)
    (function init() {
        loadFromAgenttime(''); // all off
        slotBoxes().forEach(function (cb) {
            if (cb.checked) DAYS.forEach(function (d) { state[d][cb.value] = true; });
        });
    })();

    // ---- rendering ----------------------------------------------------
    function cellEl(day, slot) {
        var div = document.createElement('div');
        div.className = 'ws-cell ws-s' + SLOTS.indexOf(slot);
        div.dataset.day = day;
        div.dataset.slot = slot;
        div.textContent = slot;
        if (state[day][slot]) div.classList.add('on');
        return div;
    }

    (function buildStripe() {
        var gut = document.createElement('div');
        gut.className = 'ws-gutter';
        var gh = document.createElement('div');      // spacer: aligns legend with day heads
        gh.className = 'ws-cell ws-gutterhead';
        gut.appendChild(gh);
        SLOTS.forEach(function (s) {
            var c = document.createElement('div');
            c.className = 'ws-cell ws-s' + SLOTS.indexOf(s) + ' on';
            c.dataset.slot = s;
            c.style.color = '#333';
            c.style.cursor = 'default';
            c.textContent = s;
            gut.appendChild(c);
        });
        stripe.appendChild(gut);
        DAYS.forEach(function (d) {
            var col = document.createElement('div');
            col.className = 'ws-day';
            col.dataset.day = d;
            var head = document.createElement('div');
            head.className = 'ws-dayhead';
            head.textContent = DAYLABEL[d];
            head.addEventListener('click', function () {
                if (suppressHeadClick) { suppressHeadClick = false; return; }
                openOverlay(d);
            });
            col.appendChild(head);
            SLOTS.forEach(function (s) { col.appendChild(cellEl(d, s)); });
            stripe.appendChild(col);
        });
    })();

    function renderDay(day) {
        stripe.querySelectorAll('.ws-cell[data-day="' + day + '"]').forEach(function (cell) {
            cell.classList.toggle('on', !!state[day][cell.dataset.slot]);
        });
        document.querySelectorAll('#weekMini .ws-mini-cell[data-day="' + day + '"]').forEach(function (cell) {
            cell.classList.toggle('on', !!state[day][cell.dataset.slot]);
        });
    }

    // ---- highlight: day column + shift row (mouseover / touch-hold) -----
    var hlDay = null, hlSlot = null;
    function setHighlight(day, slot) {
        if (hlDay === day && hlSlot === slot) return;
        clearHighlight();
        hlDay = day; hlSlot = slot;
        if (day) {
            var col = stripe.querySelector('.ws-day[data-day="' + day + '"]');
            if (col) col.classList.add('ws-col-hl');
        }
        if (slot) {
            stripe.querySelectorAll('.ws-cell[data-slot="' + slot + '"]').forEach(function (el) {
                el.classList.add('ws-row-hl');
            });
        }
    }
    function clearHighlight() {
        stripe.querySelectorAll('.ws-col-hl').forEach(function (el) { el.classList.remove('ws-col-hl'); });
        stripe.querySelectorAll('.ws-row-hl').forEach(function (el) { el.classList.remove('ws-row-hl'); });
        hlDay = null; hlSlot = null;
    }

    // ---- traditional checkbox <-> stripe (tristate) --------------------
    function syncBoxes() {
        slotBoxes().forEach(function (cb) {
            var slot = cb.value;
            if (SLOTS.indexOf(slot) === -1) return;
            var n = DAYS.filter(function (d) { return state[d][slot]; }).length;
            cb.checked = (n === 7);
            cb.indeterminate = (n > 0 && n < 7);   // matte = partially set
            cb.classList.toggle('ws-matte', cb.indeterminate);
        });
    }
    slotBoxes().forEach(function (cb) {
        cb.addEventListener('change', function () {
            var v = cb.checked;
            DAYS.forEach(function (d) { state[d][cb.value] = v; });
            DAYS.forEach(renderDay);
            updateJson();
        });
    });

    // ---- persistence ----------------------------------------------------
    function updateJson() {
        var days = {};
        DAYS.forEach(function (d) {
            days[d] = SLOTS.filter(function (s) { return state[d][s]; });
        });
        jsonIn.value = JSON.stringify({ weekly: 1, days: days });
        scheduleHistory();
    }

    // ---- water-drop FX ---------------------------------------------------
    // A glass drop spawns at the touched cell and spreads through its row
    // and column; every cell that gets painted fires its own droplet, so
    // the drop "runs" through the neighbouring cells as you swipe.
    var fxLayer = null, geom = null;
    var extentRow = null, extentCol = null; // big extent panes (row / column)
    var droplets = [];

    function computeGeom() {
        var fr = stripe.getBoundingClientRect();
        var rows = [], cols = [];
        stripe.querySelector('.ws-day[data-day="mon"]').querySelectorAll('.ws-cell').forEach(function (c) {
            var r = c.getBoundingClientRect();
            rows.push({ top: r.top - fr.top, bottom: r.bottom - fr.top });
        });
        stripe.querySelectorAll('.ws-day').forEach(function (col) {
            var r = col.getBoundingClientRect();
            cols.push({ left: r.left - fr.left, right: r.right - fr.left, day: col.dataset.day });
        });
        geom = { rows: rows, cols: cols, left: fr.left, top: fr.top };
        return geom;
    }
    // debordered mapping: the nearest row/column always receives the paint,
    // so the gesture stays live well outside the stripe
    function slotFromY(y) {
        var best = 0, bd = Infinity;
        geom.rows.forEach(function (r, i) {
            var d = Math.abs(y - (r.top + r.bottom) / 2);
            if (d < bd) { bd = d; best = i; }
        });
        return best;
    }
    function colFromX(x) {
        var best = 0, bd = Infinity;
        geom.cols.forEach(function (c, i) {
            var d = Math.abs(x - (c.left + c.right) / 2);
            if (d < bd) { bd = d; best = i; }
        });
        return best;
    }
    function ensureFx() {
        if (!fxLayer) {
            fxLayer = document.createElement('div');
            fxLayer.className = 'ws-fx';
            stripe.appendChild(fxLayer);
        }
    }
    function spawnShine(colIdx, rowIdx, delay, cls) {
        ensureFx();
        var c = geom.cols[colIdx], r = geom.rows[rowIdx];
        var d = document.createElement('div');
        d.className = 'ws-shine' + (cls ? ' ' + cls : '') + ' wait';
        d.style.left = c.left + 'px';
        d.style.top = r.top + 'px';
        d.style.width = (c.right - c.left) + 'px';
        d.style.height = (r.bottom - r.top) + 'px';
        fxLayer.appendChild(d);
        droplets.push(d);
        if (droplets.length > 40) {              // recycle the oldest on fast waves
            var oldD = droplets.shift();
            if (oldD.parentNode) oldD.parentNode.removeChild(oldD);
        }
        var delayMs = delay || 0;
        setTimeout(function () { d.classList.remove('wait'); d.classList.add('go'); }, delayMs);
        setTimeout(function () {
            var i = droplets.indexOf(d);
            if (i !== -1) droplets.splice(i, 1);
            if (d.parentNode) d.parentNode.removeChild(d);
        }, delayMs + 800);
    }
    function crossWave(colIdx, rowIdx) {
        // the glass shine hits the origin and eccentric rings sweep through
        // the whole row and column — nearest neighbours first, visual only
        for (var ci = 0; ci < DAYS.length; ci++) {
            if (ci === colIdx) continue;
            (function (c, dist) {
                setTimeout(function () {
                    spawnShine(c, rowIdx, 0);
                }, dist * 45);
            })(ci, Math.abs(ci - colIdx));
        }
        for (var ri = 0; ri < SLOTS.length; ri++) {
            if (ri === rowIdx) continue;
            (function (r, dist) {
                setTimeout(function () {
                    spawnShine(colIdx, r, 0);
                }, dist * 45);
            })(ri, Math.abs(ri - rowIdx));
        }
    }
    function setDropGeom(el, c1, c2, r1, r2) {
        var g = geom;
        var l = Math.min(g.cols[c1].left, g.cols[c2].left);
        var r = Math.max(g.cols[c1].right, g.cols[c2].right);
        var t = Math.min(g.rows[r1].top, g.rows[r2].top);
        var b = Math.max(g.rows[r1].bottom, g.rows[r2].bottom);
        el.style.left = l + 'px';
        el.style.top = t + 'px';
        el.style.width = (r - l) + 'px';
        el.style.height = (b - t) + 'px';
    }
    function removeDrops() {
        [extentRow, extentCol].forEach(function (d) {
            if (d && d.parentNode) d.parentNode.removeChild(d);
        });
        extentRow = null; extentCol = null;
        droplets.forEach(function (d) { if (d.parentNode) d.parentNode.removeChild(d); });
        droplets = [];
    }
    function startDrops(colIdx, rowIdx) {
        removeDrops();
        ensureFx();
        computeGeom();
        extentRow = document.createElement('div');
        extentRow.className = 'ws-drop';
        extentCol = document.createElement('div');
        extentCol.className = 'ws-drop';
        fxLayer.appendChild(extentRow);
        fxLayer.appendChild(extentCol);
        setDropGeom(extentRow, colIdx, colIdx, rowIdx, rowIdx);
        setDropGeom(extentCol, colIdx, colIdx, rowIdx, rowIdx);
        void fxLayer.offsetWidth;                // commit start geometry…
        extentRow.classList.add('live');         // …then let them spread
        extentCol.classList.add('live');
    }
    function finishDrops() {
        [extentRow, extentCol].forEach(function (d) { if (d) d.classList.add('fade'); });
        var er = extentRow, ec = extentCol;
        extentRow = null; extentCol = null;
        setTimeout(function () {
            if (er && er.parentNode) er.parentNode.removeChild(er);
            if (ec && ec.parentNode) ec.parentNode.removeChild(ec);
        }, 450);
    }

    // ---- gesture: one cell anchors a cross -------------------------------
    // Press/touch ONE cell: movement up/down alters THIS column (the day of
    // the pressed cell), movement left/right alters THIS row (the shift of
    // the pressed cell). The pressed cell decides on/off. Painting is always
    // confined to the column or the row, so a diagonal drag can never mark
    // a staircase -- it paints a cross through the anchor cell.
    var painting = false, paintVal = false, paintDay = null, paintSlot = null;
    var paintMode = 'cells', suppressHeadClick = false;
    var singleDayGesture = false;
    var lastX = 0, lastY = 0, lastCol = 0, lastRow = 0;
    var hC1 = 0, hC2 = 0, vR1 = 0, vR2 = 0;   // painted extents for the drops
    var armed = false, armCol = -1, armRow = -1;  // persistent anchor: the cell
    // the glass animation fired from; it stays marked until the next press
    function armCell(day, slot, el) {
        armed = true; armCol = DAYS.indexOf(day); armRow = SLOTS.indexOf(slot);
        setArmHighlight(el);
    }
    function setArmHighlight(el) {
        setHighlight(DAYS[armCol], SLOTS[armRow]);
        if (el) {
            document.querySelectorAll('.ws-cell.ws-armed').forEach(function (c) { c.classList.remove('ws-armed'); });
            el.classList.add('ws-armed');
        }
    }
    function disarm() {
        armed = false;
        document.querySelectorAll('.ws-cell.ws-armed').forEach(function (c) { c.classList.remove('ws-armed'); });
    }
    function dayAllOn(ci) {
        var d = DAYS[ci];
        return DAYS.length === SLOTS.filter(function (sl) { return state[d][sl]; }).length;
    }
    function slotAllOn(ri) {
        var sl = SLOTS[ri];
        return DAYS.every(function (d) { return state[d][sl]; });
    }
    function applyDay(ci, v) {
        var d = DAYS[ci];
        SLOTS.forEach(function (sl) { state[d][sl] = v; });
        renderDay(d); syncBoxes(); updateJson();
    }
    function applySlot(ri, v) {
        var sl = SLOTS[ri];
        DAYS.forEach(function (d) { state[d][sl] = v; renderDay(d); });
        syncBoxes(); updateJson();
    }

    function setCell(day, slot) {
        if (state[day][slot] === paintVal) return;
        state[day][slot] = paintVal;
        renderDay(day);
        syncBoxes();
        updateJson();
    }
    function cellAt(x, y) {
        var el = document.elementFromPoint(x, y);
        return el ? el.closest('.ws-cell') : null;
    }
    function bindPaint(container, opts) {
        opts = opts || {};
        container.addEventListener('pointerdown', function (e) {
            suppressHeadClick = false;
            if (!opts.singleDay) {
                var head = e.target.closest('.ws-dayhead');
                if (head && head.parentNode.dataset.day) {
                    var hcol = DAYS.indexOf(head.parentNode.dataset.day);
                    if (hcol !== -1) {
                        painting = true; paintMode = 'head';
                        paintVal = !dayAllOn(hcol);          // whole day on/off
                        lastCol = -1; lastRow = -1;          // applied on first move
                        lastX = e.clientX; lastY = e.clientY;
                        e.preventDefault();
                        return;
                    }
                }
                var leg = e.target.closest('.ws-gutter .ws-cell[data-slot]');
                if (leg) {
                    var lrow = SLOTS.indexOf(leg.dataset.slot);
                    if (lrow !== -1) {
                        painting = true; paintMode = 'legend';
                        paintVal = !slotAllOn(lrow);         // whole shift on/off
                        lastRow = -1; lastCol = -1;          // applied on first move
                        lastX = e.clientX; lastY = e.clientY;
                        e.preventDefault();
                        return;
                    }
                }
            }
            var cell = e.target.closest('.ws-cell');
            if (!cell || !cell.dataset.day) return;
            painting = true; paintMode = 'cells'; singleDayGesture = !!opts.singleDay;
            paintDay = cell.dataset.day;
            paintSlot = cell.dataset.slot;
            paintVal = !state[paintDay][paintSlot];   // pressed cell decides on/off
            lastCol = DAYS.indexOf(paintDay);
            lastRow = SLOTS.indexOf(paintSlot);
            hC1 = hC2 = lastCol;
            vR1 = vR2 = lastRow;
            lastX = e.clientX; lastY = e.clientY;
            setCell(paintDay, paintSlot);
            setHighlight(paintDay, paintSlot);        // touch-hold highlight
            if (opts.fx !== false) {
                startDrops(lastCol, lastRow);
                spawnShine(lastCol, lastRow, 0, 'splash');
                crossWave(lastCol, lastRow);
            }
            armCell(paintDay, paintSlot, cell);       // anchor where the glass fired
            try { container.setPointerCapture(e.pointerId); } catch (err) {}
            e.preventDefault();
        });
        container.addEventListener('pointermove', function (e) {
            if (!painting) {
                var hcell = cellAt(e.clientX, e.clientY);
                if (hcell && hcell.dataset.day) setHighlight(hcell.dataset.day, hcell.dataset.slot);
                else clearHighlight();
                return;
            }
            if (paintMode === 'head') {
                // swipe across the day names: whole days on/off
                if (!geom) computeGeom();
                var hc = colFromX(e.clientX - geom.left);
                if (hc < 0 || hc >= DAYS.length) return;
                if (lastCol === -1) {
                    if (Math.abs(e.clientX - lastX) < 4 && Math.abs(e.clientY - lastY) < 4) return;
                    applyDay(hc, paintVal); lastCol = hc;
                    suppressHeadClick = true;
                    setHighlight(DAYS[hc], null);
                    return;
                }
                if (hc !== lastCol) {
                    applyDay(hc, paintVal); lastCol = hc;
                    suppressHeadClick = true;
                    setHighlight(DAYS[hc], null);
                }
                return;
            }
            if (paintMode === 'legend') {
                // swipe down the shift legend: whole shifts on/off for every day
                if (!geom) computeGeom();
                var hr = slotFromY(e.clientY - geom.top);
                if (hr < 0 || hr >= SLOTS.length) return;
                if (lastRow === -1) {
                    if (Math.abs(e.clientY - lastY) < 4 && Math.abs(e.clientX - lastX) < 4) return;
                    applySlot(hr, paintVal); lastRow = hr;
                    setHighlight(null, SLOTS[hr]);
                    return;
                }
                if (hr !== lastRow) {
                    applySlot(hr, paintVal); lastRow = hr;
                    setHighlight(null, SLOTS[hr]);
                }
                return;
            }
            if (opts.fx === false) {
                // popin overlay: single day, precise vertical painting
                var oc = cellAt(e.clientX, e.clientY);
                if (!oc || oc.dataset.day !== paintDay) return;
                var orow = SLOTS.indexOf(oc.dataset.slot);
                if (orow === lastRow) return;
                for (var o = Math.min(lastRow, orow); o <= Math.max(lastRow, orow); o++) {
                    setCell(paintDay, SLOTS[o]);
                }
                lastRow = orow;
                setHighlight(paintDay, SLOTS[orow]);
                return;
            }
            if (!geom) computeGeom();
            var curCol = colFromX(e.clientX - geom.left);
            var curRow = slotFromY(e.clientY - geom.top);
            var dx = e.clientX - lastX, dy = e.clientY - lastY;
            if (Math.abs(dx) < 2 && Math.abs(dy) < 2) return;   // jitter guard
            lastX = e.clientX; lastY = e.clientY;
            if (Math.abs(dy) >= Math.abs(dx)) {
                // up/down: alter THIS column
                if (curRow === lastRow) return;
                for (var ri = Math.min(lastRow, curRow); ri <= Math.max(lastRow, curRow); ri++) {
                    setCell(paintDay, SLOTS[ri]);
                }
                lastRow = curRow;
                if (curRow < vR1) vR1 = curRow;
                if (curRow > vR2) vR2 = curRow;
                setHighlight(paintDay, SLOTS[curRow]);
                setDropGeom(extentCol, lastCol, lastCol, vR1, vR2);
                setDropGeom(extentRow, lastCol, lastCol, curRow, curRow);
            } else {
                // left/right: alter THIS row
                if (curCol === lastCol) return;
                for (var ci = Math.min(lastCol, curCol); ci <= Math.max(lastCol, curCol); ci++) {
                    setCell(DAYS[ci], paintSlot);
                }
                lastCol = curCol;
                if (curCol < hC1) hC1 = curCol;
                if (curCol > hC2) hC2 = curCol;
                setHighlight(null, paintSlot);
                setDropGeom(extentRow, hC1, hC2, lastRow, lastRow);
                setDropGeom(extentCol, curCol, curCol, lastRow, lastRow);
            }
        });
        ['pointerup', 'pointercancel'].forEach(function (ev) {
            container.addEventListener(ev, function () {
                if (painting) {
                    painting = false;
                    paintMode = 'cells';
                    if (opts.fx !== false) finishDrops();
                }
            });
        });
        container.addEventListener('pointerleave', function () {
            if (!painting) {
                if (armed) setArmHighlight();
                else clearHighlight();
            }
        });
    }
    bindPaint(stripe, { fx: true });

    // ---- one-week mini stripe below the timetable ------------------------
    // The whole week left to right: Monday 0-6 first ... Sunday 22-24 last.
    // Press a cell and swipe through it to set the times.
    var mini = document.createElement('div');
    mini.id = 'weekMini';
    var mlabels = document.createElement('div');
    mlabels.className = 'ws-mini-labels';
    DAYS.forEach(function (d) {
        var lab = document.createElement('div');
        lab.className = 'ws-mini-label';
        lab.textContent = DAYLABEL[d];
        mlabels.appendChild(lab);
    });
    var mrow = document.createElement('div');
    mrow.className = 'ws-mini-row';
    var mcells = [];
    DAYS.forEach(function (d) {
        SLOTS.forEach(function (sl, si) {
            var c = document.createElement('div');
            c.className = 'ws-mini-cell ws-s' + SLOTS.indexOf(sl) + (state[d][sl] ? ' on' : '');
            c.dataset.day = d;
            c.dataset.slot = sl;
            if (si === 0 && d !== 'mon') c.classList.add('ws-mini-daysep');
            mrow.appendChild(c);
            mcells.push(c);
        });
    });
    mini.appendChild(mlabels);
    mini.appendChild(mrow);
    stripe.parentNode.insertBefore(mini, stripe.nextSibling);

    var miniPainting = false, miniVal = false, miniLast = -1, miniRects = null;
    function miniGeom() {
        miniRects = mcells.map(function (c) { return c.getBoundingClientRect(); });
    }
    function miniIndexFromX(x) {
        if (!miniRects) miniGeom();
        var best = 0, bd = Infinity;
        miniRects.forEach(function (r, i) {
            var d = Math.abs(x - (r.left + r.right) / 2);
            if (d < bd) { bd = d; best = i; }
        });
        return best;
    }
    function setMini(day, slot) {
        if (state[day][slot] === miniVal) return;
        state[day][slot] = miniVal;
        renderDay(day); syncBoxes(); updateJson();
    }
    mini.addEventListener('pointerdown', function (e) {
        var c = e.target.closest('.ws-mini-cell');
        if (!c) return;
        miniPainting = true; miniGeom();
        miniVal = !state[c.dataset.day][c.dataset.slot];   // pressed cell decides
        miniLast = miniIndexFromX(e.clientX);
        setMini(c.dataset.day, c.dataset.slot);
        try { mini.setPointerCapture(e.pointerId); } catch (err) {}
        e.preventDefault();
    });
    mini.addEventListener('pointermove', function (e) {
        if (!miniPainting) return;
        var idx = miniIndexFromX(e.clientX);
        if (idx === miniLast) return;
        for (var i = Math.min(miniLast, idx); i <= Math.max(miniLast, idx); i++) {
            setMini(mcells[i].dataset.day, mcells[i].dataset.slot);
        }
        miniLast = idx;
    });
    ['pointerup', 'pointercancel'].forEach(function (ev) {
        mini.addEventListener(ev, function () { miniPainting = false; });
    });

    // ---- history of the previous 5 settings + 3 sticky memory slots ------
    // Client-side only: the list stays stable until the form is saved.
    var histTimer = null;
    var history5 = [], memory3 = [], deletedJSONs = [];
    function syncHistoryInput() {
        var inp = document.getElementById('agenttimeHistory');
        if (inp) {
            inp.value = JSON.stringify({ history: history5, memory: memory3, deleted: deletedJSONs });
        }
    }
    var histHost = document.createElement('div');
    histHost.className = 'textdiv';
    histHost.id = 'weekHistory';
    histHost.innerHTML =
        '<div class="ws-hist-title">Previous settings (latest first)</div>' +
        '<div class="ws-hist-row" id="wsHistRow"></div>' +
        '<div class="ws-hist-title">Memory — marked settings, choosable at any time</div>' +
        '<div class="ws-hist-row" id="wsMemRow"></div>';
    var wrapEl = document.getElementById('weekStripeWrap');
    wrapEl.parentNode.insertBefore(histHost, wrapEl.nextSibling);

    function scheduleHistory() {
        clearTimeout(histTimer);
        histTimer = setTimeout(captureHistory, 1200);   // settle before snapshotting
    }
    function captureHistory() {
        var days = {};
        DAYS.forEach(function (d) { days[d] = SLOTS.filter(function (sl) { return state[d][sl]; }); });
        var json = JSON.stringify({ weekly: 1, days: days });
        for (var i = 0; i < history5.length; i++) {
            if (history5[i].json === json) {            // no duplicates: move to front
                history5.unshift(history5.splice(i, 1)[0]);
                renderHistory();
                return;
            }
        }
        history5.unshift({ json: json });
        if (history5.length > 5) history5.pop();
        renderHistory();
    }
    function histEntryEl(en, isMem) {
        var el = document.createElement('div');
        el.className = 'ws-hist-entry';
        el.title = 'click to apply this setting to the timetable';
        var thumb = document.createElement('div');
        thumb.className = 'ws-hist-thumb';
        try {
            var obj = JSON.parse(en.json);
            DAYS.forEach(function (d) {
                var col = document.createElement('div');
                col.className = 'ws-hist-daycol';
                SLOTS.forEach(function (sl) {
                    var dot = document.createElement('div');
                    dot.className = 'ws-hist-dot' + ((obj.days[d] || []).indexOf(sl) !== -1 ? ' on' : '');
                    col.appendChild(dot);
                });
                thumb.appendChild(col);
            });
        } catch (e) { /* unparseable: empty thumb */ }
        el.appendChild(thumb);
        var apply = document.createElement('button');
        apply.type = 'button';
        apply.className = 'ws-hist-btn';
        apply.textContent = 'set';
        apply.addEventListener('click', function (ev) {
            ev.stopPropagation();
            restoreEntry(en);
        });
        el.appendChild(apply);
        var mem = document.createElement('button');
        mem.type = 'button';
        mem.className = 'ws-hist-btn ws-hist-mem';
        mem.textContent = isMem ? '\u2715' : 'mem';
        mem.title = isMem ? 'remove from memory' : 'memorize this setting';
        mem.addEventListener('click', function (ev) {
            ev.stopPropagation();
            if (isMem) {
                memory3.splice(memory3.indexOf(en), 1);
            } else {
                if (memory3.length >= 3) memory3.shift();   // oldest memory yields
                memory3.push(en);
            }
            renderHistory();
        });
        el.appendChild(mem);
        if (!isMem) {
            var del = document.createElement('button');
            del.type = 'button';
            del.className = 'ws-hist-btn';
            del.textContent = '\u2715';
            del.title = 'delete this entry from the saved history';
            del.addEventListener('click', function (ev) {
                ev.stopPropagation();
                var i = history5.indexOf(en);
                if (i !== -1) history5.splice(i, 1);
                deletedJSONs.push(en.json);
                if (deletedJSONs.length > 20) deletedJSONs.shift();
                renderHistory();
            });
            el.appendChild(del);
        }
        el.addEventListener('click', function () { restoreEntry(en); });
        return el;
    }
    function restoreEntry(en) {
        try {
            var obj = JSON.parse(en.json);
            if (!obj || !obj.days) return;
            DAYS.forEach(function (d) {
                SLOTS.forEach(function (sl) {
                    state[d][sl] = (obj.days[d] || []).indexOf(sl) !== -1;
                });
                renderDay(d);
            });
            syncBoxes();
            updateJson();
        } catch (e) { /* ignore */ }
    }
    function renderHistory() {
        var hr = document.getElementById('wsHistRow');
        var mr = document.getElementById('wsMemRow');
        hr.innerHTML = '';
        mr.innerHTML = '';
        if (!history5.length) {
            var ph = document.createElement('div');
            ph.className = 'ws-hist-empty';
            ph.textContent = 'none yet';
            hr.appendChild(ph);
        }
        history5.forEach(function (en) { hr.appendChild(histEntryEl(en, false)); });
        if (!memory3.length) {
            var ph2 = document.createElement('div');
            ph2.className = 'ws-hist-empty';
            ph2.textContent = 'empty — mark a previous setting to keep it here';
            mr.appendChild(ph2);
        }
        memory3.forEach(function (en) { mr.appendChild(histEntryEl(en, true)); });
        syncHistoryInput();
    }
    // seed: the server may inject a stored dataset (signup re-visit or the
    // agentstatus area later) so the browser can offer the saved entries
    (function seedHistory() {
        try {
            var seedEl = document.getElementById('weekHistorySeed');
            if (!seedEl) return;
            var seed = JSON.parse(seedEl.textContent || '{}');
            (seed.history || []).slice(0, 5).forEach(function (en) {
                if (en && typeof en.json === 'string') history5.push({ json: en.json });
            });
            (seed.memory || []).slice(0, 3).forEach(function (en) {
                if (en && typeof en.json === 'string') memory3.push({ json: en.json });
            });
        } catch (e) { /* no or invalid seed */ }
    })();
    renderHistory();
    // feed the "Previous settings" row from the saved entries: the server
    // returns the dataset it just built and stored (latest first)
    window.weekFeedSaved = function (seedText) {
        try {
            var seed = JSON.parse(seedText);
            if (!seed || !Array.isArray(seed.history)) return false;
            history5 = seed.history
                .filter(function (en) { return en && typeof en.json === 'string'; })
                .slice(0, 5).map(function (en) { return { json: en.json }; });
            memory3 = (Array.isArray(seed.memory) ? seed.memory : [])
                .filter(function (en) { return en && typeof en.json === 'string'; })
                .slice(-3).map(function (en) { return { json: en.json }; });
            deletedJSONs = [];               // processed server-side
            renderHistory();
            return true;
        } catch (e) { return false; }
    };

    // ---- popin overlay: tap a day head to enlarge that day ---------------
    function openOverlay(day) {
        closeOverlay();
        var back = document.createElement('div');
        back.className = 'ws-ovl-backdrop';
        back.addEventListener('click', closeOverlay);
        var ovl = document.createElement('div');
        ovl.className = 'ws-ovl';
        var col = document.createElement('div');
        col.className = 'ws-day';
        col.dataset.day = day;
        var head = document.createElement('div');
        head.className = 'ws-dayhead';
        head.textContent = { mon:'Monday', tue:'Tuesday', wed:'Wednesday', thu:'Thursday',
                             fri:'Friday', sat:'Saturday', sun:'Sunday' }[day];
        col.appendChild(head);
        SLOTS.forEach(function (s) { col.appendChild(cellEl(day, s)); });
        var close = document.createElement('button');
        close.className = 'ws-ovl-close';
        close.type = 'button';
        close.textContent = '\u2715';
        close.addEventListener('click', closeOverlay);
        ovl.appendChild(close);
        ovl.appendChild(col);
        host.appendChild(back);
        host.appendChild(ovl);
        bindPaint(ovl, { singleDay: true });   // single day, no fx geometry
    }
    function closeOverlay() {
        host.innerHTML = '';
        painting = false;
    }
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeOverlay();
    });

    // ---- super-obvious "now" cell ---------------------------------------
    // Current weekday + shift as per the timezone chosen in the dropdown,
    // updated dynamically on change (and every minute) — before any save.
    function updateNow() {
        stripe.querySelectorAll('.ws-now').forEach(function (el) { el.classList.remove('ws-now'); });
        document.querySelectorAll('#weekMini .ws-now').forEach(function (el) { el.classList.remove('ws-now'); });
        var tz = tzSelect ? tzSelect.value : '';
        if (!tz) return;
        try {
            var parts = new Intl.DateTimeFormat('en-GB',
                { timeZone: tz, weekday: 'short', hour: 'numeric', hour12: false })
                .formatToParts(new Date());
            var wd = '', hour = -1;
            parts.forEach(function (p) {
                if (p.type === 'weekday') wd = p.value;
                if (p.type === 'hour') hour = parseInt(p.value, 10);
            });
            var day = { Mon:'mon', Tue:'tue', Wed:'wed', Thu:'thu', Fri:'fri', Sat:'sat', Sun:'sun' }[wd];
            if (!day || isNaN(hour)) return;
            if (hour === 24) hour = 0;
            var idx = hour >= 22 ? 7 : hour >= 20 ? 6 : hour >= 18 ? 5 : hour >= 15 ? 4
                    : hour >= 12 ? 3 : hour >= 10 ? 2 : hour >= 6 ? 1 : 0;
            var cell = stripe.querySelector('.ws-cell[data-day="' + day + '"][data-slot="' + SLOTS[idx] + '"]');
            if (cell) cell.classList.add('ws-now');
            var leg = stripe.querySelector('.ws-gutter .ws-cell[data-slot="' + SLOTS[idx] + '"]');
            if (leg) leg.classList.add('ws-now');
            var nhead = stripe.querySelector('.ws-day[data-day="' + day + '"] .ws-dayhead');
            if (nhead) nhead.classList.add('ws-now');
            var mnow = document.querySelector('#weekMini .ws-mini-cell[data-day="' + day + '"][data-slot="' + SLOTS[idx] + '"]');
            if (mnow) mnow.classList.add('ws-now');
        } catch (e) { /* unknown timezone: no marker */ }
    }
    if (tzSelect) {
        tzSelect.addEventListener('change', updateNow);
        tzSelect.addEventListener('input', updateNow);
    }
    setInterval(updateNow, 60000);
    updateNow();

    syncBoxes();
    updateJson();
});
</script>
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
                // "Previous settings" feeds from the saved entries the
                // server built and stored with this very save
                var mSeed = data.match(/<script[^>]*id="weekHistorySeed"[^>]*>([\s\S]*?)<\/script>/);
                if (mSeed && window.weekFeedSaved) window.weekFeedSaved(mSeed[1]);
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
