<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * German language strings for local_marketplace.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['addprovider'] = 'Anbieter hinzufügen';
$string['brandcolor'] = 'Markenfarbe (z. B. #1a7f64)';
$string['businesstype'] = 'Rechtsträger';
$string['businesstype_company'] = 'Gesellschaft oder Verein (GmbH, OG, KG, Verein …)';
$string['businesstype_help'] = 'Bestimmt, welche Angaben Stripe beim Einrichten der Online-Zahlung verlangt. Ein eingetragenes Einzelunternehmen (e.U.) gilt bei Stripe als Einzelperson, auch mit Firmenbuchnummer. „Gesellschaft oder Verein“ nur für GmbH, OG, KG, AG, Vereine und Ähnliches wählen. Wenn das Stripe-Konto einmal angelegt ist, lässt sich die Auswahl dort nicht mehr ändern.';
$string['businesstype_individual'] = 'Einzelperson oder Einzelunternehmen (z. B. e.U.)';
$string['cansell'] = 'Darf verkaufen';
$string['city'] = 'Ort';
$string['commissionfixed'] = 'Fixe Provision pro Artikel';
$string['commissionfixed_desc'] = 'Betrag in der Plattformwährung (z. B. 0.50), den die Plattform bei Online-Zahlungen über Stripe Express pro verkauftem Artikel zusätzlich zum Prozentsatz einbehält. Die Provision eines Artikels ist nie höher als sein Preis. Wird später durch die Pläne der Anbieter ersetzt.';
$string['commissionpct'] = 'Provision in Prozent';
$string['commissionpct_desc'] = 'Prozentsatz vom bezahlten Preis (nach Rabatt, inklusive Steuer), den die Plattform bei Online-Zahlungen über Stripe Express einbehält. Die Buchungsgebühr der Plattform geht immer ganz an die Plattform. Wird später durch die Pläne der Anbieter ersetzt.';
$string['contactuser'] = 'Kontaktperson';
$string['costcenter'] = 'Kostenstelle';
$string['costcenter_help'] = 'Kostenstelle aller Angebote des Anbieters. Sie bestimmt den Rechnungsnummernkreis und die Gutscheine des Anbieters. Leer lassen, um sie aus dem Kurzname des Kurses abzuleiten.';
$string['coupons'] = 'Gutscheine';
$string['dateofbirth'] = 'Geburtsdatum';
$string['debtthreshold'] = 'Schuldengrenze';
$string['debtthreshold_desc'] = 'Anbieter mit überfälligen Schulden über diesem Betrag dürfen nicht verkaufen.';
$string['error:color'] = 'Bitte eine Farbe wie #1a7f64 eingeben.';
$string['error:countrynoteea'] = 'Online-Zahlung über Stripe gibt es für Anbieter aus EU- und EWR-Ländern. Bitte prüfen Sie das Land in Ihren Anbieterdaten.';
$string['error:dateformat'] = 'Bitte das Datum als JJJJ-MM-TT eingeben.';
$string['error:noemail'] = 'Bitte tragen Sie zuerst eine E-Mail-Adresse in Ihre Anbieterdaten ein.';
$string['error:noexpressaccount'] = 'Für diesen Anbieter gibt es noch kein Stripe-Konto.';
$string['error:noplatformaccount'] = 'Die Online-Zahlung ist auf dieser Plattform noch nicht eingerichtet (kein Plattform-Zahlungskonto mit Stripe-Schlüsseln). Bitte wenden Sie sich an die Plattform.';
$string['error:noprovider'] = 'Dieser Kurs gehört zu keinem Anbieter.';
$string['error:noterms'] = 'Es gibt keine Anbieterbedingungen zum Akzeptieren.';
$string['error:provideralreadyexists'] = 'Der Kurs {$a} gehört bereits zu einem Anbieter.';
$string['error:soleproprietorship'] = 'Ein Einzelunternehmen (e.U.) gilt bei Stripe als Einzelperson. Bitte „Einzelperson oder Einzelunternehmen“ wählen.';
$string['error:stripe'] = 'Stripe konnte die Anfrage nicht ausführen: {$a}';
$string['error:termsnotchecked'] = 'Bitte setzen Sie das Häkchen, um die Anbieterbedingungen zu akzeptieren.';
$string['error:valueinuse'] = 'Dieser Wert wird bereits von einem anderen Anbieter verwendet.';
$string['event_provideronboarded'] = 'Anbieter hat das Stripe-Onboarding abgeschlossen';
$string['event_termsaccepted'] = 'Anbieterbedingungen akzeptiert';
$string['invoiceprefix'] = 'Präfix der Rechnungsnummern';
$string['invoiceprefix_help'] = 'Präfix der Rechnungsnummern des Anbieters, z. B. YA-. Jeder Anbieter hat einen eigenen, lückenlosen Nummernkreis. Leer lassen, um es aus dem Kurzname des Kurses abzuleiten.';
$string['invoicestart'] = 'Erste Rechnungsnummer';
$string['legaldata'] = 'Rechtliche Daten';
$string['legalform'] = 'Rechtsform';
$string['legalname'] = 'Rechtlicher Name';
$string['marketplace:manageall'] = 'Alle Anbieter des Marktplatzes verwalten';
$string['marketplace:manageprovider'] = 'Eigene Anbieterdaten verwalten';
$string['marketplace:viewtaxdata'] = 'DAC7-Steuerdaten der Anbieter ansehen';
$string['messageprovider:payoutfailed'] = 'Eine Auszahlung an einen Anbieter ist fehlgeschlagen';
$string['messageprovider:stripeinfoneeded'] = 'Stripe braucht weitere Angaben von einem Anbieter';
$string['noproviders'] = 'Es gibt noch keine Anbieter.';
$string['notpurchasable_reasons'] = 'Derzeit nicht buchbar: {$a}. Diesen Grund sehen nur Anbieter und Admins.';
$string['onboarding_continue'] = 'Bei Stripe fortsetzen';
$string['onboarding_dashboard'] = 'Stripe-Dashboard öffnen';
$string['onboarding_disconnect'] = 'Online-Zahlung ausschalten';
$string['onboarding_disconnected'] = 'Die Online-Zahlung ist ausgeschaltet. Geld, das schon auf Ihrem Stripe-Konto liegt, bleibt dort und wird wie geplant ausgezahlt.';
$string['onboarding_eurnotice'] = 'Bezahlt wird in Euro. Ist Ihr Bankkonto nicht in Euro, rechnet Stripe die Auszahlungen auf Ihre Kosten um.';
$string['onboarding_intro'] = 'Mit einem Stripe-Konto können Ihre Kundinnen und Kunden online mit Karte und anderen Online-Zahlungsarten bezahlen. Der Schritt ist freiwillig: Angebote mit Zahlung vor Ort funktionieren auch ohne. Ihre Firmen- und Bankdaten fragt Stripe auf eigenen Seiten ab.';
$string['onboarding_noplatform_admin'] = 'Die Online-Zahlung kann noch nicht eingerichtet werden: Es ist kein Plattform-Zahlungskonto mit Stripe-Schlüsseln gewählt. Wählen Sie es in den <a href="{$a}">Marktplatz-Einstellungen</a> (Plattform-Zahlungskonto).';
$string['onboarding_reconnect'] = 'Online-Zahlung wieder einschalten';
$string['onboarding_requirements'] = 'Stripe braucht noch:';
$string['onboarding_start'] = 'Online-Zahlung mit Stripe einrichten';
$string['onboarding_state_disconnected'] = 'Die Online-Zahlung ist ausgeschaltet.';
$string['onboarding_state_notstarted'] = 'Die Online-Zahlung ist noch nicht eingerichtet.';
$string['onboarding_state_pending'] = 'Stripe braucht weitere Angaben, bevor die Online-Zahlung funktioniert.';
$string['onboarding_state_ready'] = 'Die Online-Zahlung funktioniert.';
$string['onlinepayment'] = 'Online-Zahlung';
$string['payoutfailed_body'] = 'Die Auszahlung von {$a->amount} an {$a->provider} ist fehlgeschlagen: {$a->error}. Der Betrag bleibt fällig und wird beim nächsten Lauf erneut ausgezahlt; bleibt der Fehler, bitte das Stripe-Konto und die Bankverbindung des Anbieters prüfen.';
$string['payoutfailed_subject'] = 'Auszahlung an {$a->provider} fehlgeschlagen';
$string['payoutminimum'] = 'Mindestauszahlung';
$string['payoutminimum_desc'] = 'Betrag in Euro. Fällige Anbieteranteile unter diesem Betrag werden nicht ausgezahlt, sie warten, bis der Mindestbetrag erreicht ist. Kurz bevor Stripe sie selbst auszahlen würde (Tag 85 nach dem ältesten fälligen Verkauf), werden sie trotzdem ausgezahlt, abzüglich der Kleinbetragsgebühr. 0 zahlt jeden fälligen Betrag aus.';
$string['payoutsmallfee'] = 'Kleinbetragsgebühr';
$string['payoutsmallfee_desc'] = 'Betrag in Euro, den die Plattform einbehält, wenn eine Auszahlung unter dem Mindestbetrag an Tag 85 erfolgen muss. Er wird per Transfer-Rückbuchung von den Verkäufen des Anbieters zurückgeholt. Ist das Guthaben nicht höher als die Gebühr, wird das ganze Guthaben einbehalten und nichts ausgezahlt.';
$string['planvaliduntil'] = 'Plan gültig bis';
$string['platformaccountid'] = 'Plattform-Zahlungskonto';
$string['platformaccountid_desc'] = 'Zahlungskonto, dessen Stripe-Gateway die Schlüssel der Plattform enthält. Richtet ein Anbieter die Online-Zahlung ein, wird diese Stripe-Konfiguration in sein Zahlungskonto kopiert.';
$string['platformdata'] = 'Plattformdaten';
$string['platformnote'] = 'Verkauft über {$a}';
$string['pluginname'] = 'Marktplatz';
$string['postcode'] = 'PLZ';
$string['privacy:metadata:provider'] = 'Daten der Anbieter des Marktplatzes, verknüpft mit ihrer Kontaktperson.';
$string['privacy:metadata:provider:address'] = 'Postanschrift des Anbieters.';
$string['privacy:metadata:provider:email'] = 'E-Mail-Adresse des Anbieters.';
$string['privacy:metadata:provider:legalname'] = 'Rechtlicher Name des Anbieters.';
$string['privacy:metadata:provider:userid'] = 'Kontaktperson des Anbieters.';
$string['privacy:metadata:provider:vatid'] = 'USt-ID des Anbieters.';
$string['privacy:metadata:settlemententry'] = 'Geldbewegungen der Abrechnungen mit den Anbietern.';
$string['privacy:metadata:settlemententry:usermodified'] = 'Person, die eine manuelle Korrektur erfasst hat. Automatische Einträge speichern keine Person.';
$string['privacy:metadata:taxdata'] = 'Steuerdaten der Anbieter für die DAC7-Meldung.';
$string['privacy:metadata:taxdata:dateofbirth'] = 'Geburtsdatum (verschlüsselt gespeichert).';
$string['privacy:metadata:taxdata:registrationnumber'] = 'Firmenbuch- bzw. Handelsregisternummer.';
$string['privacy:metadata:taxdata:tin'] = 'Steuer-Identifikationsnummer (verschlüsselt gespeichert).';
$string['processingfixed'] = 'Zahlungsabwicklung pro Artikel';
$string['processingfixed_desc'] = 'Betrag in Euro (z. B. 0.25), den die Plattform bei Online-Zahlungen über Stripe Express pro verkauftem Artikel zusätzlich zur Provision für die Zahlungsabwicklung einbehält. Anders als die Provision wird er bei einer Erstattung an Kunden nicht zurückgegeben, weil auch Stripe seine Gebühr behält.';
$string['processingpct'] = 'Zahlungsabwicklung in Prozent';
$string['processingpct_desc'] = 'Prozentsatz vom bezahlten Preis, den die Plattform bei Online-Zahlungen über Stripe Express zusätzlich zur Provision für die Zahlungsabwicklung einbehält. Wird bei Erstattungen nicht zurückgegeben. Provision und Zahlungsabwicklung zusammen sind nie höher als der Preis eines Artikels.';
$string['providercourse'] = 'Anbieterkurs';
$string['providerdata'] = 'Anbieterdaten';
$string['providerrole'] = 'Anbieter';
$string['providerrole_desc'] = 'Trainer/in im eigenen Anbieterkurs, die zusätzlich Anbieterdaten, Online-Zahlung und Gutscheine verwaltet. Vom Marktplatz-Plugin angelegt.';
$string['providers'] = 'Anbieter';
$string['reason_account'] = 'Zahlungskonto fehlt oder ist deaktiviert';
$string['reason_debt'] = 'überfällige Schulden';
$string['reason_gateway'] = 'keine Zahlungsart aktiviert';
$string['reason_notactive'] = 'nicht aktiv';
$string['reason_plan'] = 'Plan abgelaufen';
$string['reason_stripe'] = 'Stripe-Konto nicht bereit';
$string['reason_terms'] = 'Anbieterbedingungen nicht akzeptiert (Seite „Online-Zahlung“)';
$string['registrationnumber'] = 'Firmenbuch- bzw. Handelsregisternummer';
$string['requirement_bankaccount'] = 'Bankkonto für Auszahlungen';
$string['requirement_businessprofile'] = 'Website und Beschreibung Ihrer Tätigkeit';
$string['requirement_company'] = 'Firmendaten (Name, Adresse, Steuer- oder Firmenbuchnummer)';
$string['requirement_document'] = 'Ausweis- oder Nachweisdokument';
$string['requirement_other'] = 'Weitere Angaben';
$string['requirement_personal'] = 'Ihre persönlichen Angaben (Name, Geburtsdatum, Adresse)';
$string['requirement_persons'] = 'Personen im Unternehmen (Vertretung, Geschäftsführung, Eigentümer)';
$string['requirement_terms'] = 'Stripe-Bedingungen akzeptieren';
$string['settings'] = 'Einstellungen';
$string['statement'] = 'Abrechnung';
$string['statement_col_amount'] = 'Betrag';
$string['statement_col_commission'] = 'Provision';
$string['statement_col_date'] = 'Datum';
$string['statement_col_discount'] = 'Rabatt';
$string['statement_col_duedate'] = 'Fällig am';
$string['statement_col_fee'] = 'Gebühr';
$string['statement_col_item'] = 'Artikel';
$string['statement_col_mode'] = 'Zahlung';
$string['statement_col_payoutstatus'] = 'Status';
$string['statement_col_price'] = 'Preis';
$string['statement_col_refunded'] = 'Erstattet';
$string['statement_col_share'] = 'Ihr Anteil';
$string['statement_col_source'] = 'Ausgezahlt von';
$string['statement_col_state'] = 'Status';
$string['statement_due'] = 'Fällig';
$string['statement_due_help'] = 'Kommt mit der nächsten Auszahlung, sobald die Mindestauszahlung erreicht ist.';
$string['statement_fees'] = 'Gebühren';
$string['statement_fees_help'] = 'Provision und Kleinbetragsgebühren.';
$string['statement_intro'] = 'Ihre Verkäufe und Auszahlungen auf der Plattform. Online-Zahlungen gehen auf Ihr Stripe-Konto und werden nach dem Fälligkeitsdatum (Ende der Stornofrist) auf Ihr Bankkonto ausgezahlt. Zahlungen vor Ort oder an Ihren eigenen Zahlungsanbieter haben Sie bereits erhalten.';
$string['statement_mode_direct'] = 'Direkt';
$string['statement_mode_express'] = 'Online';
$string['statement_nopayouts'] = 'Noch keine Auszahlungen.';
$string['statement_nosales'] = 'Noch keine Verkäufe.';
$string['statement_notdue'] = 'Noch nicht fällig';
$string['statement_notdue_help'] = 'Online-Zahlungen vor Ende der Stornofrist.';
$string['statement_open'] = 'Öffnen';
$string['statement_paidout'] = 'Ausgezahlt';
$string['statement_paidout_help'] = 'Auf Ihr Bankkonto überwiesen.';
$string['statement_payout_failed'] = 'Fehlgeschlagen, wird wiederholt';
$string['statement_payout_paid'] = 'Bezahlt';
$string['statement_payout_pending'] = 'Läuft';
$string['statement_payouts'] = 'Auszahlungen';
$string['statement_sales'] = 'Verkäufe';
$string['statement_source_release'] = 'Plattform';
$string['statement_source_stripe_auto'] = 'Stripe (automatisch)';
$string['statement_state_direct'] = 'Direkt an Sie bezahlt';
$string['statement_state_due'] = 'Fällig';
$string['statement_state_notdue'] = 'Noch nicht fällig';
$string['statement_state_paidout'] = 'Ausgezahlt';
$string['statement_state_paying'] = 'Auszahlung läuft';
$string['status'] = 'Status';
$string['status_active'] = 'Aktiv';
$string['status_closed'] = 'Geschlossen';
$string['status_draft'] = 'Entwurf';
$string['status_suspended'] = 'Gesperrt';
$string['street'] = 'Straße und Hausnummer';
$string['stripeinfoneeded_body'] = 'Stripe braucht weitere Angaben, bevor Ihre Kundinnen und Kunden online bezahlen können: {$a}. Bitte öffnen Sie „Online-Zahlung“ in Ihrem Kurs und setzen Sie bei Stripe fort.';
$string['stripeinfoneeded_subject'] = 'Stripe braucht weitere Angaben von Ihnen';
$string['suspendedreason'] = 'Grund der Sperre';
$string['taskrefreshonboarding'] = 'Stripe-Status noch nicht bereiter Anbieter abgleichen';
$string['taskreleasepayouts'] = 'Fällige Anbieteranteile auszahlen';
$string['taxdata'] = 'Steuerdaten (DAC7)';
$string['taxdata_hint'] = 'Gespeicherte Werte werden nicht angezeigt. Ein leeres Feld behält den gespeicherten Wert.';
$string['terms_accept'] = 'Bedingungen akzeptieren';
$string['terms_accepted'] = 'Sie haben Version {$a->version} der Anbieterbedingungen am {$a->date} akzeptiert.';
$string['terms_agree'] = 'Ich habe die Anbieterbedingungen gelesen und akzeptiere sie.';
$string['terms_heading'] = 'Anbieterbedingungen';
$string['terms_new'] = 'Die Anbieterbedingungen haben sich geändert (Version {$a}). Bitte lesen und akzeptieren Sie sie. Bis dahin können Ihre Angebote nicht gebucht werden.';
$string['terms_notext'] = 'Der Text der Anbieterbedingungen fehlt. Bitte wenden Sie sich an die Plattform.';
$string['terms_required'] = 'Bitte akzeptieren Sie die Anbieterbedingungen, bevor Sie auf der Plattform verkaufen. Bis dahin können Ihre Angebote nicht gebucht werden.';
$string['termstext'] = 'Text der Anbieterbedingungen';
$string['termstext_desc'] = 'Wird Anbietern auf der Seite „Online-Zahlung“ angezeigt; dort akzeptieren sie ihn per Häkchen. Für Deutsch und Englisch Mehrsprachen-Tags verwenden (<code>&lt;span lang="de" class="multilang"&gt;…&lt;/span&gt;</code>) und den Filter „Mehrsprachiger Inhalt“ aktivieren. Nach einer Textänderung die Version erhöhen, damit Anbieter neu akzeptieren.';
$string['termsversion'] = 'Aktuelle Version der Anbieterbedingungen';
$string['termsversion_desc'] = 'Anbieter müssen diese Version akzeptiert haben, um zu verkaufen. Bei Änderungen erhöhen: Änderung 30 Tage vorher per E-Mail ankündigen und die Version am Stichtag umstellen. Leer lassen, solange es keine Anbieterbedingungen gibt.';
$string['tin'] = 'Steuer-Identifikationsnummer (TIN)';
$string['tincountry'] = 'Ausstellungsland der TIN';
$string['vatdata'] = 'Umsatzsteuer';
$string['vatid'] = 'USt-ID';
$string['vatnote'] = 'Steuerhinweis auf Belegen';
$string['vatnote_help'] = 'Rechtlicher Text auf Belegen, z. B. für die Kleinunternehmerregelung.';
$string['vatstatus'] = 'Umsatzsteuerstatus';
$string['vatstatus_notregistered'] = 'Nicht umsatzsteuerlich registriert';
$string['vatstatus_smallbusiness'] = 'Kleinunternehmerregelung';
$string['vatstatus_standard'] = 'Umsatzsteuerpflichtig';
