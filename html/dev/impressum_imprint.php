<?php
declare(strict_types=1);

define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../php-dev/configuration.php';

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<head>
    <title><?php echo h($GLOBALS['sitetitle'] ?? ''); ?></title>
    <meta charset="UTF-8">
    <meta id="hdfeppVp" name="viewport" content="width=device-width, initial-scale=1">
    <script src="js/viewport.js"></script>
    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
    <meta name="description" content="Platform for people to write to and get questions answered by other people.">
    <link rel="stylesheet" href="css/styles.css">
    <link rel="icon" href="favicon.ico" type="image/x-icon">
    <style>
        .textdiv {
            word-wrap: break-word; white-space: pre-line; overflow-wrap: break-word; text-align: left;
        }
    </style>
</head>
<body>
    <span class="aptitle"><a href="./"><?php echo h($GLOBALS['titleslogan'] ?? ''); ?></a></span><br /><br />
    <div class="page">
        <div class="textdiv"><?php echo h($GLOBALS['bodyslogan'] ?? ''); ?></div>
        <div class="textdiv">Impressum / imprint</div>
        <div class="textdiv">Angaben gemäß § 5 TMG
hdfepp.io – Kunstprojekt zur digitalen Vernetzung
Verantwortlich für die Inhalte dieser Webseite:
Felix Longolius, Brahmsallee 41, 20144 Hamburg, Deutschland
Telefon: +49 (0)40 3577 5757 E-Mail: felix@hdfepp.io</div>
        <div class="textdiv">🔹 Vertretungsberechtigt
Da es sich um ein künstlerisches Projekt handelt, ohne eingetragene Gesellschaftsform, ist der Projektinitiator persönlich verantwortlich. Sollte eine Vereins- oder Gesellschaftsgründung erfolgen, sind die entsprechenden Vertretungsberechtigten hier zu nennen.</div>
        <div class="textdiv">🔹 Umsatzsteuer
Umsatzsteuer-Identifikationsnummer gemäß § 27 a Umsatzsteuergesetz: „nicht umsatzsteuerpflichtig“</div>
        <div class="textdiv">🔹 Verantwortlich für den Inhalt nach § 55 Abs. 2 RStV
Felix Longolius, Brahmsallee 41, 20144 Hamburg, Deutschland</div>
        <div class="textdiv">🔹 Haftungsausschluss (Disclaimer)
Haftung für Inhalte Die Inhalte dieser Seite wurden mit größter Sorgfalt erstellt. Für die Richtigkeit, Vollständigkeit und Aktualität der Inhalte wird jedoch keine Gewähr übernommen. Als Diensteanbieter bin ich gemäß § 7 Abs.1 TMG für eigene Inhalte auf diesen Seiten nach den allgemeinen Gesetzen verantwortlich. Nach §§ 8 bis 10 TMG bin ich jedoch nicht verpflichtet, übermittelte oder gespeicherte fremde Informationen zu überwachen oder nach Umständen zu forschen, die auf eine rechtswidrige Tätigkeit hinweisen. Verpflichtungen zur Entfernung oder Sperrung der Nutzung von Informationen nach den allgemeinen Gesetzen bleiben hiervon unberührt. Eine diesbezügliche Haftung ist jedoch erst ab dem Zeitpunkt der Kenntnis einer konkreten Rechtsverletzung möglich. Bei Bekanntwerden von entsprechenden Rechtsverletzungen werden diese Inhalte umgehend entfernt.

Haftung für Links Diese Webseite enthält Links zu externen Webseiten Dritter, auf deren Inhalte kein Einfluss besteht. Deshalb wird für diese fremden Inhalte auch keine Gewähr übernommen. Für die Inhalte der verlinkten Seiten ist stets der jeweilige Anbieter oder Betreiber der Seiten verantwortlich. Rechtswidrige Inhalte waren zum Zeitpunkt der Verlinkung nicht erkennbar. Eine permanente inhaltliche Kontrolle der verlinkten Seiten ist jedoch ohne konkrete Anhaltspunkte einer Rechtsverletzung nicht zumutbar. Bei Bekanntwerden von Rechtsverletzungen werden derartige Links umgehend entfernt.</div>
        <div class="textdiv">🔹 Urheberrecht
Die durch den Seitenbetreiber erstellten Inhalte und Werke auf diesen Seiten unterliegen dem deutschen Urheberrecht. Beiträge Dritter sind als solche gekennzeichnet. Die Vervielfältigung, Bearbeitung, Verbreitung und jede Art der Verwertung außerhalb der Grenzen des Urheberrechts bedürfen der schriftlichen Zustimmung des jeweiligen Autors bzw. Erstellers. Downloads und Kopien dieser Seite sind nur für den privaten, nicht kommerziellen Gebrauch gestattet.</div>
        <div class="textdiv">🔹 Datenschutz
Die Nutzung dieser Webseite ist in der Regel ohne Angabe personenbezogener Daten möglich. Soweit personenbezogene Daten (beispielsweise Name, Anschrift oder E-Mail-Adressen) erhoben werden, erfolgt dies stets auf freiwilliger Basis. Diese Daten werden ohne ausdrückliche Zustimmung nicht an Dritte weitergegeben. Es wird darauf hingewiesen, dass die Datenübertragung im Internet (z. B. bei der Kommunikation per E-Mail) Sicherheitslücken aufweisen kann. Ein lückenloser Schutz der Daten vor dem Zugriff durch Dritte ist nicht möglich.</div>
        <div class="textdiv"><a href="./">Start</a> | <a href="mailto:<?php echo h($GLOBALS['siteemail'] ?? ''); ?>">Contact</a> | <a href="datenschutz_privacy.php">Datenschutz / privacy</a></div>
    </div>
</body>
</html>
