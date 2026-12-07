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
$string['businesstype_company'] = 'Unternehmen';
$string['businesstype_individual'] = 'Einzelperson';
$string['cansell'] = 'Darf verkaufen';
$string['city'] = 'Ort';
$string['contactuser'] = 'Kontaktperson';
$string['costcenter'] = 'Kostenstelle';
$string['costcenter_help'] = 'Kostenstelle aller Angebote des Anbieters. Sie bestimmt den Rechnungsnummernkreis und die Gutscheine des Anbieters. Leer lassen, um sie aus dem Kurzname des Kurses abzuleiten.';
$string['coupons'] = 'Gutscheine';
$string['dateofbirth'] = 'Geburtsdatum';
$string['debtthreshold'] = 'Schuldengrenze';
$string['debtthreshold_desc'] = 'Anbieter mit überfälligen Schulden über diesem Betrag dürfen nicht verkaufen.';
$string['error:color'] = 'Bitte eine Farbe wie #1a7f64 eingeben.';
$string['error:dateformat'] = 'Bitte das Datum als JJJJ-MM-TT eingeben.';
$string['error:noprovider'] = 'Dieser Kurs gehört zu keinem Anbieter.';
$string['error:provideralreadyexists'] = 'Der Kurs {$a} gehört bereits zu einem Anbieter.';
$string['error:valueinuse'] = 'Dieser Wert wird bereits von einem anderen Anbieter verwendet.';
$string['invoiceprefix'] = 'Präfix der Rechnungsnummern';
$string['invoiceprefix_help'] = 'Präfix der Rechnungsnummern des Anbieters, z. B. YA-. Jeder Anbieter hat einen eigenen, lückenlosen Nummernkreis. Leer lassen, um es aus dem Kurzname des Kurses abzuleiten.';
$string['invoicestart'] = 'Erste Rechnungsnummer';
$string['legaldata'] = 'Rechtliche Daten';
$string['legalform'] = 'Rechtsform';
$string['legalname'] = 'Rechtlicher Name';
$string['marketplace:manageall'] = 'Alle Anbieter des Marktplatzes verwalten';
$string['marketplace:manageprovider'] = 'Eigene Anbieterdaten verwalten';
$string['marketplace:viewtaxdata'] = 'DAC7-Steuerdaten der Anbieter ansehen';
$string['noproviders'] = 'Es gibt noch keine Anbieter.';
$string['planvaliduntil'] = 'Plan gültig bis';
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
$string['privacy:metadata:taxdata'] = 'Steuerdaten der Anbieter für die DAC7-Meldung.';
$string['privacy:metadata:taxdata:dateofbirth'] = 'Geburtsdatum (verschlüsselt gespeichert).';
$string['privacy:metadata:taxdata:registrationnumber'] = 'Firmenbuch- bzw. Handelsregisternummer.';
$string['privacy:metadata:taxdata:tin'] = 'Steuer-Identifikationsnummer (verschlüsselt gespeichert).';
$string['providercourse'] = 'Anbieterkurs';
$string['providerdata'] = 'Anbieterdaten';
$string['providers'] = 'Anbieter';
$string['reason_account'] = 'Zahlungskonto fehlt oder ist deaktiviert';
$string['reason_debt'] = 'überfällige Schulden';
$string['reason_gateway'] = 'keine Zahlungsart aktiviert';
$string['reason_notactive'] = 'nicht aktiv';
$string['reason_plan'] = 'Plan abgelaufen';
$string['reason_stripe'] = 'Stripe-Konto nicht bereit';
$string['reason_terms'] = 'Bedingungen nicht akzeptiert';
$string['registrationnumber'] = 'Firmenbuch- bzw. Handelsregisternummer';
$string['settings'] = 'Einstellungen';
$string['status'] = 'Status';
$string['status_active'] = 'Aktiv';
$string['status_closed'] = 'Geschlossen';
$string['status_draft'] = 'Entwurf';
$string['status_suspended'] = 'Gesperrt';
$string['street'] = 'Straße und Hausnummer';
$string['suspendedreason'] = 'Grund der Sperre';
$string['taxdata'] = 'Steuerdaten (DAC7)';
$string['taxdata_hint'] = 'Gespeicherte Werte werden nicht angezeigt. Ein leeres Feld behält den gespeicherten Wert.';
$string['termsversion'] = 'Aktuelle Version der Anbieterbedingungen';
$string['termsversion_desc'] = 'Anbieter müssen diese Version akzeptiert haben, um zu verkaufen. Leer lassen, solange es keine Anbieterbedingungen gibt.';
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
