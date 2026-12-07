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
 * English language strings for local_marketplace.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['addprovider'] = 'Add provider';
$string['brandcolor'] = 'Brand colour (e.g. #1a7f64)';
$string['businesstype'] = 'Business type';
$string['businesstype_company'] = 'Company';
$string['businesstype_individual'] = 'Individual';
$string['cansell'] = 'Can sell';
$string['city'] = 'City';
$string['contactuser'] = 'Contact person';
$string['costcenter'] = 'Cost center';
$string['costcenter_help'] = 'Cost center of all offers of the provider. It decides the invoice number sequence and the coupons of the provider. Leave empty to derive it from the course short name.';
$string['coupons'] = 'Coupons';
$string['dateofbirth'] = 'Date of birth';
$string['debtthreshold'] = 'Debt threshold';
$string['debtthreshold_desc'] = 'Providers with overdue debt above this amount cannot sell.';
$string['error:color'] = 'Please enter a colour like #1a7f64.';
$string['error:dateformat'] = 'Please enter the date as YYYY-MM-DD.';
$string['error:noprovider'] = 'This course belongs to no provider.';
$string['error:provideralreadyexists'] = 'The course {$a} already belongs to a provider.';
$string['error:valueinuse'] = 'This value is already used by another provider.';
$string['invoiceprefix'] = 'Invoice number prefix';
$string['invoiceprefix_help'] = 'Prefix of the invoice numbers of the provider, e.g. YA-. Each provider has its own gapless sequence. Leave empty to derive it from the course short name.';
$string['invoicestart'] = 'First invoice number';
$string['legaldata'] = 'Legal data';
$string['legalform'] = 'Legal form';
$string['legalname'] = 'Legal name';
$string['marketplace:manageall'] = 'Manage all providers of the marketplace';
$string['marketplace:manageprovider'] = 'Manage the own provider data';
$string['marketplace:viewtaxdata'] = 'View DAC7 tax data of providers';
$string['noproviders'] = 'There are no providers yet.';
$string['planvaliduntil'] = 'Plan valid until';
$string['platformdata'] = 'Platform data';
$string['platformnote'] = 'Sold via {$a}';
$string['pluginname'] = 'Marketplace';
$string['postcode'] = 'Postcode';
$string['privacy:metadata:provider'] = 'Data of marketplace providers, linked to their contact person.';
$string['privacy:metadata:provider:address'] = 'Postal address of the provider.';
$string['privacy:metadata:provider:email'] = 'E-mail address of the provider.';
$string['privacy:metadata:provider:legalname'] = 'Legal name of the provider.';
$string['privacy:metadata:provider:userid'] = 'Contact person of the provider.';
$string['privacy:metadata:provider:vatid'] = 'VAT ID of the provider.';
$string['privacy:metadata:taxdata'] = 'Tax data of providers required for DAC7 reporting.';
$string['privacy:metadata:taxdata:dateofbirth'] = 'Date of birth (stored encrypted).';
$string['privacy:metadata:taxdata:registrationnumber'] = 'Business registration number.';
$string['privacy:metadata:taxdata:tin'] = 'Tax identification number (stored encrypted).';
$string['providercourse'] = 'Provider course';
$string['providerdata'] = 'Provider data';
$string['providers'] = 'Providers';
$string['reason_account'] = 'payment account missing or disabled';
$string['reason_debt'] = 'overdue debt';
$string['reason_gateway'] = 'no payment method enabled';
$string['reason_notactive'] = 'not active';
$string['reason_plan'] = 'plan expired';
$string['reason_stripe'] = 'Stripe account not ready';
$string['reason_terms'] = 'terms not accepted';
$string['registrationnumber'] = 'Business registration number';
$string['settings'] = 'Settings';
$string['status'] = 'Status';
$string['status_active'] = 'Active';
$string['status_closed'] = 'Closed';
$string['status_draft'] = 'Draft';
$string['status_suspended'] = 'Suspended';
$string['street'] = 'Street and number';
$string['suspendedreason'] = 'Reason for suspension';
$string['taxdata'] = 'Tax data (DAC7)';
$string['taxdata_hint'] = 'Stored values are not shown. Leave a field empty to keep the stored value.';
$string['termsversion'] = 'Current version of the provider terms';
$string['termsversion_desc'] = 'Providers must have accepted this version to sell. Leave empty while there are no provider terms.';
$string['tin'] = 'Tax identification number (TIN)';
$string['tincountry'] = 'Country that issued the TIN';
$string['vatdata'] = 'VAT';
$string['vatid'] = 'VAT ID';
$string['vatnote'] = 'VAT note on receipts';
$string['vatnote_help'] = 'Legal text printed on receipts, e.g. for the small business exemption.';
$string['vatstatus'] = 'VAT status';
$string['vatstatus_notregistered'] = 'Not registered for VAT';
$string['vatstatus_smallbusiness'] = 'Small business exemption';
$string['vatstatus_standard'] = 'Charges VAT';
