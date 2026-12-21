# sofabooking marketplace payments – implemented architecture

Status 2026-12-15 (after #2651 disputes). Epic #2627; decisions in ADR 0001 (`local/shopping_cart/docs/adr/0001-sofabooking-marketplace-payments.md`).

```mermaid
flowchart LR
    booking["mod_booking<br/>booking options<br/>option form passes context (#2633)<br/>hooks option_purchasable (#2642), option_cancel_refund (#2650)<br/>event canceluntil_changed (#2640)"]
    cart["local_shopping_cart<br/>seller key #2633 · credits off #2636<br/>invoice numbers #2634 · coupons #2638<br/>tax per seller #2635<br/>refunds via gateway #2637<br/>hook purchase_cancellable #2651"]
    market["local_marketplace<br/>providers, DAC7, can sell #2644<br/>Express onboarding #2646<br/>commission + settlements #2648<br/>payout release #2649 · debts #2650<br/>disputes #2651<br/>provider role + auto-enrolment, blocks options #2642"]
    paygw["paygw_stripe (Wunderbyte fork)<br/>hook checkout_session_params"]
    connect["local_stripeconnect<br/>checkout #2629 · webhooks #2630<br/>refunds #2631 (fee refund as amount) · Express + payouts #2632<br/>admin view #2814"]
    stripe(["Stripe<br/>no test account yet"])

    booking -- "items" --> cart
    cart -- "9 seller hooks" --> market
    cart -- "payment (get_payable)" --> paygw
    paygw -- "checkout session" --> stripe
    connect -- "destination charge + fee" --> paygw
    stripe -. "webhooks (simulated only)" .-> connect
    market -- "onboarding, mode, Express status" --> connect
    connect -- "account.updated" --> market

    connect -- "application_fee (commission)" --> market
    cart -- "checkout_completed → settlement" --> market
    market -- "option_purchasable (#2642)" --> booking
    booking -- "canceluntil_changed (#2640) → due dates" --> market
    market -- "release_payouts (#2649)" --> connect
    cart -- "gateway_refund hook (#2637)" --> connect
    connect -- "payout.paid / failed" --> market
    connect -- "dispute_created / closed (#2651)" --> market
    market -- "reverse_transfer, retransfer (#2651)" --> connect
    cart -- "purchase_cancellable (#2651)" --> connect

    classDef done fill:#e6f6ee,stroke:#00a05a,stroke-width:2px,color:#111
    classDef wait fill:#fff6db,stroke:#ffb400,stroke-width:2px,color:#111
    classDef ext fill:#ffffff,stroke:#8a929c,stroke-dasharray:5 5,color:#111
    class cart,market,paygw done
    class connect wait
    class booking,stripe ext
```

Solid: built and tested. Yellow: built, tested only against simulated Stripe answers. Dashed: missing, with the
ticket that builds it. Commission comes from two marketplace settings (percent + fixed per item) until plans (#2647).

## Tickets

| State | Tickets |
|---|---|
| Done | #2629, #2630, #2632, #2633, #2634, #2635, #2636, #2638, #2644; #2646, #2648 and #2642 code (acceptance in #2905); contact person auto-enrolment; #2640; #2649 code incl. minimum payout, day-85 payout and small-payout fee (payout tested in #2905, fee not); #2658 provider terms as settings + mandatory tick at onboarding (legal text pending); #2652 basic statement page (read only); #2905 sandbox: onboarding, checkout, settlement, refund incl. partial fee refund (#2631, #2637) tested, ledger `accountid` fix, onboarding status from the webhook's source + hourly task `refresh_onboarding`, Stripe requirements as readable topics (`requirement_topics`), Checkout item name from the cart (hook `paygw_stripe\hook\purchase_description`, answered by `local_shopping_cart\local\purchase_name`), promotion codes off in mode express, e.U. as individual (form check) |
| Almost done | #2814 (Moodle 5.3 port) |
| Sandbox test (#2905) | payout and taking back a manual debt passed 2026-12-14 (sale 100.00, debt 30.00, payout 62.19). Not tested there: debt from an external refund, small-payout fee, failed payout. Found while preparing it: Stripe makes the transfer after `checkout.session.completed`, so its id was missing; `transfer_reverser::transferid()` reads it when needed |
| Done | #2650 part 1+2 (refunds in settlements, netting in the payout, option cancellation refunds every buyer in full, by admins and by providers for own options: hook `mod_booking\hook\option_cancel_refund` replaces the cart's fee dialog, role "Provider" got `mod/booking:cancelownoption`); cancellation and option cancellation by the provider tested in the sandbox 2026-12-14; refunds survive a lost checkout webhook; part 3 debts: tables `local_marketplace_debt` + `_debt_payment`, `debt_service`, `debt_recovery` (called by `payout_release` before each payout), task `remind_debts`, page `debts.php`; payout with debt recovery tested in the sandbox 2026-12-14 |
| Done (code) | #2651 disputes: table `local_marketplace_dispute`, `dispute_service` (reclaim with `reverse_transfer` on `dispute_created`, the rest as debt `reversal_failed`; won: `retransfer` + open debt waived + debt `dispute_fee`; lost: debt `dispute_lost` like a full refund under the plan + fees), `dispute_notifier`, settlements `disputed` (never paid out), page `disputes.php` (provider: evidence upload + fee tick until Stripe deadline − 3 days; admin: evidence download), settings `disputefeerecharge` (pending legal counsel, #2658) and `disputecontestfee`, retries in `release_payouts` (alert after 3), cancellation blocked by hook `local_shopping_cart\hook\purchase_cancellable`; events carry `duedate` and `fee`. Not tested in the Stripe sandbox yet |
| Later | #2653, #2645, #2647, #2660, #2654, #2909, #2910, #2899; after MVP #2639, #2659 |

## Visible on a dev site

- Site administration → Plugins → Local plugins → Marketplace → Providers (#2644)
- Provider course → More → Provider data / Coupons (#2644, #2638; needs `local/marketplace:manageprovider`)
- Provider course → More → Statement: totals, sales and payouts, read only; admins via the provider list (#2652)
- Site administration → Plugins → Local plugins → Marketplace → Debts (`/local/marketplace/debts.php`): enter, mark as
  paid, waive (`local/marketplace:writeoffdebt`, site admins only); column "Debts" in the provider list; tile and table
  on the provider's statement; settings `debtthreshold` (50 EUR) and `debtdays` (30) (#2650)
- Provider course → More → Online payment: provider terms box with mandatory tick, shown once a terms version is set (#2658)
- Site administration → Plugins → Local plugins → Marketplace → Disputes (`/local/marketplace/disputes.php`): all
  disputes, evidence and note of a contest request, money moved, last error (#2651); settings `disputefeerecharge`,
  `disputecontestfee`
- Provider course → More → Disputes: list, "Contest" with evidence upload and fee tick; statement state "Disputed" (#2651)
- Site administration → Plugins → Local plugins → Stripe Connect accounts (#2814)
- Provider course → More → Online payment (#2646); platform payment account in the marketplace settings
- Marketplace settings: commission in percent and fixed commission per item (#2648); payment processing in percent
  and per item (#2631, kept on refunds); minimum payout and small-payout fee (#2649); settlements and payouts shown on the statement page (#2652)
- Shopping cart settings: `requireitemaccount` (#2633), `disablecredits` (#2636), `invoicenumbercostcenters` (#2634),
  tax categories on site / online (#2635)
- Course role "Provider" (`marketplaceprovider`), created by the plugin install/upgrade; the contact person is enrolled
  with it when the provider is saved (manual enrolment, former contact only loses the role)
- Booking option form: payment account read-only for providers (#2633)
- Booking options of providers who can't sell: "Currently not bookable" instead of the button; people who manage the
  provider also see the reason (#2642)
- Shopping cart → Open refunds (`/local/shopping_cart/refunds.php`, cashiers): refunds to confirm as paid back
  outside the cart or to retry (#2637)
- Receipt template placeholders: `[[seller_name]]`, `[[seller_address]]`, `[[tax_note]]`, `[[original_invoice_number]]` …

Stripe sandbox: onboarding, payment, settlement and refund work (#2905); payout and taking back a manual debt work too; a debt from an external refund, the small-payout fee and a failed payout and disputes (#2651) are not tested there yet.
