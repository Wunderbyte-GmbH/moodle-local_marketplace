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
$string['businesstype_company'] = 'Company or association (GmbH, OG, KG, association …)';
$string['businesstype_help'] = 'Decides which data Stripe asks for when online payment is set up. A registered sole proprietorship (e.U.) counts as an individual at Stripe, even with a company register number. Choose "Company or association" only for GmbH, OG, KG, AG, associations and the like. Once the Stripe account exists, the choice cannot be changed there.';
$string['businesstype_individual'] = 'Individual or sole proprietorship (e.g. e.U.)';
$string['cansell'] = 'Can sell';
$string['city'] = 'City';
$string['commissionfixed'] = 'Fixed commission per item';
$string['commissionfixed_desc'] = 'Amount in the platform currency (e.g. 0.50) retained per sold item on online payments through Stripe Express, in addition to the percentage. The commission of an item never exceeds its price. Replaced by the plans of the providers later.';
$string['commissionpct'] = 'Commission in percent';
$string['commissionpct_desc'] = 'Percentage of the price paid (after discounts, including tax) retained by the platform on online payments through Stripe Express. The platform booking fee always goes to the platform in full. Replaced by the plans of the providers later.';
$string['contactuser'] = 'Contact person';
$string['costcenter'] = 'Cost center';
$string['costcenter_help'] = 'Cost center of all offers of the provider. It decides the invoice number sequence and the coupons of the provider. Leave empty to derive it from the course short name.';
$string['coupons'] = 'Coupons';
$string['dateofbirth'] = 'Date of birth';
$string['debtthreshold'] = 'Debt threshold';
$string['debtthreshold_desc'] = 'Providers with overdue debt above this amount cannot sell.';
$string['error:color'] = 'Please enter a colour like #1a7f64.';
$string['error:countrynoteea'] = 'Online payment through Stripe is available to providers from EU and EEA countries. Please check the country in your provider data.';
$string['error:dateformat'] = 'Please enter the date as YYYY-MM-DD.';
$string['error:noemail'] = 'Please enter an e-mail address in your provider data first.';
$string['error:noexpressaccount'] = 'There is no Stripe account for this provider yet.';
$string['error:noplatformaccount'] = 'Online payment is not set up on this platform yet (no platform payment account with Stripe keys). Please contact the platform.';
$string['error:noprovider'] = 'This course belongs to no provider.';
$string['error:noterms'] = 'There are no provider terms to accept.';
$string['error:provideralreadyexists'] = 'The course {$a} already belongs to a provider.';
$string['error:soleproprietorship'] = 'A sole proprietorship (e.U.) is an individual at Stripe. Choose "Individual or sole proprietorship".';
$string['error:stripe'] = 'Stripe could not complete the request: {$a}';
$string['error:termsnotchecked'] = 'Please tick the box to accept the provider terms.';
$string['error:valueinuse'] = 'This value is already used by another provider.';
$string['event_provideronboarded'] = 'Provider completed Stripe onboarding';
$string['event_termsaccepted'] = 'Provider terms accepted';
$string['invoiceprefix'] = 'Invoice number prefix';
$string['invoiceprefix_help'] = 'Prefix of the invoice numbers of the provider, e.g. YA-. Each provider has its own gapless sequence. Leave empty to derive it from the course short name.';
$string['invoicestart'] = 'First invoice number';
$string['legaldata'] = 'Legal data';
$string['legalform'] = 'Legal form';
$string['legalname'] = 'Legal name';
$string['marketplace:manageall'] = 'Manage all providers of the marketplace';
$string['marketplace:manageprovider'] = 'Manage the own provider data';
$string['marketplace:viewtaxdata'] = 'View DAC7 tax data of providers';
$string['messageprovider:payoutfailed'] = 'A payout to a provider failed';
$string['messageprovider:stripeinfoneeded'] = 'Stripe needs more data from a provider';
$string['noproviders'] = 'There are no providers yet.';
$string['notpurchasable_reasons'] = 'Currently not bookable: {$a}. Only people who manage the provider see this reason.';
$string['onboarding_continue'] = 'Continue at Stripe';
$string['onboarding_dashboard'] = 'Open Stripe dashboard';
$string['onboarding_disconnect'] = 'Switch online payment off';
$string['onboarding_disconnected'] = 'Online payment is switched off. Money already in your Stripe account stays there and is paid out as planned.';
$string['onboarding_eurnotice'] = 'Payments are made in euro. If your bank account is not in euro, Stripe converts the payouts at your cost.';
$string['onboarding_intro'] = 'With a Stripe account your customers can pay online by card and other online payment methods. The step is optional: offers with on-site payment work without it. Stripe asks for your business and bank details on its own pages.';
$string['onboarding_noplatform_admin'] = 'Online payment cannot be set up yet: no platform payment account with Stripe keys is chosen. Choose it in the <a href="{$a}">marketplace settings</a> (Platform payment account).';
$string['onboarding_reconnect'] = 'Switch online payment on again';
$string['onboarding_requirements'] = 'Stripe still needs:';
$string['onboarding_start'] = 'Set up online payment with Stripe';
$string['onboarding_state_disconnected'] = 'Online payment is switched off.';
$string['onboarding_state_notstarted'] = 'Online payment is not set up yet.';
$string['onboarding_state_pending'] = 'Stripe needs more data before online payment works.';
$string['onboarding_state_ready'] = 'Online payment works.';
$string['onlinepayment'] = 'Online payment';
$string['payoutfailed_body'] = 'The payout of {$a->amount} to {$a->provider} failed: {$a->error}. The amount stays due and is paid out again in the next run; if the error stays, check the provider\'s Stripe account and bank details.';
$string['payoutfailed_subject'] = 'Payout to {$a->provider} failed';
$string['payoutminimum'] = 'Minimum payout';
$string['payoutminimum_desc'] = 'Amount in euro. Due provider shares below this amount are not paid out; they wait until the minimum is reached. Shortly before Stripe would pay them out by itself (day 85 after the oldest due sale), they are paid out anyway, minus the small-payout fee. 0 pays out every due amount.';
$string['payoutsmallfee'] = 'Small-payout fee';
$string['payoutsmallfee_desc'] = 'Amount in euro retained by the platform when a payout below the minimum has to go out on day 85. It is taken back from the provider\'s sales by a transfer reversal. If the balance is not higher than the fee, the whole balance is retained and nothing is paid out.';
$string['planvaliduntil'] = 'Plan valid until';
$string['platformaccountid'] = 'Platform payment account';
$string['platformaccountid_desc'] = 'Payment account whose Stripe gateway holds the platform keys. When a provider sets up online payment, this Stripe configuration is copied to the payment account of the provider.';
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
$string['privacy:metadata:settlemententry'] = 'Money movements of the provider settlements.';
$string['privacy:metadata:settlemententry:usermodified'] = 'Person who recorded a manual correction. Automatic entries store no person.';
$string['privacy:metadata:taxdata'] = 'Tax data of providers required for DAC7 reporting.';
$string['privacy:metadata:taxdata:dateofbirth'] = 'Date of birth (stored encrypted).';
$string['privacy:metadata:taxdata:registrationnumber'] = 'Business registration number.';
$string['privacy:metadata:taxdata:tin'] = 'Tax identification number (stored encrypted).';
$string['processingfixed'] = 'Payment processing per item';
$string['processingfixed_desc'] = 'Amount in euro (e.g. 0.25) retained per sold item on online payments through Stripe Express for the payment processing, in addition to the commission. Unlike the commission it is not returned when a customer gets a refund, because Stripe keeps its fee too.';
$string['processingpct'] = 'Payment processing in percent';
$string['processingpct_desc'] = 'Percentage of the price paid retained on online payments through Stripe Express for the payment processing, in addition to the commission. Not returned on refunds. Commission and payment processing together never exceed the price of an item.';
$string['providercourse'] = 'Provider course';
$string['providerdata'] = 'Provider data';
$string['providerrole'] = 'Provider';
$string['providerrole_desc'] = 'Teacher in the own provider course who also manages the provider data, online payment and coupons. Created by the marketplace plugin.';
$string['providers'] = 'Providers';
$string['reason_account'] = 'payment account missing or disabled';
$string['reason_debt'] = 'overdue debt';
$string['reason_gateway'] = 'no payment method enabled';
$string['reason_notactive'] = 'not active';
$string['reason_plan'] = 'plan expired';
$string['reason_stripe'] = 'Stripe account not ready';
$string['reason_terms'] = 'provider terms not accepted (page "Online payment")';
$string['registrationnumber'] = 'Business registration number';
$string['requirement_bankaccount'] = 'Bank account for payouts';
$string['requirement_businessprofile'] = 'Website and description of your business';
$string['requirement_company'] = 'Company details (name, address, tax or register number)';
$string['requirement_document'] = 'Identity document or proof';
$string['requirement_other'] = 'Further details';
$string['requirement_personal'] = 'Your personal details (name, date of birth, address)';
$string['requirement_persons'] = 'People in your company (representative, directors, owners)';
$string['requirement_terms'] = 'Accept the Stripe terms';
$string['settings'] = 'Settings';
$string['statement'] = 'Statement';
$string['statement_col_amount'] = 'Amount';
$string['statement_col_commission'] = 'Commission';
$string['statement_col_date'] = 'Date';
$string['statement_col_discount'] = 'Discount';
$string['statement_col_duedate'] = 'Due on';
$string['statement_col_fee'] = 'Fee';
$string['statement_col_item'] = 'Item';
$string['statement_col_mode'] = 'Payment';
$string['statement_col_payoutstatus'] = 'Status';
$string['statement_col_price'] = 'Price';
$string['statement_col_refunded'] = 'Refunded';
$string['statement_col_share'] = 'Your share';
$string['statement_col_source'] = 'Paid out by';
$string['statement_col_state'] = 'Status';
$string['statement_due'] = 'Due';
$string['statement_due_help'] = 'Paid out with the next payout, once the minimum payout is reached.';
$string['statement_fees'] = 'Fees';
$string['statement_fees_help'] = 'Commission and small-payout fees.';
$string['statement_intro'] = 'Your sales and payouts on the platform. Online payments go to your Stripe account and are paid out to your bank after their due date (end of the cancellation period). Payments on site or to your own payment provider are already with you.';
$string['statement_mode_direct'] = 'Direct';
$string['statement_mode_express'] = 'Online';
$string['statement_nopayouts'] = 'No payouts yet.';
$string['statement_nosales'] = 'No sales yet.';
$string['statement_notdue'] = 'Not due yet';
$string['statement_notdue_help'] = 'Online payments before the end of the cancellation period.';
$string['statement_open'] = 'Open';
$string['statement_paidout'] = 'Paid out';
$string['statement_paidout_help'] = 'Sent to your bank account.';
$string['statement_payout_failed'] = 'Failed, will be retried';
$string['statement_payout_paid'] = 'Paid';
$string['statement_payout_pending'] = 'In progress';
$string['statement_payouts'] = 'Payouts';
$string['statement_sales'] = 'Sales';
$string['statement_source_release'] = 'Platform';
$string['statement_source_stripe_auto'] = 'Stripe (automatic)';
$string['statement_state_direct'] = 'Paid to you directly';
$string['statement_state_due'] = 'Due';
$string['statement_state_notdue'] = 'Not due yet';
$string['statement_state_paidout'] = 'Paid out';
$string['statement_state_paying'] = 'Payout in progress';
$string['status'] = 'Status';
$string['status_active'] = 'Active';
$string['status_closed'] = 'Closed';
$string['status_draft'] = 'Draft';
$string['status_suspended'] = 'Suspended';
$string['street'] = 'Street and number';
$string['stripeinfoneeded_body'] = 'Stripe needs more data before your customers can pay online: {$a}. Please open "Online payment" in your course and continue at Stripe.';
$string['stripeinfoneeded_subject'] = 'Stripe needs more data from you';
$string['suspendedreason'] = 'Reason for suspension';
$string['taskrefreshonboarding'] = 'Read the Stripe status of providers not ready yet';
$string['taskreleasepayouts'] = 'Pay out due provider shares';
$string['taxdata'] = 'Tax data (DAC7)';
$string['taxdata_hint'] = 'Stored values are not shown. Leave a field empty to keep the stored value.';
$string['terms_accept'] = 'Accept terms';
$string['terms_accepted'] = 'You accepted version {$a->version} of the provider terms on {$a->date}.';
$string['terms_agree'] = 'I have read the provider terms and accept them.';
$string['terms_heading'] = 'Provider terms';
$string['terms_new'] = 'The provider terms have changed (version {$a}). Please read and accept them. Until then your offers cannot be booked.';
$string['terms_notext'] = 'The text of the provider terms is missing. Please contact the platform.';
$string['terms_required'] = 'Please accept the provider terms before you sell on the platform. Until then your offers cannot be booked.';
$string['termstext'] = 'Text of the provider terms';
$string['termstext_desc'] = 'Shown to providers on the page "Online payment", where they tick a box to accept it. For German and English use multilang tags (<code>&lt;span lang="de" class="multilang"&gt;…&lt;/span&gt;</code>) with the filter "Multi-language content" enabled. After changing the text raise the version, so providers accept again.';
$string['termsversion'] = 'Current version of the provider terms';
$string['termsversion_desc'] = 'Providers must have accepted this version to sell. Raise it when the terms change: announce the change by e-mail 30 days ahead and switch the version on the effective date. Leave empty while there are no provider terms.';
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
