# Creator income and monthly ad-profit distributions

Current beta: Koopo **2.80.7-beta.2**, Wallet **0.14.0-beta.3**. Creator share **40%**, sharing enabled, minimum **$100 USD**. This replaces the earlier $20/manual-review payment model. Production was not changed by this release.

## Member experience

Profile → Wallet shows blog ad-profit income, recorded and pending income for each channel, and totals separated by currency. Recorded income includes historical distributions and is not a spendable Coin balance. Aura and purchased Coins remain separate. Channel sales/memberships retain their existing settlement path; they are not paid a second time by the new ad-profit distributor.

“How you get paid” shows Stripe setup status, Connect/Continue setup, or Manage payout details. Creators do not need a seller role. The existing Dokan Stripe Express account is reused when present; otherwise the creator can start Express onboarding. Account identity always comes from the authenticated member, never a submitted account ID. Setup/return URLs are nonce-bound, and age/account restrictions are checked. Readiness is refreshed on onboarding return; distributions recheck the actual Stripe account before sending.

The existing blog dashboard includes a Wallet link. `[koopo_creator_earnings]` is also available. New authenticated read endpoint: `/wp-json/koopo-wallet/v1/creator-income`; it is private/no-store and ignores other-author selectors.

## Monthly accounting

1. Admin imports a documented monthly publisher revenue pool and reconciles a completed earning month. Direct post evidence is preferred. Optional Google allocations remain labeled; unknown/unassigned revenue cannot close.
2. Approved unpaid creator amounts accumulate at the rate snapshotted on the monthly statement. Below $100, balances carry forward. No withdrawal request is involved.
3. The scheduler reserves an eligible balance into a durable distribution record, once per creator/calendar month. Pending/processing/recovery amounts stay reserved. New earnings cannot cause a second distribution for that month.
4. A ready Stripe recipient can receive the reserved amount through an idempotent platform transfer. Amount, currency, destination, mode, transfer group and distribution reference must match before accounting is marked distributed.
5. A transfer timeout, interrupted process or mismatched response requires reconciliation; the system does not blindly send again after Stripe's idempotency-retention window. A completed transfer cannot be sent twice.

“Distributed” means transferred to the connected Stripe balance, not proof of a completed bank payout. Bank arrival follows that account's Stripe schedule. Bank-payout/reversal acceptance and funded provider execution require separate validation before live release.

## Execution and scheduling

**Both test and live sending remain disabled on beta. No real payouts were sent.** The product displays this preview state. `KOOPO_CREATOR_DISTRIBUTIONS_EXECUTE_TEST` and `KOOPO_CREATOR_DISTRIBUTIONS_EXECUTE_LIVE` are not enabled by this release. The scheduler can prepare reservations without sending funds.

Beta disables ordinary WP-Cron. An hourly job at minute 7 on `deploy@2.24.217.152` invokes a fresh HMAC-signed POST to `/wp-json/koopo/v1/internal/creator-distributions/tick`. It uses the existing beta Ads container's signing key without copying Stripe secrets. A site-bound body and five-minute timestamp window are required. Invalid signatures fail closed. A lock prevents concurrent scheduled runner instances. Existing VPS cron jobs were preserved.

Runner directory: `/home/deploy/.local/share/koopo-creator-distributions-beta/`. The original crontab is stored privately as `before.crontab`; remove only the managed creator job during rollback so later unrelated jobs are preserved. The fallback WordPress hook is `koopo_creator_monthly_distributions`.

## Evidence and rollout

- 24 isolated accounting/income checks passed locally and on beta: $80 carry-forward + $20 reaches $100; reservation and duplicate protection; once-per-month rule; uncertain provider results; three mismatched confirmation cases; multiple channels; owner isolation; currency separation; cleanup.
- 11 beta smoke checks passed: authenticated/private income reads, $100/40% settings, Stripe setup availability, valid raw return URLs/nonces, Wallet content, disabled execution, and rejection of invalid scheduler signatures.
- The actual scheduled command succeeded with test/live execution false. Cron daemon active; exactly one managed hourly job installed, other jobs retained.
- Desktop and mobile component rendering inspected. No viewport overflow; wide income tables scroll internally on small screens.
- Real statement, earnings-line, payment and distribution tables remain empty after testing. Synthetic tables were removed. No real provider transfer, Stripe account creation or Wallet credit was performed by these tests.

Beta backup: `~/koopo-backups/creator-wallet-monthly-20261101/` on WordPress hosting. `before.tar.gz`, `before-beta2.tar.gz`, `before-wallet3.tar.gz`, and `settings-before.json` retain scoped baselines. Restore scoped files/settings and remove the managed runner to roll back; retain any financial history for review rather than deleting it.

Shared Ads APIs remain on their restored images. The prior beta-only `/beta/` Ads endpoints were reused; no shared Ads source/runtime or production WordPress change was needed for this release.

References: [Stripe transfers](https://docs.stripe.com/api/transfers/create), [onboarding links](https://docs.stripe.com/api/account_links/create), [Express dashboard links](https://docs.stripe.com/api/accounts/login_link/create), [idempotency](https://docs.stripe.com/api/idempotent_requests).
