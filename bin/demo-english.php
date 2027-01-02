<?php

/*
 * Translates the demo data, including all people's language, into English for the screenshots of the English README.
 *   bin/dev.sh demo team running && bin/dev.sh run php bin/demo-english.php
 */
declare(strict_types=1);

$words = [
    'Ablesung der Heizkosten' => 'Reading the heating meters', 'Abnahme der Webseite am 3. Dezember' => 'Website sign-off on 3 December', 'Aktion Ostern' => 'Easter campaign', 'Alte Preisliste' => 'Old price list', 'Anfrage Logo und Speisekarte' => 'Request: logo and menu',
    'Angebote der Woche' => 'Offers of the week', 'Angebot Möller schreiben' => 'Write quote for Möller', 'Angebot Stadtfest' => 'Quote town festival', 'Angebot Webseite' => 'Website quote', 'Anruf Lena Hoffmann' => 'Call with Lena Hoffmann',
    'Ansprechpartner für die neue Webseite' => 'Contact for the new website', 'Bahnkarte verlängern' => 'Renew rail card', 'Belege ablegen' => 'File receipts', 'Besichtigung' => 'Site visit', 'Besprechungsraum' => 'Meeting room',
    'Bestellung Einladungskarten' => 'Order: invitation cards', 'Bestellung Kaffee' => 'Coffee order', 'Bewerbungen sichten' => 'Review applications', 'Bewertungen beantworten' => 'Answer reviews', 'Biotonne' => 'Organic waste', 'Café Hoffmann' => 'Café Hoffmann',
    'Danke für die schnelle Hilfe' => 'Thanks for the quick help', 'Datenschutz prüfen' => 'Check data protection', 'Diese Woche alles zum halben Preis.' => 'Everything at half price this week.', 'Druckerei Lang' => 'Lang Printing', 'Druckerei wechseln, Preise vergleichen' => 'Change printer, compare prices',
    'Druckfreigabe bestätigt' => 'Print approval confirmed', 'Druckfreigabe Flyer' => 'Print approval flyer', 'Einkauf Büro' => 'Office shopping', 'Erstberatung' => 'First consultation', 'Feedback zum Entwurf' => 'Feedback on the draft', 'Flyer korrigieren' => 'Correct flyer', 'Flyer Sommeraktion' => 'Summer campaign flyer',
    'Fotos beschriften' => 'Label photos', 'Fotos für die Referenzseite' => 'Photos for the reference page', 'Termin für das Fotoshooting' => 'Date for the photo shoot', 'Fotoshooting' => 'Photo shoot', 'Fotos vom Projekt Wolf sortieren' => 'Sort photos of the Wolf project', 'Fragen an Clara' => 'Questions for Clara', 'Frage zur Rechnung 2026-118' => 'Question about invoice 2026-118',
    'Geschäftsführer' => 'Managing director', 'Geschenk für Mia' => 'Present for Mia', 'Gewinnspiel' => 'Prize draw', 'Hausverwaltung' => 'Property management', 'Hosting-Anbieter' => 'Hosting provider', 'Ideen für den Teamtag' => 'Ideas for the team day', 'IHK-Kurse' => 'Business courses', 'Ihre Rechnung Dezember' => 'Your December invoice',
    'Ihre Sendung wurde zugestellt' => 'Your parcel has been delivered', 'Ihr Kontoauszug steht im Online-Banking bereit.' => 'Your statement is ready in online banking.', 'Kontoauszug November' => 'November statement', 'Inhaberin' => 'Owner', 'Inventur vorbereiten' => 'Prepare stocktaking', 'Jahresabschluss 2025' => 'Annual accounts 2025', 'Jour fixe Vertrieb' => 'Weekly sales meeting',
    'Kasse testen' => 'Test the till', 'Katalog Seite 1 bis 8' => 'Catalogue pages 1 to 8', 'Konzentriert arbeiten' => 'Focused work', 'Kundengespräch' => 'Client meeting', 'Kundenkartei aufräumen' => 'Tidy up client files', 'Kundentermin Wolf' => 'Client meeting Wolf', 'Kundenumfrage auswerten' => 'Evaluate client survey', 'Kunden' => 'Clients',
    'Ladenplan zeichnen' => 'Draw shop layout', 'Lager zählen' => 'Count stock', 'Leistungsübersicht-2027' => 'Services-2027', 'Lieferanten anrufen' => 'Call suppliers', 'Lieferanten vergleichen' => 'Compare suppliers', 'Lieferschein klären' => 'Clarify delivery note', 'Lieferzeit meist 5 Werktage' => 'Delivery usually takes 5 working days', 'Messe: Hotel buchen' => 'Trade fair: book hotel', 'Messe: Standplatz buchen' => 'Trade fair: book a stand', 'Planung Messe' => 'Trade fair planning', 'Messe 2027' => 'Trade fair 2027',
    'Mietvertrag Halle' => 'Hall lease', 'Möbelhaus Sommer' => 'Sommer Furniture', 'Müllabfuhr' => 'Waste collection', 'Muster mitnehmen' => 'Bring samples', 'Muster verschicken' => 'Send samples', 'Netzwerktreffen' => 'Networking event', 'Newsletter Februar vorbereiten' => 'Prepare February newsletter', 'Online-Kurs Steuern' => 'Online course: taxes', 'Paketdienst' => 'Parcel service', 'Papiertonne' => 'Paper waste',
    'Postfach leeren' => 'Clear the inbox', 'Präsentation Wolf fertig machen' => 'Finish the Wolf presentation', 'Praxis Dr. Berg' => 'Dr Berg’s practice', 'Preisliste Großkunden' => 'Price list for key accounts', 'Preisschilder drucken' => 'Print price tags', 'Rechnungen prüfen' => 'Check invoices', 'Rechnung Hoffmann klären' => 'Clarify Hoffmann invoice', 'Rechnung November' => 'November invoice', 'Rechnungen' => 'Invoices', 'Rechnung-2026' => 'Invoice-2026',
    'Regal im Lager reparieren' => 'Repair shelf in the store', 'Reklamation Kern' => 'Complaint Kern', 'Weihnachtsfeier im Team?' => 'Team Christmas party?', 'Schaufenster planen' => 'Plan the shop window', 'Schreibtisch aufräumen' => 'Tidy the desk', 'Schulung Kasse' => 'Till training', 'Sie haben gewonnen!' => 'You have won!', 'Stammtisch' => 'Pub night', 'Steuerbüro Weber' => 'Weber Tax Advisers', 'Teamrunde' => 'Team meeting', 'Telefonanbieter' => 'Phone provider', 'Telefonanlage testen' => 'Test the phone system',
    'Texte Startseite' => 'Home page texts', 'Tourenplan' => 'Route plan', 'Versicherungen' => 'Insurance', 'Versicherung vergleichen' => 'Compare insurance', 'Visitenkarten falsch gedruckt' => 'Business cards misprinted', 'Visitenkarten nachbestellen' => 'Reorder business cards', 'Warte auf Rückmeldung vom Kunden' => 'Waiting for the client’s reply', 'Webseite: Bilder tauschen' => 'Website: swap images', 'Webseite: Teamseite aktualisieren' => 'Website: update team page', 'Wochenplanung' => 'Weekly planning', 'Workshop Möller' => 'Möller workshop', 'Zahnarzt' => 'Dentist', 'Büro' => 'Office',
    'Guten Tag,<br><br>am 16. Januar werden die Heizkostenzähler abgelesen. Bitte sorgen Sie dafür, dass die Wohnung zugänglich ist.' => 'Hello,<br><br>the heating meters will be read on 16 January. Please make sure the flat is accessible.',
    'Guten Tag,<br><br>bei den Visitenkarten ist die Telefonnummer falsch. Wie gehen wir jetzt vor?' => 'Hello,<br><br>the phone number on the business cards is wrong. What do we do now?',
    'Guten Tag,<br><br>wir brauchen 80 Einladungskarten bis Ende Januar. Geht das?' => 'Hello,<br><br>we need 80 invitation cards by the end of January. Is that possible?',
    'Guten Tag,<br><br>wir eröffnen im Frühjahr ein Café und suchen jemanden für Logo und Speisekarte. Hätten Sie im Januar Zeit für ein erstes Gespräch?' => 'Hello,<br><br>we are opening a café in spring and are looking for someone to design our logo and menu. Would you have time for a first chat in January?',
    'Guten Tag, die Daten für die Flyer sind freigegeben.' => 'Hello, the flyer files are approved.', 'Guten Tag Herr Möller, anbei unser Angebot für die neue Webseite.' => 'Dear Mr Möller, please find attached our quote for the new website.',
    'Hallo,<br><br>auf der Rechnung 2026-118 fehlt unsere Bestellnummer. Könnten Sie die Rechnung bitte neu ausstellen?<br><br>Danke und Gruß' => 'Hello,<br><br>our order number is missing on invoice 2026-118. Could you please issue a new one?<br><br>Thank you and best regards',
    'Hallo,<br><br>gern, dann am Dienstag um 10 Uhr bei Ihnen. Wir bringen alles mit.' => 'Hello,<br><br>gladly, Tuesday at 10 at your place then. We’ll bring everything.',
    'Hallo,<br><br>was kostet ein neues Logo ungefähr?' => 'Hello,<br><br>roughly how much is a new logo?',
    'Hallo Frau Kern,<br><br>wir würden die Abnahme der neuen Webseite gern am <b>Donnerstag, 3. Dezember, um 10:00 Uhr</b> bei uns machen. Passt Ihnen das?' => 'Dear Ms Kern,<br><br>we would like to sign off the new website at our office on <b>Thursday, 3 December at 10:00</b>. Does that suit you?',
    'Hallo Frau Kern, der Entwurf gefällt uns gut. Zwei kleine Wünsche hätten wir noch.' => 'Dear Ms Kern, we like the draft. We just have two small requests.', 'Hallo Herr Roth,<br><br>anbei kommen die Fotos nächste Woche.' => 'Dear Mr Roth,<br><br>the photos will follow next week.', 'Hallo, vielen Dank, die Dateien sind angekommen.' => 'Hello, thank you, the files have arrived.',
    'Hallo zusammen,<br><br>passt Ihnen nächste Woche ein Termin für das Fotoshooting in unserer Ausstellung?' => 'Hello everyone,<br><br>would next week suit you for the photo shoot in our showroom?', 'Ihr Auftrag geht am Freitag in den Druck. Die Lieferung folgt in der Woche darauf.' => 'Your order goes to print on Friday. Delivery follows the week after.', 'Ihre Rechnung für Oktober steht bereit.' => 'Your October invoice is ready.',
    'Ja! Aber bitte erst ab 17 Uhr' => 'Yes! But not before 5 pm please', 'Klingt gut, ich frag beim Restaurant nach. Ich trag es schon mal in meinen Kalender ein.' => 'Sounds good, I’ll ask the restaurant and put it in my calendar.', 'Sollen wir die Weihnachtsfeier dieses Jahr am 18. Dezember machen?' => 'Shall we have the Christmas party on 18 December this year?',
    'Sehr geehrte Frau Kern,<br><br>anbei Ihre Rechnung für Dezember und die Leistungsübersicht für 2027.<br><br>Mit freundlichen Grüßen<br>Ihr Hosting-Anbieter' => 'Dear Ms Kern,<br><br>please find attached your December invoice and the services for 2027.<br><br>Kind regards<br>Your hosting provider', 'Sehr geehrte Frau Kern, anbei der Jahresabschluss 2025.' => 'Dear Ms Kern, please find attached the annual accounts for 2025.', 'Sehr geehrte Frau Kern, anbei Ihre Rechnung für November.' => 'Dear Ms Kern, please find attached your November invoice.',
    'Viele Grüße' => 'Best regards', 'Liebe Grüße' => 'Love', 'Stand 2025, nicht mehr gültig.' => 'As of 2025, no longer valid.', 'Welche Farben für die Einladung?' => 'Which colours for the invitation?', 'Privat' => 'Private', 'Ihre Rechnung' => 'Your invoice', 'First consultation mit' => 'First consultation with', 'Erstberatung mit' => 'First consultation with', 'Herzlichen Glückwunsch, klicken Sie hier, um Ihren Preis abzuholen.' => 'Congratulations, click here to collect your prize.', 'Anfrage' => 'Request',
    'Messe Köln' => 'Cologne trade fair', 'Tagesgeschäft' => 'Daily business', 'Neue Website' => 'New website', 'Umbau Lager' => 'Warehouse conversion',
    'Getränke und Kaffee stehen in ' => 'Drinks and coffee are in ', 'Mehr dazu in ' => 'More in ', 'Angebot Kletterhalle.pdf' => 'Climbing hall quote.pdf', 'Teilnehmer.csv' => 'Participants.csv',
    'Vorschläge' => 'Suggestions', 'Kletterhalle' => 'Climbing hall', 'Kochkurs' => 'Cooking class', 'Termin im <strong>Juni</strong>, Budget klären.' => 'Date in <strong>June</strong>, clarify the budget.',
    'Angebot bis <strong>Freitag</strong>.' => 'Quote by <strong>Friday</strong>.', 'Rückfrage zu den Lieferzeiten.' => 'Ask about delivery times.', '<p>Was</p>' => '<p>What</p>', '<p>Menge</p>' => '<p>Quantity</p>', 'Druckerpapier' => 'Printer paper', '5 Pakete' => '5 packs', '<p>Kaffee</p>' => '<p>Coffee</p>',
];
foreach ($words as $de => $en) {
    $words[strip_tags(str_replace('<br>', "\n", $de))] = strip_tags(str_replace('<br>', "\n", $en));
}
uksort($words, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
$t = static fn (string $s): string => strtr($s, $words);

$u = parse_url((string) getenv('DATABASE_URL')) ?: throw new RuntimeException('DATABASE_URL');
$db = new PDO('mysql:host='.$u['host'].';port='.$u['port'].';dbname='.ltrim($u['path'], '/').';charset=utf8mb4', $u['user'], $u['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach (['projects' => ['name'], 'tasks' => ['title', 'note'], 'subscription_events' => ['title', 'location'], 'subscriptions' => ['name'], 'notes' => ['title', 'body'], 'note_files' => ['name'], 'mail_accounts' => ['name', 'signature'], 'events' => ['title', 'location', 'note'], 'contacts' => ['position', 'company', 'note'], 'booking_links' => ['title'], 'members' => ['signature']] as $table => $cols) {
    foreach ($cols as $c) {
        foreach ($db->query("SELECT id, `$c` FROM `$table` WHERE `$c` IS NOT NULL")->fetchAll(PDO::FETCH_NUM) as [$id, $v]) {
            $new = $t((string) $v);
            $new === $v || $db->prepare("UPDATE `$table` SET `$c` = ? WHERE id = ?")->execute([$new, $id]);
        }
    }
}
$db->exec("UPDATE members SET language = 'en'");
$db->exec("UPDATE workspace SET language = 'en'");
$walk = static function (mixed $x) use (&$walk, $t): mixed { return is_array($x) ? array_map($walk, $x) : (is_string($x) ? $t($x) : $x); };
foreach (glob(dirname(__DIR__).'/var/demo-mail/dev/*.json') ?: [] as $f) {
    file_put_contents($f, json_encode($walk(json_decode((string) file_get_contents($f), true)), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}
