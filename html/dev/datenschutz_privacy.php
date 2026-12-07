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
        <div class="textdiv">Datenschutz / privacy</div>
        <div class="textdiv">1. Verantwortlicher
Verantwortlich für die Verarbeitung personenbezogener Daten auf dieser Webseite ist:
Felix Longolius, Brahmsallee 41, 20144 Hamburg, Deutschland Telefon: +49 (0)40 3577 5757 E-Mail: felix@hdfepp.io</div>
        <div class="textdiv">2. Allgemeine Hinweise
Der Schutz Ihrer persönlichen Daten ist mir wichtig. Personenbezogene Daten werden vertraulich und entsprechend den gesetzlichen Datenschutzvorschriften sowie dieser Datenschutzerklärung behandelt.</div>
        <div class="textdiv">3. Erhebung und Speicherung personenbezogener Daten
a) Beim Besuch der Webseite
Beim Aufrufen dieser Webseite werden automatisch Informationen durch den Browser übermittelt und temporär in Logfiles gespeichert. Dazu gehören:

IP-Adresse des anfragenden Rechners

Datum und Uhrzeit des Zugriffs

Name und URL der abgerufenen Datei

verwendeter Browser und ggf. Betriebssystem

Diese Daten dienen ausschließlich der Sicherstellung eines störungsfreien Betriebs und der Verbesserung des Angebots.

b) Bei Kontaktaufnahme per E-Mail
Wenn Sie mich per E-Mail kontaktieren, werden die von Ihnen übermittelten Daten (z. B. Name, E-Mail-Adresse, Inhalt der Nachricht) gespeichert, um Ihre Anfrage zu bearbeiten.</div>
        <div class="textdiv">4. Zweck der Verarbeitung
Die Daten werden verarbeitet, um:

die Nutzung der Webseite zu ermöglichen

Kommunikation im Rahmen des Kunstprojekts zu gewährleisten

technische Sicherheit und Systemstabilität zu sichern

ggf. rechtliche Verpflichtungen zu erfüllen</div>
        <div class="textdiv">5. Rechtsgrundlagen
Die Verarbeitung erfolgt auf Grundlage von:

Art. 6 Abs. 1 lit. a DSGVO (Einwilligung)

Art. 6 Abs. 1 lit. b DSGVO (Vertragserfüllung)

Art. 6 Abs. 1 lit. f DSGVO (berechtigtes Interesse, z. B. Sicherheit und Projektorganisation)</div>
        <div class="textdiv">6. Weitergabe von Daten
Eine Weitergabe an Dritte erfolgt nur:

wenn Sie ausdrücklich eingewilligt haben

wenn dies zur Durchführung des Projekts erforderlich ist

wenn eine gesetzliche Verpflichtung besteht
</div>
        <div class="textdiv">7. Speicherdauer
Personenbezogene Daten werden nur so lange gespeichert, wie es für die genannten Zwecke erforderlich ist oder gesetzliche Aufbewahrungspflichten bestehen.</div>
<div class="textdiv">8. Ihre Rechte
Sie haben jederzeit das Recht auf:

Auskunft über die gespeicherten Daten (Art. 15 DSGVO)

Berichtigung unrichtiger Daten (Art. 16 DSGVO)

Löschung Ihrer Daten (Art. 17 DSGVO)

Einschränkung der Verarbeitung (Art. 18 DSGVO)

Widerspruch gegen die Verarbeitung (Art. 21 DSGVO)

Datenübertragbarkeit (Art. 20 DSGVO)

Zur Wahrnehmung dieser Rechte genügt eine formlose Mitteilung an felix@hdfepp.io.</div>
<div class="textdiv">9. Sicherheit
Es werden technische und organisatorische Maßnahmen getroffen, um Ihre Daten gegen Verlust, Missbrauch und unbefugten Zugriff zu schützen. Die Kommunikation per E-Mail kann jedoch Sicherheitslücken aufweisen.</div>
<div class="textdiv">10. Änderungen dieser Datenschutzerklärung
Diese Datenschutzerklärung wird regelmäßig überprüft und bei Bedarf angepasst, um den rechtlichen Anforderungen und den Entwicklungen des Projekts gerecht zu werden.</div>
        <div class="textdiv"><a href="./">Start</a> | <a href="mailto:<?php echo h($GLOBALS['siteemail'] ?? ''); ?>">Contact</a> | <a href="impressum_imprint.php">Impressum / imprint</a></div>
    </div>
</body>
</html>
