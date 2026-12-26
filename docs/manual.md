# Marktplatz einrichten

Schritt-für-Schritt-Anleitung: was du wo einstellst und warum. Die bebilderte Fassung liegt in
[`manual.html`](manual.html) und [`manual.pdf`](manual.pdf). Stand 26. Dezember 2026 (Teil B2 steht nur hier, noch nicht in der bebilderten Fassung).

**Worum geht es?** Mehrere Anbieter verkaufen über die Plattform. Jeder hat einen eigenen Moodle-Kurs, ein eigenes
Zahlungskonto, eigene Rechnungsnummern und Gutscheine. Ein Kauf geht immer an genau einen Anbieter; die Rechnung lautet
auf ihn.

| Begriff | Bedeutung |
|---|---|
| Anbieter | Firma oder Person, die über die Plattform verkauft |
| Anbieterkurs | normaler Moodle-Kurs des Anbieters mit seinen Buchungsoptionen |
| Zahlungskonto | legt fest, wohin das Geld geht und welche Zahlungsarten es gibt; entsteht pro Anbieter automatisch |
| Plattform-Zahlungskonto | Konto der Plattform mit den Stripe-Schlüsseln; wird zu den Anbietern kopiert |
| Kostenstelle | Name, an dem Rechnungsnummern und Gutscheine eines Anbieters hängen; automatisch |

## Teil A: Plattform einmalig einrichten (Admin)

1. **Plugins installieren** – Website-Administration › Mitteilungen bzw. Plugins installieren: `mod_booking`,
   `local_shopping_cart`, `paygw_stripe`, `local_stripeconnect`, `local_marketplace` (*jeweils aktuelle Version; der
   Marktplatz prüft die Abhängigkeiten beim Update*).
2. **Stripe-Konto der Plattform vorbereiten** – im Stripe-Dashboard (zuerst im Testmodus, später live):
   - Connect aktivieren: Plattform bzw. Marktplatz, Konten der Anbieter = **Express**, die Plattform zahlt die
     Stripe-Gebühren und trägt Verluste (*passt zu Provision und Erstattungen in Moodle*).
   - Plattformprofil und Branding (Name, Logo, Farbe) ausfüllen – *sehen die Anbieter beim Einrichten bei Stripe.*
   - Zahlungsarten einschalten (z. B. Karte, EPS) – *Kunden sehen nur, was hier aktiv ist.*
   - Auszahlungen der Plattform: Mindestguthaben in EUR setzen – *Erstattungen an Kunden zieht Stripe zuerst vom
     Plattformguthaben ab; ist es zu niedrig, bleiben sie hängen.*
   - Für live: Plattformkonto bei Stripe verifizieren. *Menünamen können bei Stripe leicht abweichen.*
3. **Plattform-Zahlungskonto mit Stripe** – Website-Administration › Allgemein › Zahlungen › Zahlungskonten
   (`/payment/accounts.php`). Konto „Plattform“ anlegen, Zahlungsart Stripe mit Publishable Key und Secret Key
   (Stripe-Dashboard › Entwickler › API-Schlüssel). *Warum:* Ohne diese Schlüssel kann kein Anbieter die Online-Zahlung
   einrichten.
4. **Stripe-Nachrichten (Webhooks) registrieren** – einmal auf dem Server:
   `php local/stripeconnect/cli/register_webhooks.php --paymentaccountid=<ID von „Plattform“>` (*die ID steht in der
   Adresse, wenn man das Zahlungskonto bearbeitet*). Legt bei Stripe zwei Empfänger an (Plattform und Connect) und
   speichert deren Geheimnis. *Warum:* Über diese Nachrichten erfährt Moodle, dass bezahlt, erstattet oder ein
   Anbieterkonto freigeschaltet wurde. Braucht eine öffentlich erreichbare https-Adresse; mehrfach ausführen schadet nicht.
5. **Marktplatz-Einstellungen** – Website-Administration › Plugins › Lokale Plugins › Marktplatz › Einstellungen.
   Plattform-Zahlungskonto = „Plattform“ (*Schlüssel werden von dort kopiert*); Text der Anbieterbedingungen
   (*Deutsch und Englisch mit Mehrsprachen-Tags, Filter „Mehrsprachiger Inhalt“ aktivieren*) und Version, z. B. `2026-12`
   (*leer = keine Bedingungen; neue Version = alle Anbieter müssen neu akzeptieren, bis dahin nicht buchbar. Änderungen
   30 Tage vorher per E-Mail ankündigen und die Version erst am Stichtag umstellen*); Schuldengrenze 50 (*wer mehr überfällige Schulden hat, darf nicht verkaufen*) und Zahlungsfrist für Schulden 30 Tage
   (*danach ist eine Schuld überfällig, siehe Schritt 24*); Provision in Prozent und
   Fixe Provision pro Artikel (*behält Stripe bei Online-Zahlungen automatisch ein, nie mehr als der Preis; die
   Buchungsgebühr geht ganz an die Plattform*); Zahlungsabwicklung in Prozent und pro Artikel (*kommt zur Provision
   dazu; bei Erstattungen bekommt der Anbieter nur die Provision anteilig zurück, die Abwicklung nicht*); Mindestauszahlung 50 und Kleinbetragsgebühr 2.50 (*kleinere fällige
   Beträge warten; ab Tag 85 nach dem ältesten Verkauf gehen sie trotzdem raus, minus Gebühr – ist das Guthaben nicht
   höher als die Gebühr, wird es ganz einbehalten*); Anfechtungsgebühren an Anbieter weiterverrechnen: an und Gebühr für
   das Bestreiten 20.00 (*Gebühren, die Stripe bei Anfechtungen behält, werden zur Schuld des Anbieters; abschalten,
   solange die Rechtsberatung das nicht freigegeben hat, siehe Schritt 25*).
6. **Warenkorb-Einstellungen** – … › Lokale Plugins › Warenkorb › Einstellungen.
   - Erlaube andere Zahlungsanbieter: an – *Geld geht an das Konto des Anbieters.*
   - Zahlungskonto pro Artikel erforderlich: an – *kein Geld landet versehentlich bei der Plattform.*
   - Guthaben für Kunden abschalten: an – *das Geld gehört dem Anbieter; Rückzahlungen werden den Admins gemeldet.*
   - Gutscheincode aktiviert: an – *Anbieter-Gutscheine.*
   - Rechnungsplattform: Nur Rechnungsnummer speichern – *fortlaufende Nummern, pro Anbieter ein eigener Kreis.*
   - Rechnungsnummernkreis pro Kostenstelle: leer – *Anbieter bekommen ihren Kreis aus den Anbieterdaten.*
7. **Steuern** – … › Warenkorb › Warenkorb Steuern. MWSt aktivieren: an; Steuersätze pro Land (z. B. `AT A:20 B:10 E:20`);
   Kategorien vor Ort `A,B` (*Satz des Anbieterlands*), online `E` (*Satz des Kundenlands bzw. Reverse Charge*).
   Sätze mit der Steuerberatung abstimmen.
8. **Kassenbeleg** – HTML-Vorlage zur Erstellung von Kassenbelegen: `[[seller_name]]`, `[[seller_address]]`,
   `[[seller_vatid]]`, `[[tax_note]]`, `[[platform_note]]`, `[[original_invoice_number]]`. *Die Rechnung lautet auf den Anbieter.*
9. **Rolle „Anbieter“** – legt das Plugin bei der Installation selbst an (Kurzname `marketplaceprovider`, Vorlage
   Trainer/in, im Kurs vergebbar, zusätzlich `local/marketplace:manageprovider` für Anbieterdaten und Online-Zahlung und
   `local/shopping_cart:editcoupons` für Gutscheine). Nur prüfen: Website-Administration › Nutzer/innen › Rechte ändern ›
   Rollen verwalten. *Manager dürfen sie vergeben; gelöschte Rechte setzt das nächste Plugin-Update wieder.*

10. **Cron prüfen** – Website-Administration › Server › Geplante Vorgänge. Der Moodle-Cron muss laufen (z. B. jede
    Minute). Wichtig sind: „Stripe-Status noch nicht bereiter Anbieter abgleichen“ (stündlich), Auszahlungen freigeben
    (stündlich, holt davor offene Schulden zurück und wiederholt
    Geldbewegungen bei Anfechtungen), „Anbieter an offene Schulden erinnern“ (täglich), Erstattungen
    verarbeiten und fehlgeschlagene Gebühren-Erstattungen wiederholen. *Ohne Cron gibt es keine Auszahlungen und keine
    automatischen Wiederholungen.*

## Teil B: Neuen Anbieter aufnehmen (Admin)

11. **Kurs anlegen** – normaler Kurs mit Aktivität „Buchung“.
12. **Anbieter anlegen** – Marktplatz › Anbieter › Anbieter hinzufügen. Kurs wählen, Status zuerst „Entwurf“
   (*verkauft noch nicht*), Kontaktperson (*bekommt Nachrichten, wird automatisch eingeschrieben*), Kostenstelle und Präfix leer (*automatisch*),
   rechtliche Daten, Umsatzsteuer, DAC7-Steuerdaten (*verschlüsselt*). Das Zahlungskonto entsteht beim Speichern.
   Rechtsträger: e.U. und andere Einzelunternehmen → „Einzelperson oder Einzelunternehmen“; „Gesellschaft oder Verein“
   nur für GmbH, OG, KG, AG, Vereine (*Stripe fragt danach unterschiedliche Daten ab; bei Stripe später nicht änderbar*).
13. **Einschreibung prüfen** – passiert beim Speichern automatisch: Die Kontaktperson wird mit der Rolle „Anbieter“ in den
   Kurs eingeschrieben (manuelle Einschreibung, *wird angelegt, falls sie fehlt*). Wechselt die Kontaktperson, verliert
   die alte nur die Rolle und bleibt eingeschrieben. Prüfen: Kurs › Teilnehmer/innen.
14. **Prüfen** – Spalte „Darf verkaufen“ in der Anbieterliste; sonst steht dort der Grund (nicht aktiv, Zahlungskonto
    fehlt, keine Zahlungsart aktiviert, Stripe-Konto nicht bereit, überfällige Schulden …). Die Spalte „Schulden“ zeigt
    den offenen Betrag und führt zu den Einträgen (Schritt 24). Solange nicht „Ja“ dort steht, zeigen alle
    Angebote des Anbieters statt „Buchen“ den Hinweis „Derzeit nicht buchbar“; Anbieter und Admins sehen dabei auch den
    Grund. Liegt ein Angebot schon im Warenkorb, lehnt die Online-Zahlung ab.
    Kunden finden die Angebote über den Anbieterkurs (Link weitergeben oder auf der Startseite verlinken); ein
    gemeinsamer Marktplatz-Katalog über alle Anbieter kommt noch.

## Teil B2: Anbieter melden sich selbst an (Anmelde-Assistent)

Statt Teil B kann sich ein Anbieter selbst anmelden: `/local/marketplace/signup.php`. Der Assistent führt durch Plan,
Unternehmensdaten, Konto, Bedingungen, bei Pro und Premium das Abo, und legt am Ende den Anbieterbereich an. Ein Admin
ist dafür nicht nötig. Der Knopf der Startseite (`theme_sofabooking`) führt dorthin.

Einmalig einzurichten (Admin):

- **Selbstregistrierung der Website ist nicht nötig.** Besucher ohne Konto bekommen ein vorläufiges Konto (*kommt vom
  Gastkauf des Warenkorbs, `local_shopping_cart` muss ihn enthalten*). Im Schritt „Konto“ wird es bestätigt: per Link an
  die E-Mail-Adresse oder mit einem bestehenden Login. Gibt es zur Adresse schon ein Konto, meldet sich die Person dort
  an und die Eingaben werden übernommen.
- **Logins anderer Dienste (optional)** – Website-Administration › Server › OAuth-2-Dienste; Anmeldeverfahren „OAuth 2“
  aktivieren. Jeder Dienst, der für die Anmeldung freigegeben ist, erscheint im Schritt „Konto“.
- **Vorlagenkurs (ID)** – Marktplatz › Einstellungen. Dieser Kurs wird für jeden neuen Anbieter ohne Nutzer/innen
  kopiert. Er sollte eine Aktivität „Buchung“ enthalten (*der Punkt „Erstes Angebot“ der Einrichtung öffnet dort eine
  neue Buchungsoption*). Leer = leerer Kurs.
- **Kategorie der Anbieterkurse** – dort entstehen die neuen Kurse.
- **Aktuelle Version der Anbieterbedingungen** – mit Version zeigt der Assistent den Schritt „Bedingungen“ (Kurzfassung
  in sechs Karten mit den Gebühren des gewählten Plans, darunter der volle Text, zwei Häkchen). Ohne Version entfällt
  der Schritt.
- **Dauer der Testphase in Tagen** – Standard 30. Pro und Premium starten mit der Testphase ohne Zahlungsdaten; in der
  Testphase gilt die Gebühr des Plans Free. Danach wechselt der Anbieter automatisch zu Free, wenn er kein Abo
  abschließt (*Task „Abgelaufene Testphasen beenden“*). Eine Testphase gibt es einmal pro Person.
- **Zahlungskonten für Pläne mit monatlicher und mit jährlicher Abrechnung** – zwei Zahlungskonten der Plattform, deren
  Stripe-Zahlungsart im Abo-Modus läuft (eines monatlich, eines jährlich). Der Plan wird als Artikel im Warenkorb
  verkauft; über diese Konten wird sonst nichts verkauft. Ohne diese Konten wird das Plattform-Zahlungskonto verwendet
  und der Plan einmalig für einen Monat bzw. ein Jahr bezahlt, ohne Verlängerung. Für Verlängerungen im Warenkorb
  „Wiederkehrende Abo-Zahlungen erfassen“ einschalten und den Endpunkt je Konto mit
  `local/shopping_cart/cli/register_stripe_webhook.php` registrieren.
- **Assistent beim Onboarding (optional)** – mit `local_wizard` und einem funktionierenden KI-Provider bieten die
  Einrichtung und die Schritte der Anmeldung den Bereich „Vom Assistenten begleiten lassen“ an. Der Assistent liest den
  Stand der Einrichtung, nennt den nächsten Schritt mit Link und beantwortet Fragen dazu; Bedingungen, Abo und
  Veröffentlichen bestätigt der Anbieter selbst. Sehen kann ihn, wer `local/wizard:useaiinstructions` hat: Anbieter im
  eigenen Kurs, wenn die Anbieterrolle es enthält. Während der Anmeldung gibt es den Anbieterbereich noch nicht; dort
  müsste es die Rolle „Authentifizierte/r Nutzer/in“ im Systemkontext haben (*erst freigeben, wenn es Mengengrenzen für
  Besucher gibt, sonst entstehen KI-Kosten durch Unbekannte*). Abschalten: Marktplatz › Einstellungen. Damit der
  Assistent auch Angebote anlegen kann, muss der passende Skill in der Skill-Verwaltung des Wizards eingeschaltet sein.
- **Unfertige Anmeldungen löschen nach Tagen** – angefangene Anmeldungen ohne Abschluss werden danach gelöscht.

Was der Anbieter danach sieht:

- **Einrichtung** (`/local/marketplace/setup.php?courseid=…`, im Kurs unter „Mehr“): Unternehmensdaten, Online-Zahlung,
  erstes Angebot, Team – jeweils mit Stand und Link; dazu der Plan, die restlichen Tage der Testphase und die Links zum
  Abo. Das Abzeichen zeigt „Bereit zum Verkauf“ oder „Noch nicht buchbar“ mit den Gründen.
- **Meine Angebote veröffentlichen** – der neue Anbieter hat den Status „Entwurf“ und einen verborgenen Kurs. Mit dem
  Knopf setzt er sich selbst auf „Aktiv“ und macht den Kurs sichtbar. Voraussetzung: aktuelle Bedingungen akzeptiert
  und mindestens ein Angebot. Gesperrte oder geschlossene Anbieter können das nicht.
- **„Vorerst überspringen“ bei den Unternehmensdaten** – Angebote ohne Preis sind dann buchbar, Angebote mit Preis zeigen
  „Derzeit nicht buchbar“, bis die Unternehmensdaten und ein Zahlungsweg eingerichtet sind.

## Teil C: Was der Anbieter selbst macht (im eigenen Kurs unter „Mehr“)

15. **Anbieterdaten** – Name, Adresse, Umsatzsteuer, DAC7. Status, Kostenstelle, Rechnungsnummern ändert nur die Plattform.
16. **Online-Zahlung** – Zuerst die Anbieterbedingungen lesen, Häkchen setzen, „Bedingungen akzeptieren“ (*ohne
    Zustimmung keine Buchungen und kein Stripe-Start; Version und Datum werden gespeichert, das Protokoll zeigt, wer
    akzeptiert hat*). Dann führt „Online-Zahlung mit Stripe einrichten“ zu Stripe; danach zeigt die Seite den Stand.
    Nur EU/EWR und mit E-Mail in den Anbieterdaten. Fehlt noch etwas, nennt die Seite Themen („Firmendaten“, „Personen
    im Unternehmen“, „Bankkonto für Auszahlungen“ …) statt Stripe-Feldnamen; neue Themen schicken der Kontaktperson eine
    Nachricht. *Moodle gleicht noch nicht bereite Anbieter stündlich mit Stripe
    ab (Task „Stripe-Status noch nicht bereiter Anbieter abgleichen“); Seite neu öffnen geht sofort.*
17. **Buchungsoptionen** – Zahlungskonto ist fest gesetzt (*Geld geht sicher an den richtigen Anbieter*).
18. **Gutscheine** – gelten nur für eigene Angebote; gleicher Code bei anderen Anbietern erlaubt.
19. **Abrechnung** – Kacheln „Noch nicht fällig“, „Fällig“, „Ausgezahlt“, „Gebühren“; darunter alle Verkäufe (Preis,
    Rabatt, Provision, Anteil, Erstattet, fällig am, Status) und Auszahlungen, je 25 pro Seite; Knopf zum Stripe-Dashboard.
    Nur ansehen. Admins öffnen sie über die Anbieterliste, Spalte „Abrechnung“. Erstattungen ziehen die Kacheln ab; ganz
    erstattete Verkäufe haben den Status „Erstattet“. Was eine Erstattung übrig lässt (der Abwicklungsteil der Provision,
    oder eine Erstattung nach der Auszahlung), steht negativ unter „Fällig“ und wird von der nächsten Auszahlung
    abgezogen. Schuldet der Anbieter der Plattform Geld, kommen die Kachel „Offene Schulden“ und die Tabelle „Schulden
    bei der Plattform“ dazu (Grund, Betrag, was schon beglichen ist, zahlbar bis). Angefochtene Verkäufe haben den
    Status „Angefochten“ und werden nicht ausgezahlt (Schritt 25).

## Teil D: Was im Betrieb passiert

20. Ein Anbieter pro Warenkorb („Ihr Warenkorb enthält Angebote von …“). Im Stripe Checkout steht der Name des
    Angebots (bei mehreren „Yoga Basics + 2 weitere“). Rabattcodes von Stripe gibt es dort nicht; Rabatte nur über
    Gutscheine (Schritt 18).
21. Rechnungsnummern pro Anbieter (YA-1, YA-2); Storno mit eigener Nummer und Verweis.
22. Storno ohne Guthaben: Online bezahlte Beträge erstattet Stripe automatisch auf das ursprüngliche Zahlungsmittel
    (minus Stornogebühr). Läuft bei der Bank eine Anfechtung der Zahlung, lehnt Moodle Storno und Erstattung mit
    Hinweis ab (Schritt 25). Bar oder Kassa: Admins bekommen „Rückzahlung erforderlich“; nach dem
    Überweisen unter … › Lokale Plugins › Warenkorb › Offene Erstattungen (`/local/shopping_cart/refunds.php`)
    „Extern erstattet“ klicken. Fehlgeschlagene Stripe-Erstattungen stehen dort mit „Erneut versuchen“.
    Buchungsoption absagen: in der Liste der Buchungsoptionen Menü der Option › „Storniere diese Buchungsoption“, Grund
    eingeben, speichern. Anbieter können das bei Optionen, die sie selbst angelegt haben oder bei denen sie Trainer:in
    sind, Admins bei allen. Jeder Käufer bekommt automatisch den vollen Preis zurück, ohne Stornogebühr und auch nach
    Ende der Stornofrist (*der Anbieter trägt die Kosten wie bei einem Storno*).
23. Übersicht der Stripe-Konten: … › Lokale Plugins › Stripe-Connect-Konten (nur lesen).
24. Schulden von Anbietern: … › Lokale Plugins › Marktplatz › Schulden (`/local/marketplace/debts.php`).
    - *Wie sie entstehen:* automatisch, wenn die Plattform eine Online-Zahlung selbst zurücküberweist und „Extern
      erstattet“ klickt (Schritt 22): Der Anteil des Anbieters liegt dann noch bei ihm. Beispiel: 25,00 EUR erstattet,
      minus 0,86 EUR zurückgegebene Provision = 24,14 EUR Schuld. Alles andere (z. B. eine offene Rechnung) mit „Schuld
      eintragen“.
    - *Wie sie beglichen werden:* Vor jeder Auszahlung (stündlich) holt Moodle offene Schulden aus dem Stripe-Guthaben
      des Anbieters zurück: zuerst aus dem Verkauf, zu dem die Schuld gehört, dann aus fälligen Verkäufen. Andere noch
      nicht fällige Verkäufe bleiben unberührt. Solange eine Schuld offen ist und fälliges Geld da ist, wird nichts
      ausgezahlt. Hat der Anbieter überwiesen: „Als bezahlt eintragen“. „Erlassen“ können nur Website-Admins, mit
      Begründung; das lässt sich nicht rückgängig machen.
    - *Sperre:* 30 Tage nach dem Entstehen ist eine Schuld überfällig. Über der Schuldengrenze (50 EUR) sind die
      Angebote dann „Derzeit nicht buchbar“, bis genug beglichen ist. 7 Tage vorher bekommt die Kontaktperson eine
      Nachricht.
25. Anfechtungen (Kunde holt sein Geld über die Bank zurück, „Chargeback“): Admins unter … › Lokale Plugins ›
    Marktplatz › Anfechtungen (`/local/marketplace/disputes.php`), Anbieter im eigenen Kurs unter „Mehr“ ›
    „Anfechtungen“. Kontaktperson und Admins bekommen bei jedem Schritt eine Nachricht.
    - *Sofort:* Stripe bucht Betrag und Gebühr (20 EUR) bei der Plattform ab. Moodle holt den Anteil des Anbieters von
      seinem Stripe-Guthaben zurück (auch wenn es dadurch negativ wird) und zahlt den Verkauf nicht aus. Was Stripe
      nicht zurückholen lässt, wird eine Schuld (Schritt 24). Storno und Erstattung sind gesperrt.
    - *Bestreiten:* Der Anbieter entscheidet. Bis zur Frist (3 Tage vor der Frist von Stripe) lädt er unter „Bestreiten“
      Nachweise hoch (z. B. Buchungsbestätigung, Anwesenheitsliste, Schriftverkehr), schreibt eine Erklärung und
      bestätigt die zusätzliche Gebühr. Die Admins bekommen „… möchte eine Anfechtung bestreiten“, laden die Nachweise
      auf der Seite „Anfechtungen“ herunter und reichen sie im Stripe-Dashboard (Zahlungen › Anfechtungen) bis zur
      Stripe-Frist ein. Ohne Antrag gilt die Anfechtung als akzeptiert und Stripe schließt sie als verloren.
      Einspruch gegen eine verlorene Anfechtung gibt es nicht.
    - *Gewonnen:* Moodle überweist den Anteil zurück, der Verkauf wird normal ausgezahlt. Eine Schuld aus der Anfechtung
      wird erlassen; die Anfechtungsgebühr, die Stripe behält, wird eine neue Schuld.
    - *Verloren:* Der Anbieter trägt die Zahlung wie bei einer vollen Erstattung; dazu kommen als Schuld der
      Abwicklungsteil der Provision und die Gebühren (Anfechtung, beim Bestreiten zusätzlich das Bestreiten).
    - Ist „Anfechtungsgebühren an Anbieter weiterverrechnen“ aus (Schritt 5), trägt die Plattform die Gebühren.
      Rückfragen der Bank ohne Abbuchung halten nur die Auszahlung an, ohne Rückholung und Gebühr.

## Hilfe bei Meldungen

| Meldung / Problem | Was tun |
|---|---|
| Die Online-Zahlung ist auf dieser Plattform noch nicht eingerichtet … | Schritt 3 und 5 |
| Dieser Kurs gehört zu keinem Anbieter. | Schritt 12 |
| Im Kurs fehlen „Anbieterdaten“, „Online-Zahlung“, „Abrechnung“, „Gutscheine“ | Schritt 9 und 13 (Rolle) |
| Online-Zahlung über Stripe gibt es für Anbieter aus EU- und EWR-Ländern. | Land in den Anbieterdaten prüfen |
| Bitte tragen Sie zuerst eine E-Mail-Adresse ein. | E-Mail in den Anbieterdaten ergänzen |
| Grund „Anbieterbedingungen nicht akzeptiert“ | Anbieter: Seite „Online-Zahlung“ öffnen und akzeptieren (Schritt 16) |
| Der Text der Anbieterbedingungen fehlt. | Schritt 5: Text eintragen |
| Bezahlt, aber Moodle bucht nicht / Stand bei „Online-Zahlung“ ändert sich nicht | Schritt 4 (Webhooks) und 10 (Cron) |
| Ihr Warenkorb enthält Angebote von … | kein Fehler: erst bezahlen oder Warenkorb leeren |
| Derzeit nicht buchbar (beim Angebot) | Schritt 14: Darf der Anbieter verkaufen? Anbieter sehen den Grund dahinter |
| Angebot lässt sich nicht in den Warenkorb legen | Schritt 14: Darf der Anbieter verkaufen? |
| Dieser Wert wird bereits von einem anderen Anbieter verwendet. | Kostenstelle/Präfix leer lassen |
| Ein Einzelunternehmen (e.U.) gilt bei Stripe als Einzelperson. | Rechtsträger „Einzelperson oder Einzelunternehmen“ wählen (Schritt 12) |
| Nachricht „Rückzahlung erforderlich“ | Offene Erstattungen öffnen: Geld überweisen und „Extern erstattet“ klicken, oder bei „Fehlgeschlagen“ „Erneut versuchen“ |
| Grund „überfällige Schulden“ | Schritt 24: Schuld begleichen lassen und „Als bezahlt eintragen“, oder erlassen |
| Nachricht „Schuld von … konnte nicht zurückgeholt werden“ | Stripe hat die Rückholung dreimal abgelehnt; der Grund steht in der Nachricht. Moodle versucht es stündlich weiter. Sonst überweisen lassen und „Als bezahlt eintragen“ |
| Nachricht „Zahlung angefochten“ / „Anfechtung bei …“ | Schritt 25: Anbieter entscheidet, ob er bis zur Frist bestreitet |
| Nachricht „… möchte eine Anfechtung bestreiten“ | Schritt 25: Nachweise auf der Seite „Anfechtungen“ herunterladen und im Stripe-Dashboard einreichen |
| Nachricht „Anfechtung bei …: Geld konnte nicht bewegt werden“ | Stripe hat Rückholung oder Rücküberweisung dreimal abgelehnt; Grund in der Nachricht und auf der Seite „Anfechtungen“. Moodle versucht es stündlich weiter |
| Diese Zahlung wird gerade bei der Bank angefochten. Stornieren und Erstatten ist erst möglich … | kein Fehler: Ausgang der Anfechtung abwarten (Schritt 25) |
| Nachricht „Auszahlung an … fehlgeschlagen“ | Stripe-Konto und Bankverbindung des Anbieters prüfen; der Betrag bleibt fällig und wird erneut ausgezahlt |

## Anhang: Testseite https://10.111.0.2

Demo-Daten: „Anna Muster Yoga e.U.“ (Kurs 63, aktiv, AT, Gutschein DEMO-SOMMER), „Paul Pilates GmbH“ (Kurs 64, Entwurf,
DE), je eine Buchungsoption; bei Anna zusätzlich „Demo Yoga am Abend“ (seit dem Test der Absage storniert) und „Demo Yoga Wochenende“
(100 EUR, für den Test von Auszahlung und Schulden). Die Einstellungen aus Teil A sind gesetzt (3 % + 0.11, 2 % + 0.30, 50, 2.50). Anna ist
mit der Stripe-Sandbox verbunden; Testkäufer `sandboxkunde` / `Sandbox-2905!`, Testkarte 4242 4242 4242 4242, Ablauf
12/34, CVC 123. Damit ist das Geld erst nach einigen Tagen auszahlbar; für Tests von Auszahlung und Schulden Karte
4000 0000 0000 0077 nehmen (sofort auszahlbar). Getestet: Online-Zahlung einrichten, Kauf, Abrechnung, Storno mit automatischer Erstattung über
Stripe, Absage einer Option durch den Anbieter, Auszahlung mit Rückholung einer Schuld. Noch nicht mit Stripe
getestet: Schuld durch „Extern erstattet“, Kleinbetragsgebühr, fehlgeschlagene Auszahlung, Anfechtungen (Testkarte
4000 0000 0000 0259 löst eine Anfechtung aus). Noch nicht fertig: Text der Anbieterbedingungen (kommt von der Rechtsberatung).
Annas Stripe-Konto wurde vor der Korrektur noch als Gesellschaft angelegt; neue e.U. werden als Einzelperson angelegt.
Ohne öffentliche Adresse kommen die Stripe-Nachrichten über `stripe listen`. `?endpoint=…` muss in beiden Adressen stehen,
sonst lehnt Moodle die Nachrichten mit 400 ab:

```
./stripe listen --latest --api-key sk_test_… --skip-verify \
  --events checkout.session.completed,checkout.session.async_payment_succeeded,checkout.session.async_payment_failed,checkout.session.expired,charge.refunded,refund.updated,charge.dispute.created,charge.dispute.closed,account.updated,payout.paid,payout.failed \
  --forward-to "https://10.111.0.2/local/stripeconnect/webhook.php?endpoint=platform" \
  --forward-connect-to "https://10.111.0.2/local/stripeconnect/webhook.php?endpoint=connect"
```

Zeigt `stripe listen` beim Start ein anderes Geheimnis (`whsec_…`) als beim letzten Mal, neu speichern:
`php local/stripeconnect/cli/register_webhooks.php --paymentaccountid=4 --listensecret=whsec_…`. Eine verpasste Nachricht
noch einmal senden: `./stripe events resend <Ereignis-ID> --api-key sk_test_…` (ID im Stripe-Dashboard unter Ereignisse).
Fehlt `checkout.session.completed`, holt Moodle die Zahlungsdaten vor einer Erstattung selbst bei Stripe nach.

## Anhang: Entwicklungsumgebung

Auf einem frischen Moodle lässt sich `local_marketplace` nicht ohne seine Abhängigkeiten installieren. Benötigt werden:

| Plugin | Verzeichnis | Repository und Zweig | Mindestversion |
|---|---|---|---|
| `local_wunderbyte_table` | `local/wunderbyte_table` | `Wunderbyte-GmbH/moodle-local_wunderbyte_table`, `MOODLE_405_DEV` | 2026120900 |
| `local_shopping_cart` | `local/shopping_cart` | `Wunderbyte-GmbH/moodle-local_shopping_cart`, `MOODLE_405_DEV` | 2026122202 |
| `mod_booking` | `mod/booking` | `Wunderbyte-GmbH/moodle-mod_booking`, `MOODLE_405_DEV` | 2026122200 |
| `paygw_stripe` (Wunderbyte-Fork) | `payment/gateway/stripe` | `Wunderbyte-GmbH/moodle-paygw_stripe`, `Add-checkout_session_params-hook` (bis der Pull Request 1 dort in `master` ist) | 2026122200 |
| `local_stripeconnect` | `local/stripeconnect` | `Wunderbyte-GmbH/stripeconnect`, `main` | 2026122200 |
| `theme_boost_union` | `theme/boost_union` | moodle.org | passend zur Moodle-Version |

Der Zweig `main` von Warenkorb und Booking ist älter als die geforderten Versionen; deshalb `MOODLE_405_DEV`.
Das Plugin unterstützt nur Moodle 5.3 (`$plugin->supported` in `version.php`; die CI testet genau diese Version).
Reihenfolge: Plugins in die Verzeichnisse unter `public/` legen, dann
`php admin/cli/upgrade.php`, danach `php public/admin/tool/phpunit/cli/init.php`.
Tests des Plugins: `vendor/bin/phpunit --testsuite local_marketplace_testsuite`.
Dieselben Zweige stehen in `.github/workflows/moodle-plugin-ci.yml`.

